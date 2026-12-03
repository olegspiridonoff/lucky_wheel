<?php
declare(strict_types=1);

/**
 * Создание/обновление администратора. Запуск из CLI:
 *   php site/server-php/scripts/create_admin.php <username> <password>
 */
require_once __DIR__ . '/../src/Database.php';

$username = $argv[1] ?? 'admin';
$password = $argv[2] ?? null;

if (!$password) {
    fwrite(STDERR, "Использование: php create_admin.php <username> <password>\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
$pdo  = Database::pdo();

$st = $pdo->prepare(
    'INSERT INTO admins (username, password) VALUES (?, ?)
     ON CONFLICT(username) DO UPDATE SET password = excluded.password'
);
$st->execute([$username, $hash]);

echo "OK: администратор '$username' создан/обновлён.\n";
