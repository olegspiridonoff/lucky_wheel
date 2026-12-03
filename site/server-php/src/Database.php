<?php
declare(strict_types=1);

/**
 * Простая обёртка над PDO (MySQL). Singleton.
 */
final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            // config.php — базовые (продовые) настройки; local-config.php — локальные переопределения
            $cfg = require __DIR__ . '/../config/config.php';
            $localFile = __DIR__ . '/../config/local-config.php';
            if (is_file($localFile)) {
                $local = require $localFile;
                if (!empty($local['db'])) {
                    $cfg['db'] = array_merge($cfg['db'], $local['db']);
                }
            }
            $db  = $cfg['db'];
            if (($db['driver'] ?? 'mysql') === 'sqlite') {
                // dev-режим без MySQL: файл БД + sql/schema-sqlite.sql (см. scripts/init_sqlite.php)
                $file = $db['database'] ?? (__DIR__ . '/../data/wheel.sqlite');
                if (!is_file($file)) {
                    throw new RuntimeException(
                        'SQLite-файл не найден: ' . $file . '. Создайте: php site/server-php/scripts/init_sqlite.php'
                    );
                }
                self::$pdo = new PDO('sqlite:' . $file, null, null, [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);
                self::$pdo->exec('PRAGMA foreign_keys = ON');
                return self::$pdo;
            }
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $db['host'], $db['port'], $db['dbname'], $db['charset'] ?? 'utf8mb4'
            );
            self::$pdo = new PDO($dsn, $db['user'], $db['pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        }
        return self::$pdo;
    }
}
