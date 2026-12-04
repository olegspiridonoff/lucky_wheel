<?php
declare(strict_types=1);

/**
 * Admin API для интерфейса администратора.
 *
 * Аутентификация: POST login {username,password}, далее PHP-сессия (cookie).
 *
 * GET    login.php?action=me
 * POST   login.php?action=login|logout
 *
 * admin.php?action=prizes                  GET    список призов с остатками
 * admin.php?action=prize                   POST   создать/обновить приз {id?,name,color,stock,weight,is_active,image_path}
 * admin.php?action=prize_delete            POST   {id}
 * admin.php?action=prize_stock             POST   {id, stock} — быстрая установка остатка
 *
 * admin.php?action=clients                 GET    список клиентов
 * admin.php?action=client                  POST   создать клиента {full_name,email,phone,order_no,comment}
 * admin.php?action=link                    POST   сгенерировать ссылку/токен для клиента -> {token,url}
 *
 * admin.php?action=wins                    GET    список выигрышей
 * admin.php?action=tokens                  GET    список токенов (ссылок)
 * admin.php?action=settings                GET|POST email менеджера и т.п. (+ диагностика почты)
 * admin.php?action=mail-test               POST {to?} — отправить тестовое письмо
 * admin.php?action=stats                   GET    сводка
 */
require_once __DIR__ . '/../src/Http.php';
require_once __DIR__ . '/../src/Auth.php';
require_once __DIR__ . '/../src/Mailer.php';

Http::cors();

$action = $_GET['action'] ?? '';

/* ------------------------- AUTH ------------------------- */
if ($action === 'login' && Http::method() === 'POST') {
    $b = Http::body();
    if (Auth::attempt(trim((string)($b['username'] ?? '')), (string)($b['password'] ?? ''))) {
        Http::json(['ok' => true, 'user' => $_SESSION['admin_user']]);
    }
    Http::error('Неверный логин или пароль', 401);
}
if ($action === 'logout') {
    Auth::logout();
    Http::json(['ok' => true]);
}
if ($action === 'me') {
    Http::json(['ok' => true, 'authed' => Auth::check(), 'user' => $_SESSION['admin_user'] ?? null]);
}

/* Всё остальное — только для авторизованных */
Auth::requireAdmin();

// Подключение к БД тоже ловим: если MySQL недоступна/не настроена — понятный JSON, а не HTML-500
try {
    $pdo = Database::pdo();
} catch (Throwable $e) {
    Http::error('Ошибка подключения к БД: ' . $e->getMessage()
        . '. Проверьте backend-настройки в site/server-php/config/local-config.php (секция db) и что MySQL запущена.', 500);
}

