<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';

/**
 * Простейшая авторизация администратора: логин по паролю -> токен в сессии
 * (PHP-сессия) + поддержка X-Admin-Token для API.
 */
final class Auth
{
    public static function startSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start([
                'cookie_httponly' => true,
                'cookie_samesite' => 'Lax',
            ]);
        }
    }

    public static function attempt(string $username, string $password): bool
    {
        self::startSession();
        $st = Database::pdo()->prepare('SELECT * FROM admins WHERE username = ?');
        $st->execute([$username]);
        $admin = $st->fetch();
        if ($admin && password_verify($password, (string)($admin['password'] ?? $admin['password_hash'] ?? ''))) {
            $_SESSION['admin_id'] = (int)$admin['id'];
            $_SESSION['admin_user'] = $admin['username'];
            return true;
        }
        return false;
    }

    public static function check(): bool
    {
        self::startSession();
        return isset($_SESSION['admin_id']);
    }

    public static function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        session_destroy();
    }

    /** Завершает request с 401, если админ не авторизован */
    public static function requireAdmin(): void
    {
        if (!self::check()) {
            Http::error('Требуется авторизация администратора', 401);
        }
    }
}
