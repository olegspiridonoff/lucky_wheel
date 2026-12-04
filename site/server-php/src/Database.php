<?php
declare(strict_types=1);

/**
 * Простая обёртка над PDO (MySQL). Singleton.
 */
final class Database
{
    private static ?PDO $pdo = null;
    /** @var array<string,bool>|null выполненные авто-миграции */
    private static ?array $migrated = null;

    /**
     * Авто-миграция: добавляет недостающие колонки, если БД создана старой версией
     * схемы. Без этого SELECT ... description падает с SQLSTATE 42S22, а spin()
     * на уровне вызова (public.php) превращает это в обобщённую ошибку.
     * Вызывается сразу после открытия соединения — до первого запроса.
     */
    private static function autoMigrate(PDO $pdo): void
    {
        if (self::$migrated !== null) {
            return;
        }
        self::$migrated = [];
        try {
            $isSqlite = str_starts_with((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME), 'sqlite');
            // таблица => [колонка => тип]
            $need = [
                'prizes' => ['description' => $isSqlite ? 'TEXT' : 'VARCHAR(500) DEFAULT NULL',
                             'image_path'  => $isSqlite ? 'TEXT' : 'VARCHAR(255) DEFAULT NULL'],
                'tokens' => ['note'        => $isSqlite ? 'TEXT' : 'VARCHAR(255) DEFAULT NULL'],
                // снапшот названия приза на момент выигрыша (в MySQL-схеме есть,
                // в старых SQLite-базах отсутствовал — spin падал с «no column named prize_name»)
                'wins'   => ['prize_name'  => $isSqlite ? "TEXT DEFAULT ''" : "VARCHAR(150) NOT NULL DEFAULT ''"],
            ];
            foreach ($need as $tbl => $cols) {
                if ($isSqlite) {
                    $have = array_column($pdo->query("PRAGMA table_info($tbl)")->fetchAll(), 'name');
                } else {
                    $db = $pdo->query('SELECT DATABASE()')->fetchColumn();
                    $have = array_column(
                        $pdo->query("SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS
                                      WHERE TABLE_SCHEMA = " . $pdo->quote((string)$db) . "
                                        AND TABLE_NAME = " . $pdo->quote($tbl))->fetchAll(),
                        'name'
                    );
                }
                if (!$have) {
                    continue; // таблицы нет — пусть основной код даст понятную ошибку
                }
                foreach ($cols as $c => $type) {
                    if (!in_array($c, $have, true)) {
                        $after = ($c === 'description') ? ' AFTER name' : '';
                        $pdo->exec("ALTER TABLE $tbl ADD COLUMN $c $type" . ($isSqlite ? '' : $after));
                        self::$migrated["$tbl.$c"] = true;
                        error_log("Database: авто-миграция — добавлена колонка $tbl.$c");
                    }
                }
            }
        } catch (Throwable $e) {
            // миграция — не критична; реальная ошибка всплывёт при первом же SELECT
            error_log('Database: авто-миграция не выполнена: ' . $e->getMessage());
        }
    }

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
                self::autoMigrate(self::$pdo);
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
            self::autoMigrate(self::$pdo);
        }
        return self::$pdo;
    }
}
