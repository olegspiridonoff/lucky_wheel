<?php
declare(strict_types=1);

/**
 * Роутер для встроенного PHP-сервера (удобно для разработки):
 *   php -S localhost:8080 -t backend\public backend\public\router.php
 *
 * Единый фронт (колесо + админка в одной папке):
 *   существующие файлы (.php, .html, assets/*, prizes/*) — отдаёт сам сервер;
 *   /admin -> admin/index.html; остальные пути -> index.php (SPA-фолбэк).
 */
$uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');

$file = realpath(__DIR__ . $uri);
if ($uri !== '/' && $file !== false && is_file($file) && str_starts_with($file, realpath(__DIR__))) {
    return false; // статика и api/*.php — напрямую
}

if ($uri === '/admin' || $uri === '/admin/') {
    readfile(__DIR__ . '/admin/index.html');
    return true;
}

// Всё остальное — во фронт-контроллер (API-маршруты, SPA-фолбэк, 404).
require __DIR__ . '/index.php';
