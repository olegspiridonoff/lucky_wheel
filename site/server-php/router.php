<?php
declare(strict_types=1);

/**
 * Роутер для встроенного PHP-сервера (удобно для разработки).
 * Запуск — ИЗ КОРНЯ ПРОЕКТА (чтобы /server-php/... резолвилось как подпапка):
 *
 *   php -S localhost:8080 -t . site\server-php\router.php      (Windows)
 *   php -S localhost:8080 -t . site/server-php/router.php      (Linux/macOS)
 *
 * Сервер работает с корнем site/ (колесо по /index.html, админка /admin/,
 * бэкенд /server-php/api/*.php). Для «виртуального» корня /luckywheel/
 * откройте http://localhost:8080/luckywheel/ — router сам его вырежет.
 */
$uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');

// Виртуальный префикс /luckywheel (для проверки схемы деплоя в подпапку сайта)
if (str_starts_with($uri, '/luckywheel')) {
    $_SERVER['SCRIPT_NAME'] = '/luckywheel' . ($_SERVER['SCRIPT_NAME'] ?? '');
    $uri = substr($uri, strlen('/luckywheel')) ?: '/';
}

$siteRoot = realpath(__DIR__ . '/..'); // папка site/

// Существующие файлы (index.html, assets/*, admin/*, prizes/*, server-php/api/*.php)
$file = $siteRoot !== false ? realpath($siteRoot . $uri) : false;
if ($uri !== '/' && $file !== false && is_file($file) && str_starts_with($file, $siteRoot)) {
    return false; // php -S отдаст/выполнит сам
}
if ($uri === '/') {
    $idx = $siteRoot . '/index.html';
    if (is_file($idx)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($idx);
        return true;
    }
}

// Всё остальное — во фронт-контроллер (api-алиасы /api/*, /admin, SPA-роуты, 404).
require __DIR__ . '/index.php';
