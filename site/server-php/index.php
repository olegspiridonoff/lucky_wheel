<?php
declare(strict_types=1);

/**
 * Фронт-контроллер PHP-бэкенда. Лежит в /server-php/ внутри корня сайта,
 * поэтому все пути считаются относительно ДРУГОЙ папки (корня сайта),
 * а не относительно себя.
 *
 *   SITE_ROOT = dirname(__DIR__)  — корень сайта (index.html, assets/, admin/)
 *   SELF_DIR  = __DIR__           — /server-php (api/, src/, config/, logs/)
 *
 * Назначение:
 *   GET  /admin[/...]        -> {SITE_ROOT}/admin/index.html (админка)
 *   GET/POST /api/*          -> api/public.php | api/admin.php
 *   остальные несуществующие пути -> {SITE_ROOT}/index.html (SPA «колесо»)
 *
 * Вызывается из web.config/.htaccess (rewrite на /server-php/index.php)
 * или напрямую: http://localhost:8080/luckywheel/server-php/index.php?...
 */

$siteRoot = null; // вычисляется ниже, после отсечения префикса монтирования
$selfDir  = __DIR__;

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$uri = rawurldecode($uri);

/* Отрезаем префикс монтирования (например /luckywheelkrzmi), если проект лежит
   в подпапке сайта. SCRIPT_NAME на IIS/Apache содержит путь от КОРНЯ САЙТА до
   исполняемого index.php, т.е. '<prefix>/server-php/index.php'. Сравниваем его
   с REQUEST_URI посимвольно — общее начало и есть префикс. Работает при:
     - rewrite на фронт-контроллер (REQUEST_URI=/luckywheelkrzmi/admin/,
       SCRIPT_NAME=/luckywheelkrzmi/server-php/index.php -> prefix=/luckywheelkrzmi);
     - вызове без rewrite (REQUEST_URI == SCRIPT_NAME);
     - монтаже в корне сайта (prefix = ''). */
$script = rawurldecode(str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? ''));
$n = min(strlen($uri), strlen($script));
$k = 0;
while ($k < $n && $uri[$k] === $script[$k]) { $k++; }
// общее начало может оборваться внутри имени ('/luckywheel' vs '/luckywheelkrzmi')
// или перед '/' — режем по последнему полному сегменту
$prefix = substr($uri, 0, (int)strrpos(substr($uri, 0, $k), '/'));
if ($prefix === false) { $prefix = ''; }
if ($prefix !== '' && str_starts_with($uri, $prefix)) {
    $uri = substr($uri, strlen($prefix)) ?: '/';
}
// вызов фронт-контроллера напрямую: /server-php/index.php -> '/'
if ($uri === '/index.php' || $uri === '/router.php') { $uri = '/'; }

/* Корень сайта определяем от расположения самого index.php (он лежит ровно на
   один уровень ниже корня: <root>/server-php/index.php). Это надёжнее, чем
   dirname(__DIR__), когда сервер работает с другим docroot (php -S из папки
   выше, симлинки и т.п.). Если рядом с server-php нет index.html — откат на
   dirname(__DIR__). */
$selfDirReal = realpath(__DIR__);
$parentGuess = $selfDirReal !== false ? dirname($selfDirReal) : false;
$siteRoot = ($parentGuess !== false && is_file($parentGuess . '/index.html'))
    ? $parentGuess
    : realpath(dirname(__DIR__));

$path = '/' . ltrim($uri, '/');

// Защита от обхода корня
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
        'ok'   => true,
        'api'  => [
            'public' => $prefix . '/server-php/api/public.php?action=segments|status|spin',
            'admin'  => $prefix . '/server-php/api/admin.php?action=login|prizes|clients|tokens|wins|settings|stats',
        ],
        'note' => 'Канонические URL — прямые вызовы server-php/api/*.php.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return;
}
if (preg_match('#^/api/admin\.php/?$#', $path)) {
    require $selfDir . '/api/admin.php';
    return;
}
if (preg_match('#^/api/public\.php/?$#', $path)) {
    require $selfDir . '/api/public.php';
    return;
}

/* ---------- Админка ---------- */
if ($path === '/admin' || $path === '/admin/' || str_starts_with($path, '/admin/')) {
    // /admin без слэша -> относительный редирект на /admin/ (важно для
    // подпапки: Location строится от REQUEST_URI, а не от корня сайта).
    if ($path === '/admin') {
        header('Location: ' . $prefix . '/admin/', true, 302);
        return;
    }
    $adminHtml = $siteRoot . '/admin/index.html';
    if (is_file($adminHtml)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($adminHtml);
        return;
    }
    // Диагностика: почему админка не найдена — выводим реальные пути.
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<h1>Админка не найдена</h1><ul>'
       . '<li>Ожидаемый файл: <code>' . htmlspecialchars($adminHtml, ENT_QUOTES) . '</code></li>'
       . '<li>dirname(__DIR__): <code>' . htmlspecialchars(dirname(__DIR__), ENT_QUOTES) . '</code></li>'
       . '<li>REQUEST_URI: <code>' . htmlspecialchars($_SERVER['REQUEST_URI'] ?? '-', ENT_QUOTES) . '</code></li>'
       . '<li>SCRIPT_NAME: <code>' . htmlspecialchars($_SERVER['SCRIPT_NAME'] ?? '-', ENT_QUOTES) . '</code></li>'
       . '</ul><p>Проверьте, что папка <code>admin\\</code> скопирована в корень сайта рядом с <code>index.html</code>.</p>';
    return;
}

/* ---------- Статика и SPA «колесо» (фолбэк для внутренних маршрутов) ----------
   Существующие статические файлы (.js, .css, .png...) сервер отдаёт сам —
   до этого блока они обычно не доходят (условие !IsFile в rewrite). Если всё
   же дошли (некоторые конфигурации IIS/Apache/php -S) — пропускаем наружу. */
$candidate = $siteRoot !== false ? realpath($siteRoot . $path) : false;
if ($candidate !== false && is_file($candidate) && str_starts_with($candidate, $siteRoot)) {
    if (strtolower(pathinfo($candidate, PATHINFO_EXTENSION)) === 'php') {
        if (PHP_SAPI === 'cli-server') {
            require $candidate; // php -S выполнит файл отсюда
            return;
        }
        return false; // Apache/IIS выполнят физический *.php сами
    }
    return false;     // существующая статика отдаётся сервером
}

$distIndex = $siteRoot . '/index.html';
if (!str_starts_with($path, '/api') && !preg_match('#\.[a-z0-9]{2,5}$#i', $path) && is_file($distIndex)) {
    header('Content-Type: text/html; charset=utf-8');
    readfile($distIndex);
    return;
}

http_response_code(404);
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok'    => false,
    'error' => 'Not found: ' . $path,
    'hint'  => 'Корень сайта должен содержать index.html (npm run build во frontend), '
             . 'web.config и папку server-php. Админка: /admin/, API: /server-php/api/public.php.',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
