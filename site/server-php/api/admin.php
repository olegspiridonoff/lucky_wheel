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

        case 'prize': {
            if (Http::method() !== 'POST') Http::error('POST required', 405);
            // Тело: multipart/form-data (картинка + поля) ИЛИ JSON (без картинки).
            $isMultipart = str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data');
            $b = $isMultipart ? $_POST : Http::body();
            $name  = trim((string)($b['name'] ?? ''));
            if ($name === '') Http::error('Название приза обязательно');

            // --- Загрузка картинки приза (вложение) ---
            // Файл сохраняется в файловую систему сайта: site/prizes/prize-<id>.<ext>
            // и автоматически привязывается к призу через image_path.
            $imagePath = trim((string)($b['image_path'] ?? '')) ?: null;
            $uploadedErr = null;
            $file = $_FILES['image'] ?? null;
            if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if ($file['error'] !== UPLOAD_ERR_OK) {
                    $uploadedErr = 'Ошибка загрузки файла на сервер (код ' . $file['error'] . '). '
                        . 'Проверьте upload_max_filesize / post_max_size в php.ini.';
                } elseif (!is_uploaded_file($file['tmp_name'])) {
                    $uploadedErr = 'Файл не был загружен корректно.';
                } else {
                    $info = @getimagesize($file['tmp_name']);
                    $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
                              'image/gif' => 'gif', 'image/svg+xml' => 'svg'];
                    $mime = $info !== false ? ($info['mime'] ?? '') : '';
                    $ext  = $extMap[$mime] ?? strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                    if (!isset($extMap[$mime]) && !in_array($ext, ['jpg','jpeg','png','webp','gif','svg'], true)) {
                        $uploadedErr = 'Можно загружать только изображения: JPG, PNG, WEBP, GIF, SVG.';
                    } elseif ($file['size'] > 5 * 1024 * 1024) {
                        $uploadedErr = 'Файл больше 5 МБ.';
                    } else {
                        if ($ext === 'jpeg') $ext = 'jpg';
                        $dir = realpath(__DIR__ . '/../../prizes');
                        if ($dir === false) { // папки ещё нет — создадим
                            $dir = __DIR__ . '/../../prizes';
                            if (!@mkdir($dir, 0775, true)) $dir = false;
                        }
                        $pidHint = (int)($b['id'] ?? 0);
                        if ($dir !== false && $pidHint > 0) {
                            // старый файл этого приза (любого расширения) убираем
                            foreach (['jpg','png','webp','gif','svg'] as $oe) {
                                $op = $dir . "/prize-$pidHint.$oe";
                                if (is_file($op)) @unlink($op);
                            }
                            $dest = $dir . "/prize-$pidHint.$ext";
                            if (@move_uploaded_file($file['tmp_name'], $dest)) {
                                @chmod($dest, 0644);
                                $imagePath = 'prizes/prize-' . $pidHint . '.' . $ext;
                            } else {
                                $uploadedErr = 'Не удалось сохранить файл в папку prizes/ — проверьте права записи (IIS_IUSRS / www-data).';
                            }
                        } else {
                            $uploadedErr = 'Сначала сохраните приз (нужен id), затем загрузите картинку.';
                        }
                    }
                }
            }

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
            if ($uploadedErr !== null) Http::error($uploadedErr, 422, ['id' => $id]);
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
            $rows = $pdo->query(
                'SELECT w.*, c.full_name, c.email, c.phone, c.order_no
                   FROM wins w JOIN clients c ON c.id = w.client_id
               ORDER BY w.id DESC'
            )->fetchAll();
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
