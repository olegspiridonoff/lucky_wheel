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
        // Ответы API динамические (список призов, статус токена, результат
        // крутки). Без этого заголовка браузер/IIS может отдать кэшированный
        // segments без свежего description — оверлей выигрыша показывал бы
        // устаревшие данные.
        header('Cache-Control: no-store, max-age=0');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function error(string $message, int $code = 400, array $extra = []): never
    {
        self::json(['ok' => false, 'error' => $message] + $extra, $code);
    }

    /**
     * Разобрать тело POST/PUT.
     * Поддерживает application/json, multipart/form-data (загрузка файлов)
     * и application/x-www-form-urlencoded — для формовых запросов читаем $_POST,
     * т.к. php://input при multipart пуст.
     */
    public static function body(): array
    {
        $ct = $_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? '');
        if (stripos($ct, 'multipart/form-data') !== false || stripos($ct, 'x-www-form-urlencoded') !== false) {
            return $_POST;
        }
        $raw = file_get_contents('php://input');
        $data = json_decode($raw ?: '[]', true);
        return is_array($data) ? $data : [];
    }

    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }
}
