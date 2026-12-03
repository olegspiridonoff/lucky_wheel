<?php
/**
 * ЛОКАЛЬНАЯ конфигурация разработки (SMTP + БД).
 *
 * Скопируйте этот файл в local-config.php и укажите свои данные:
 *   copy    site\server-php\config\local-config.php.example site\server-php\config\local-config.php   (Windows)
 *   cp      site/server-php/config/local-config.php.example site/server-php/config/local-config.php   (Linux/macOS)
 *
 * config/local-config.php НЕ должен попадать в git (в нём пароли).
 *
 * Как это работает:
 *   - config/config.php — базовые/продовые настройки (структура, дефолты);
 *   - config/local-config.php — только то, что отличается локально.
 *     Секции db и smtp merging'ятся поверх config.php (Database::pdo(), Mailer::cfg()),
 *     скалярные ключи перезаписываются. Если файла нет — используется config.php как есть.
 */
return [

    /* ---------- База данных (переопределяет db из config.php по полям) ---------- */
    'db' => [
        // ВРЕМЕННО (проверка без MySQL): driver=sqlite. Для прода верните mysql ниже.
        'driver'   => 'sqlite',
        'database' => __DIR__ . '/../data/wheel.sqlite',
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'dbname'  => 'krzmi_wheel',
        'user'    => 'wheel',
        'pass'    => 'wheel',
        'charset' => 'utf8mb4',
    ],

    /* ---------- Почта ---------- */
    // 'log'       — письма пишутся в server-php/logs/mail.log (по умолчанию для разработки)
    // 'mail'      — встроенная PHP mail() (нужен MTA на машине)
    // 'smtp'      — SMTP напрямую, реализация в src/Mailer.php, без зависимостей
    // 'phpmailer' — через PHPMailer (composer require phpmailer/phpmailer), секция smtp та же
    // ВНИМАНИЕ: при 'log' письма НЕ уходят на почту, а только пишутся в
    // server-php/logs/mail.log. Для боевой отправки поставьте 'smtp'.
    'mail_transport' => 'log',

    'manager_email' => 'manager@krzmi.example',   // кому слать уведомления о выигрышах
    'mail_from'     => 'no-reply@krzmi.example',  // адрес отправителя

    /* ---------- SMTP (используется при mail_transport = 'smtp' или 'phpmailer') ---------- */
    'smtp' => [
        'host'       => 'smtp.timeweb.ru',  // пример; smtp.yandex.ru:465, smtp.gmail.com:465 и т.п.
        'port'       => 465,                // 465 = SSL, 587 = STARTTLS
        'username'   => 'info@krzmi.ru',    // логин (обычно полный адрес ящика)
        'password'   => 'APP_ИЛИ_ЯЩИЧНЫЙ_ПАРОЛЬ',
        'encryption' => 'ssl',              // 'ssl' | 'starttls' | 'tls' | '' (без шифрования)
        'from_name'  => 'Колесо KRZMI',     // отображаемое имя отправителя (необязательно)
        'timeout'    => 10,                 // секунд на коннект/чтение
        'verify_peer'=> true,               // false — только для самоподписанных сертификатов в локации
    ],

    /* ---------- Прочее (переопределяет одноимённые ключи config.php) ---------- */
    'frontend_url' => 'http://localhost:5173',  // база для генерации ссылок клиенту в админке
    'app_secret'   => 'CHANGE_ME_LOCAL_DEV_SECRET',
];
