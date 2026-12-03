<?php
/**
 * Инициализация dev-базы SQLite (без MySQL).
 *   php site/server-php/scripts/init_sqlite.php [путь.sqlite]
 * Путь по умолчанию: site/server-php/data/wheel.sqlite
 * (в local-config.php укажите: 'db' => ['driver'=>'sqlite', 'database'=>__DIR__.'/../data/wheel.sqlite'])
 */
$dbFile = $argv[1] ?? dirname(__DIR__) . '/data/wheel.sqlite';
@mkdir(dirname($dbFile), 0775, true);

// schema ищет в репозитории (../sql относительно site/) и рядом с деплоем (server-php/sql)
$candidates = [
    dirname(__DIR__, 3) . '/sql/schema-sqlite.sql', // repo: /workspace/sql
    dirname(__DIR__) . '/sql/schema-sqlite.sql',    // deploy: site/server-php/sql
];
$schemaSql = false;
foreach ($candidates as $f) { if (is_file($f)) { $schemaSql = file_get_contents($f); break; } }
if ($schemaSql === false) exit("Не найден sql/schema-sqlite.sql (искали: " . implode(', ', $candidates) . ")\n");

$pdo = new PDO('sqlite:' . $dbFile);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec($schemaSql);

// мягкая миграция существующих dev-баз: добавляем недостающие колонки
foreach (['prizes' => ['description' => 'TEXT', 'image_path' => 'TEXT'],
          'tokens'  => ['note' => 'TEXT']] as $tbl => $cols) {
    $have = array_column($pdo->query("PRAGMA table_info($tbl)")->fetchAll(), 'name');
    foreach ($cols as $c => $type) {
        if (!in_array($c, $have, true)) $pdo->exec("ALTER TABLE $tbl ADD COLUMN $c $type");
    }
}

// админ admin/admin123
$hash = password_hash('admin123', PASSWORD_DEFAULT);
$pdo->prepare('INSERT OR IGNORE INTO admins (username, password) VALUES (?,?)')->execute(['admin', $hash]);

// настройки
$set = $pdo->prepare('INSERT OR IGNORE INTO settings (skey,svalue) VALUES (?,?)');
$set->execute(['manager_email', 'manager@krzmi.example']);
$set->execute(['site_title', 'Колесо фортуны KRZMI']);

// призы (если таблица пуста) — те же, что в sql/schema.sql
$n = (int)$pdo->query('SELECT COUNT(*) FROM prizes')->fetchColumn();
if ($n === 0) {
    $prizes = [
        ['Банный халат', '#E74C3C', 2], ['Полотенце', '#E67E22', 5], ['Термос', '#F1C40F', 5],
        ['Рюкзак', '#2ECC71', 3], ['Термокружка', '#1ABC9C', 8], ['Безрукавка', '#3498DB', 4],
        ['Шоппер', '#9B59B6', 6], ['Панно', '#8E44AD', 3], ['Шампанское', '#C0392B', 1],
        ['Бутылочница', '#7F8C8D', 2], ['Скидка 10%', '#2980B9', 50], ['Худи', '#16A085', 4],
    ];
    $st = $pdo->prepare('INSERT INTO prizes (name,color,stock,initial_stock,weight,is_active,sort_order) VALUES (?,?,?,?,1,1,?)');
    foreach ($prizes as $i => [$name, $color, $stock]) $st->execute([$name, $color, $stock, $stock, $i + 1]);
}

echo "OK: база $dbFile готова. Логин: admin / admin123\n";
echo "В local-config.php укажите:\n  'db' => ['driver'=>'sqlite', 'database'=>'$dbFile'],\n";
