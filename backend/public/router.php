<?php
declare(strict_types=1);

/**
 * Роутер для встроенного PHP-сервера (удобно для разработки):
 *   php -S localhost:8080 -t backend/public backend/public/router.php
 *
 * /api/*  -> существующие PHP-файлы
 * /admin  -> backend/public/admin/index.html
 * остальное -> статика или 404
 */
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($uri === '/admin' || $uri === '/admin/') {
    readfile(__DIR__ . '/admin/index.html');
    return true;
}

$file = __DIR__ . $uri;
if ($uri !== '/' && is_file($file)) {
    return false; // отдаёт сам PHP-сервер
}

http_response_code(404);
echo json_encode(['ok' => false, 'error' => 'Not found: ' . $uri]);
