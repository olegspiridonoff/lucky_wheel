<?php
declare(strict_types=1);

/**
 * Публичный API для фронтенда "Колесо фортуны".
 *
 * GET  /api/public.php?action=segments        -> список сегментов колеса
 * GET  /api/public.php?action=status&token=.. -> статус токена (валиден/использован, прошлый выигрыш)
 * POST /api/public.php?action=spin  {token}   -> крутка, возвращает выигрыш
 *
 * Размещение: корень сайта = папка site/, бэкенд — подпапка server-php; dev-сервер:
 * php -S localhost:8080 -t . site/server-php/router.php
 */
require_once __DIR__ . '/../src/Http.php';
require_once __DIR__ . '/../src/WheelService.php';

Http::cors();

$action = $_GET['action'] ?? '';

try {
    switch ($action) {
        case 'segments':
            Http::json(['ok' => true, 'segments' => WheelService::segments()]);
            break;

        case 'status': {
            $token = trim((string)($_GET['token'] ?? ''));
            if ($token === '' || !preg_match('/^[a-f0-9]{32}$/i', $token)) {
                Http::json(['valid' => false, 'reason' => 'invalid_token'], 200);
            }
            Http::json(WheelService::tokenStatus($token));
            break;
        }

        case 'spin': {
            if (Http::method() !== 'POST') {
                Http::error('Метод не поддерживается', 405);
            }
            $body  = Http::body();
            $token = trim((string)($body['token'] ?? $_GET['token'] ?? ''));
            if ($token === '' || !preg_match('/^[a-f0-9]{32}$/i', $token)) {
                Http::error('Некорректный токен', 400);
            }
            try {
                $res = WheelService::spin($token);
            } catch (PDOException $e) {
                // SQLSTATE 42S22 = «Unknown column» — старая БД без авто-миграции
                // (например, колонка description). Даём прямую инструкцию вместо абстракции.
                if ((string)$e->getCode() === '42S22' || stripos($e->getMessage(), 'no such column') !== false) {
                    error_log('public.php: колонка отсутствует в БД: ' . $e->getMessage());
                    Http::error('Структура БД устарела (нет колонки). Выполните миграцию: ALTER TABLE prizes ADD COLUMN description VARCHAR(500) DEFAULT NULL AFTER name; — либо запустите site/server-php/scripts/init_sqlite.php для SQLite. Обновлённый код сам добавляет колонки при первом подключении — перезапустите пул IIS/php.', 500);
                }
                throw $e;
            }
            if (!($res['ok'] ?? false)) {
                Http::error($res['error'] ?? 'Ошибка крутки', $res['code'] ?? 400);
            }
            Http::json($res);
            break;
        }

        default:
            Http::error('Неизвестное действие. Доступны: segments, status, spin', 404);
    }
} catch (Throwable $e) {
    Http::error('Внутренняя ошибка сервера: ' . $e->getMessage(), 500);
}