try {
    switch ($action) {

        /* ---------- ПРИЗЫ ---------- */
        case 'prizes':
            $rows = $pdo->query(
                'SELECT p.*,
                        (SELECT COUNT(*) FROM wins w WHERE w.prize_id = p.id) AS won_count
                   FROM prizes p ORDER BY p.sort_order, p.id'
            )->fetchAll();
            Http::json(['ok' => true, 'prizes' => $rows]);
            break;

        /* Диагностика структуры: есть ли колонки description/image_path (старые БД без
           миграции их не имеют -> фронт не получает описание в segments/spin). */
        case 'schema-check': {
            $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $have = array_column($pdo->query('PRAGMA table_info(prizes)')->fetchAll(), 'name');
            } else {
                $db = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
                $q = $pdo->prepare('SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS
                                      WHERE TABLE_SCHEMA = ? AND TABLE_NAME = \'prizes\'');
                $q->execute([$db]);
                $have = array_column($q->fetchAll(), 'name');
            }
            $cols = ['description' => in_array('description', $have, true),
                     'image_path'  => in_array('image_path', $have, true)];
            $total  = (int)$pdo->query('SELECT COUNT(*) FROM prizes')->fetchColumn();
            $filled = 0;
            if ($cols['description']) {
                $filled = (int)$pdo->query("SELECT COUNT(*) FROM prizes WHERE description IS NOT NULL AND TRIM(description) <> ''")->fetchColumn();
            }
            Http::json(['ok' => true, 'driver' => $driver, 'columns' => $cols,
                        'prizes_total' => $total, 'description_filled' => $filled]);
            break;
        }

        /* ---------- Загрузка картинки приза (отдельное действие) ----------
         * POST multipart/form-data: {id, image}. Обновляет ТОЛЬКО image_path,
         * не трогает остальные поля и НЕ требует name — в отличие от action=prize.
         * Файл сохраняется в site/prizes/prize-<id>.<ext> (старый файл удаляется). */
        case 'prize_image': {
            if (Http::method() !== 'POST') Http::error('POST required', 405);
            $id = (int)($_POST['id'] ?? 0);
            if (!$id) Http::error('Нужен id приза');
            $row = $pdo->prepare('SELECT id FROM prizes WHERE id = ?');
            $row->execute([$id]);
            if (!$row->fetch()) Http::error('Приз не найден', 404);

            $file = $_FILES['image'] ?? null;
            if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                Http::error('Файл картинки не получен. Проверьте upload_max_filesize/post_max_size в php.ini.');
            }
            if ($file['error'] !== UPLOAD_ERR_OK) {
                Http::error('Ошибка загрузки файла на сервер (код ' . $file['error'] . '). '
                    . 'Проверьте upload_max_filesize / post_max_size в php.ini.', 422);
            }
            if (!is_uploaded_file($file['tmp_name'])) Http::error('Файл не был загружен корректно.', 422);

            $info   = @getimagesize($file['tmp_name']);
            $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
                       'image/gif' => 'gif', 'image/svg+xml' => 'svg'];
            $mime = $info !== false ? ($info['mime'] ?? '') : '';
            $ext  = $extMap[$mime] ?? strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
            if ($ext === 'jpeg') $ext = 'jpg';
            if (!isset($extMap[$mime]) && !in_array($ext, ['jpg','png','webp','gif','svg'], true)) {
                Http::error('Можно загружать только изображения: JPG, PNG, WEBP, GIF, SVG.', 422);
            }
            if ($file['size'] > 5 * 1024 * 1024) Http::error('Файл больше 5 МБ.', 422);

            $dir = realpath(__DIR__ . '/../../prizes');
            if ($dir === false) {
                $dir = dirname(__DIR__, 2) . '/prizes';
                if (!@mkdir($dir, 0775, true)) Http::error('Не удалось создать папку prizes/', 500);
            }
            foreach (['jpg','png','webp','gif','svg'] as $oe) {
                $op = $dir . "/prize-$id.$oe";
                if (is_file($op)) @unlink($op);
            }
            $dest = $dir . "/prize-$id.$ext";
            if (!@move_uploaded_file($file['tmp_name'], $dest)) {
                Http::error('Не удалось сохранить файл в папку prizes/ — проверьте права записи (IIS_IUSRS / www-data).', 500);
            }
            @chmod($dest, 0644);
            $imagePath = 'prizes/prize-' . $id . '.' . $ext;
            $pdo->prepare('UPDATE prizes SET image_path = ? WHERE id = ?')->execute([$imagePath, $id]);
            Http::json(['ok' => true, 'id' => $id, 'image_path' => $imagePath]);
            break;
        }

        case 'prize': {
            if (Http::method() !== 'POST') Http::error('POST required', 405);
            // Тело: multipart/form-data (картинка + поля) ИЛИ JSON (без картинки).
            $b = Http::body();
            $name  = trim((string)($b['name'] ?? ''));
            if ($name === '') Http::error('Название приза обязательно');

            // Картинка приза загружается отдельным действием action=prize_image
            // (см. выше); здесь image_path просто переносим как есть, чтобы
            // обычное сохранение строки не затирал привязанный файл.
            $imagePath = trim((string)($b['image_path'] ?? '')) ?: null;

            $fields = [
                'name'        => $name,
                'description' => trim((string)($b['description'] ?? '')) ?: null,
                'color'       => (string)($b['color'] ?? '#6C5CE7'),
                'stock'       => max(0, (int)($b['stock'] ?? 0)),
                'weight'      => max(0.001, (float)($b['weight'] ?? 1)),
                'is_active'   => !empty($b['is_active']) ? 1 : 0,
                'image_path'  => $imagePath,
                'sort_order'  => (int)($b['sort_order'] ?? 0),
            ];
            $newId = null;
            if (!empty($b['id'])) {
                $id = (int)$b['id'];
                // initial_stock обновляем только если админ задал явно
                if (isset($b['initial_stock'])) $fields['initial_stock'] = max(0,(int)$b['initial_stock']);
                $set = implode(',', array_map(fn($k) => "$k = :$k", array_keys($fields)));
                $st = $pdo->prepare("UPDATE prizes SET $set WHERE id = :id");
                foreach ($fields as $k => $v) $st->bindValue(":$k", $v);
                $st->bindValue(':id', $id);
                $st->execute();
            } else {
                $fields['initial_stock'] = isset($b['initial_stock']) ? max(0,(int)$b['initial_stock']) : $fields['stock'];
                $cols = implode(',', array_keys($fields));
                $ph   = ':' . implode(', :', array_keys($fields));
                $st = $pdo->prepare("INSERT INTO prizes ($cols) VALUES ($ph)");
                foreach ($fields as $k => $v) $st->bindValue(":$k", $v);
                $st->execute();
                $id = (int)$pdo->lastInsertId();
                $newId = $id;
            }
            Http::json(['ok' => true, 'id' => $id, 'image_path' => $imagePath, 'created' => $newId]);
            break;
        }

        case 'prize_image_delete': {
            $b = Http::body();
            $id = (int)($b['id'] ?? 0);
            if (!$id) Http::error('Нужен id');
            $dir = realpath(__DIR__ . '/../../prizes');
            if ($dir !== false) {
                foreach (['jpg','png','webp','gif','svg'] as $oe) {
                    $op = $dir . "/prize-$id.$oe";
                    if (is_file($op)) @unlink($op);
                }
            }
            $pdo->prepare('UPDATE prizes SET image_path = NULL WHERE id = ?')->execute([$id]);
            Http::json(['ok' => true]);
            break;
        }

        case 'prize_delete': {
            $b = Http::body();
            $id = (int)($b['id'] ?? 0);
            if (!$id) Http::error('Нужен id');
            $st = $pdo->prepare('DELETE FROM prizes WHERE id = ?');
            $st->execute([$id]); // FK RESTRICT не даст удалить уже выигранный приз
            if ($st->errorCode() === '23000') Http::error('Приз уже выдавался — удаление запрещено, деактивируйте его', 409);
            // карточка приза больше не нужна — убираем файл картинки из ФС
            $dir = realpath(__DIR__ . '/../../prizes');
            if ($dir !== false) {
                foreach (['jpg','png','webp','gif','svg'] as $oe) {
                    $op = $dir . "/prize-$id.$oe";
                    if (is_file($op)) @unlink($op);
                }
            }
            Http::json(['ok' => true]);
            break;
        }

        case 'prize_stock': {
            $b = Http::body();
            $st = $pdo->prepare('UPDATE prizes SET stock = ? WHERE id = ?');
            $st->execute([max(0, (int)($b['stock'] ?? 0)), (int)($b['id'] ?? 0)]);
            Http::json(['ok' => true]);
            break;
        }

        /* ---------- КЛИЕНТЫ И ССЫЛКИ ---------- */
        case 'clients':
            $rows = $pdo->query(
                'SELECT c.*,
                        (SELECT COUNT(*) FROM tokens t WHERE t.client_id = c.id) AS links_count,
                        (SELECT MAX(t.created_at) FROM tokens t WHERE t.client_id = c.id) AS last_link_at
                   FROM clients c ORDER BY c.id DESC'
            )->fetchAll();
            Http::json(['ok' => true, 'clients' => $rows]);
            break;

        case 'client': {
            $b = Http::body();
            $name = trim((string)($b['full_name'] ?? ''));
            if ($name === '') Http::error('Укажите ФИО клиента');
            $st = $pdo->prepare(
                'INSERT INTO clients (full_name, email, phone, order_no, comment) VALUES (?,?,?,?,?)'
            );
            $st->execute([
                $name,
                trim((string)($b['email'] ?? '')) ?: null,
                trim((string)($b['phone'] ?? '')) ?: null,
                trim((string)($b['order_no'] ?? '')) ?: null,
                trim((string)($b['comment'] ?? '')) ?: null,
            ]);
            Http::json(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
            break;
        }

        case 'link': {
            // Создать клиента+токен одним запросом или токен существующему клиенту
            $b = Http::body();
            $cfg = Mailer::cfg(); // config.php + переопределения из local-config.php
            $clientId = (int)($b['client_id'] ?? 0);

            if (!$clientId) {
                $name = trim((string)($b['full_name'] ?? ''));
                if ($name === '') Http::error('Укажите клиента (client_id или full_name)');
                $st = $pdo->prepare('INSERT INTO clients (full_name, email, phone, order_no, comment) VALUES (?,?,?,?,?)');
                $st->execute([
                    $name,
                    trim((string)($b['email'] ?? '')) ?: null,
                    trim((string)($b['phone'] ?? '')) ?: null,
                    trim((string)($b['order_no'] ?? '')) ?: null,
                    trim((string)($b['comment'] ?? '')) ?: null,
                ]);
                $clientId = (int)$pdo->lastInsertId();
            } else {
                $chk = $pdo->prepare('SELECT id FROM clients WHERE id = ?');
                $chk->execute([$clientId]);
                if (!$chk->fetch()) Http::error('Клиент не найден', 404);
            }

            $token = bin2hex(random_bytes(16)); // 32 hex chars, одноразовый
            $expiresDays = isset($b['expires_days']) ? (int)$b['expires_days'] : null;
            $expiresAt = $expiresDays ? date('Y-m-d H:i:s', time() + $expiresDays * 86400) : null;

            $pdo->prepare('INSERT INTO tokens (token, client_id, expires_at) VALUES (?,?,?)')
                ->execute([$token, $clientId, $expiresAt]);

            $base = '';
            try {
                $fv = $pdo->prepare("SELECT svalue FROM settings WHERE skey = 'frontend_url'");
                $fv->execute();
                $base = (string)($fv->fetchColumn() ?: '');
            } catch (Throwable) { /* нет записи — возьмём из конфига */ }
            if ($base === '') {
                $base = $cfg['frontend_url'] ?? '';
            }
            $url = rtrim($base, '/') . '/#/spin/' . $token; // маршрут фронтенда
            Http::json(['ok' => true, 'token' => $token, 'url' => $url, 'client_id' => $clientId]);
            break;
        }

        case 'tokens':
            $rows = $pdo->query(
                'SELECT t.id, t.token, t.used, t.spun_at, t.expires_at, t.created_at,
                        c.full_name, c.order_no, c.phone, p.name AS prize_name
                   FROM tokens t
                   JOIN clients c ON c.id = t.client_id
                   LEFT JOIN prizes p ON p.id = t.prize_id
               ORDER BY t.id DESC'
            )->fetchAll();
            Http::json(['ok' => true, 'tokens' => $rows]);
            break;

        /* ---------- ВЫИГРЫШИ / СТАТИСТИКА / НАСТРОЙКИ ---------- */
        case 'wins':
            // win.prize_name — снапшот; если колонки нет или строка пустая (старые записи) — имя из prizes
            $hasSnap = false;
            try {
                $cols = $pdo->query('SELECT * FROM wins LIMIT 0')->columnCount();
                $meta = $pdo->query('SELECT * FROM wins LIMIT 1');
                for ($i = 0; $i < $meta->columnCount(); $i++) {
                    $d = $meta->getColumnMeta($i);
                    if (($d['name'] ?? '') === 'prize_name') { $hasSnap = true; break; }
                }
            } catch (Throwable $e) { /* не критично */ }
            $selSnap = $hasSnap ? 'w.prize_name AS prize_name_snap' : 'NULL AS prize_name_snap';
            $rows = $pdo->query(
                "SELECT w.*, c.full_name, c.email, c.phone, c.order_no, $selSnap, p.name AS prize_name_join
                   FROM wins w
                   JOIN clients c ON c.id = w.client_id
              LEFT JOIN prizes p ON p.id = w.prize_id
               ORDER BY w.id DESC"
            )->fetchAll();
            foreach ($rows as &$r) {
                $snap = $r['prize_name_snap'] ?? null;
                $r['prize_name'] = ($snap !== null && $snap !== '') ? $snap : ($r['prize_name_join'] ?? '');
                unset($r['prize_name_snap'], $r['prize_name_join']);
            }
            Http::json(['ok' => true, 'wins' => $rows]);
            break;

        case 'stats':
            $stats = [
                'total_wins'    => (int)$pdo->query('SELECT COUNT(*) FROM wins')->fetchColumn(),
                'active_links'  => (int)$pdo->query('SELECT COUNT(*) FROM tokens WHERE used = 0')->fetchColumn(),
                'used_links'    => (int)$pdo->query('SELECT COUNT(*) FROM tokens WHERE used = 1')->fetchColumn(),
                'clients'       => (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn(),
                'remaining_prizes' => (int)$pdo->query('SELECT COALESCE(SUM(stock),0) FROM prizes WHERE is_active=1')->fetchColumn(),
            ];
            Http::json(['ok' => true, 'stats' => $stats]);
            break;

        case 'settings': {
            if (Http::method() === 'POST') {
                $b = Http::body();
                foreach (['manager_email', 'site_title', 'frontend_url'] as $k) {
                    if (isset($b[$k])) {
                        // upsert без ON DUPLICATE (работает и на MySQL, и на SQLite для dev)
                        $up = $pdo->prepare('UPDATE settings SET svalue = ? WHERE skey = ?');
                        $up->execute([(string)$b[$k], $k]);
                        if ($up->rowCount() === 0) {
                            $ins = $pdo->prepare('INSERT INTO settings (skey,svalue) VALUES (?,?)');
                            try { $ins->execute([$k, (string)$b[$k]]); }
                            catch (PDOException) { /* гонка двух вкладок — повторим update */ 
                                $pdo->prepare('UPDATE settings SET svalue = ? WHERE skey = ?')->execute([(string)$b[$k], $k]); }
                        }
                    }
                }
            }
            $rows = $pdo->query('SELECT skey, svalue FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
            Http::json([
                'ok'       => true,
                'settings' => $rows,
                'mail'     => Mailer::diagnostics(), // что реально подхватилось из config/local-config
            ]);
            break;
        }

        // Тест письма: реальная отправка на manager_email (или на переданный to)
        case 'mail-test': {
            if (Http::method() !== 'POST') {
                Http::error('mail-test вызывается POST', 405);
            }
            $diag = Mailer::diagnostics();
            $b = Http::body();
            $to = trim((string)($b['to'] ?? '')) ?: $diag['to'];
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                Http::json(['ok' => false, 'error' => 'Некорректный адрес получателя', 'diagnostics' => $diag], 422);
            }
            $cfg = Mailer::freshCfg(); // актуальный конфиг даже при резидентном PHP/opcache
            $midDom = preg_replace('/[^A-Za-z0-9.\-]/', '',
                (string)preg_replace('/^[^@]*@/', '', (string)($cfg['mail_from'] ?? '')));
            if ($midDom === '' || !str_contains($midDom, '.')) { $midDom = 'localhost'; }
            $msgId = sprintf('kw-test-%s@%s', date('YmdHis'), $midDom);
            $subject = 'Тестовое письмо: Колесо фортуны KRZMI';
            $body = "Это тестовое уведомление из админ-панели колеса фортуны KRZMI.\n"
                  . "Транспорт: {$diag['transport']}, SMTP: {$diag['smtp_host']}:{$diag['smtp_port']} ({$diag['encryption']}).\n"
                  . "Если вы видите это письмо в ящике — почтовая цепочка настроена верно.\n";
            $sent = false;
            $err = '';
            try {
                if ($diag['transport'] === 'log') {
                    // при log-транспорте «тест» = проверка, что лог пишется
                    $dir = __DIR__ . '/../logs';
                    if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
                    $sent = file_put_contents($dir . '/mail.log',
                        "==== " . date('c') . " => $to | $subject [TEST transport=log]\n$body\n\n",
                        FILE_APPEND) !== false;
                    if (!$sent) { $err = 'Не удалось записать в logs/mail.log (права на папку server-php/logs)'; }
                } elseif ($diag['transport'] === 'smtp') {
                    $smtpErr = null;
                    $sent = Mailer::sendSmtp($to, $subject, $body, $cfg, $msgId, $smtpErr);
                    $err = $smtpErr ?: 'SMTP-отправка вернула ошибку — смотрите error_log PHP (строки "Mailer SMTP:")';
                } else {
                    $sent = mail($to, '=?UTF-8?B?' . base64_encode($subject) . '=?=', $body,
                        Mailer::rfcHeaders($to, $subject, $cfg, $msgId));
                    if (!$sent) { $err = 'Функция mail() вернула false — на машине не настроен MTA'; }
                }
            } catch (Throwable $e) {
                $err = $e->getMessage();
            }
            Http::json([
                'ok'          => $sent,
                'sent_to'     => $to,
                'error'       => $err ?: null,
                'diagnostics' => Mailer::diagnostics(),
            ], $sent ? 200 : 502);
            break;
        }

        default:
            Http::error('Неизвестное действие админ-API: ' . $action, 404);
    }
} catch (PDOException $e) {
    Http::error('Ошибка БД: ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    Http::error('Внутренняя ошибка сервера: ' . $e->getMessage(), 500);
}
