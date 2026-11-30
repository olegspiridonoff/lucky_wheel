<?php
declare(strict_types=1);

/**
 * Публичный API для фронтенда "Колесо фортуны".
 *
 * GET  /api/public.php?action=segments        -> список сегментов колеса
 * GET  /api/public.php?action=status&token=.. -> статус токена (валиден/использован, прошлый выигрыш)
 * POST /api/public.php?action=spin  {token}   -> крутка, возвращает выигрыш
 *
 * Размещение: укажите document root на backend/public или используйте
 * встроенный сервер PHP: php -S localhost:8080 -t backend/public backend/public/router.php
 */
require_once __DIR__ . '/../../src/Http.php';
require_once __DIR__ . '/../../src/WheelService.php';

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
            $res = WheelService::spin($token);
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
