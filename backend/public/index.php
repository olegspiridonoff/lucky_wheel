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

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/');
if ($base !== '' && str_starts_with($uri, $base)) {
    $uri = substr($uri, strlen($base)) ?: '/';
}
$path = '/' . ltrim($uri, '/');

$root = __DIR__;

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
if (str_starts_with($path, '/api/admin')) {
    require $root . '/api/admin.php';
    return;
}
if (str_starts_with($path, '/api/public')) {
    require $root . '/api/public.php';
    return;
}

/* ---------- Админка ---------- */
if ($path === '/' || $path === '/admin' || $path === '/admin/' || str_starts_with($path, '/admin/')) {
    // /admin/xxx без расширения считаем SPA-путём админки — отдаём index.html
    if (!str_contains(basename($path), '.')) {
        $adminHtml = $root . '/admin/index.html';
        if (is_file($adminHtml)) {
            header('Content-Type: text/html; charset=utf-8');
            readfile($adminHtml);
            return;
        }
    }
}

/* ---------- Статика (существующие файлы) ---------- */
$file = realpath($root . $path);
if ($file !== false && is_file($file) && str_starts_with($file, realpath($root))) {
    if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'php') {
        require $file; // например /router.php или прямой вызов /api/public.php при отсутствии rewrite
        return;
    }
    return false; // Apache/nginx/IIS отдадут статический файл сами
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
