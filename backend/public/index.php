<?php
declare(strict_types=1);

/**
 * Единая точка входа (фронт-контроллер) для веб-серверов без роутера PHP.
 * Нужен для Apache (mod_rewrite/.htaccess), nginx (try_files) и IIS (URL Rewrite).
 *
 *   GET  /                 -> backend/public/admin/index.html (админка)
 *   GET  /admin[/...]      -> backend/public/admin/index.html
 *   POST/GET /api/public*  -> api/public.php
 *   POST/GET /api/admin*   -> api/admin.php
 *   прямой запрос *.php    -> выполняется как есть (fallback, если rewrite сохранил файл)
 */

$root = __DIR__;

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
// Если запрос уже попал напрямую в api/*.php (rewrite сохранил скрипт) — исполняем его.
$script = rawurldecode(str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? ''));
if (preg_match('#^(/.+)?/api/(public|admin)\.php$#', $script, $m)) {
    $sub = $m[2];
    if (!empty($m[1])) { // приложение смонтировано в подпапке (/wheel/api/public.php)
        $base = $m[1];
        if (str_starts_with($uri, $base)) {
            $uri = substr($uri, strlen($base)) ?: '/';
        }
    }
    require $root . '/api/' . $sub . '.php';
    return;
}
$base = rtrim(str_replace('\\', '/', dirname($script ?: '/index.php')), '/');
if ($base !== '' && str_starts_with($uri, $base)) {
    $uri = substr($uri, strlen($base)) ?: '/';
}
$path = rawurldecode('/' . ltrim($uri, '/')); // %2F в путях не трактуем как разделитель

// Защита от обхода корня (../ и т.п.)
if (str_contains($path, '..')) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Bad path']);
    return;
}

/* ---------- API ---------- */
if (preg_match('#^/api/?$#', $path)) {
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => true,
        'api' => [
            'public' => '/api/public.php?action=segments|status|spin',
            'admin'  => '/api/admin.php?action=login|prizes|clients|tokens|wins|settings|stats',
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return;
}
if (preg_match('#^/api/admin\.php/?$#', $path)) {
    require $root . '/api/admin.php';
    return;
}
if (preg_match('#^/api/public\.php/?$#', $path)) {
    require $root . '/api/public.php';
    return;
}

/* ---------- Прямые запросы существующих PHP-файлов ----------
   (fallback, если сервер переписал запрос на index.php, минуя .php-обработчик) */
$file = realpath($root . $path);
if ($file !== false && is_file($file) && str_starts_with($file, realpath($root))) {
    if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'php') {
        if (PHP_SAPI === 'cli-server') {
            require $file; // встроенный PHP-сервер выполнит файл отсюда
            return;
        }
        return false; // Apache/IIS/nginx выполнят физический *.php сами
    }
    return false; // существующая статика (.html, .png, ...) отдаётся сервером напрямую
}

/* ---------- Статика / SPA (колесо) ----------
   Если в папке сайта скопирован собранный фронтенд (frontend/dist -> backend/public),
   отдаём реальные файлы; иначе index.php сам работает корнем SPA. */
$distIndex = $root . '/index.html';
if (is_file($distIndex)) {
    return false; // Apache/IIS/nginx отдадут index.html и assets сами (правило rewrite срабатывает только для несуществующих путей)
}

/* ---------- Админка ---------- */
if ($path === '/' || $path === '/admin' || $path === '/admin/' || str_starts_with($path, '/admin/')) {
    $adminHtml = $root . '/admin/index.html';
    if (is_file($adminHtml)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($adminHtml);
        return;
    }
}

/* ---------- SPA-фолбэк (сборки dist в папке сайта нет) ---------- */
if (!str_starts_with($path, '/api') && !preg_match('#\.[a-z0-9]{2,5}$#i', $path)) {
    foreach ([$root . '/../frontend/dist/index.html', $root . '/../../frontend/dist/index.html'] as $cand) {
        $real = realpath($cand);
        if ($real !== false && is_file($real)) {
            header('Content-Type: text/html; charset=utf-8');
            readfile($real);
            return;
        }
    }
}

/* ---------- Фолбэк: /admin без rewrite, но с несуществующим путём ---------- */
http_response_code(404);
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok' => false,
    'error' => 'Not found: ' . $path,
    'hint'  => 'Проверьте document root (должен быть backend/public) и правила rewrite. '
             . 'Админка: /admin/, API: /api/public.php, /api/admin.php.',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
