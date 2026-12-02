<?php
declare(strict_types=1);

/**
 * Помощники HTTP: JSON-ответы, чтение тела запроса, CORS.
 */
final class Http
{
    public static function cors(): void
    {
        header('Access-Control-Allow-Origin: *'); // в проде сузьте до адреса фронтенда
        header('Access-Control-Allow-Headers: Content-Type, X-Admin-Token');
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }

    /** Отправить JSON и завершить request */
    public static function json(array $data, int $code = 200): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function error(string $message, int $code = 400, array $extra = []): never
    {
        self::json(['ok' => false, 'error' => $message] + $extra, $code);
    }

    /** Разобрать JSON-тело POST/PUT */
    public static function body(): array
    {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw ?: '[]', true);
        return is_array($data) ? $data : [];
    }

    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }
}
