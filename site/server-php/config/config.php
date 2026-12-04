<?php
/**
 * Пример конфигурации. Скопируйте в config.php и укажите свои данные.
 * cp site/server-php/config/config.php.example site/server-php/config/config.php
 */
return [
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'dbname'  => 'krzmi_wheel',
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],

    // Публичный URL фронтенда (для генерации ссылок клиенту)
    'frontend_url' => 'http://localhost:5173',

    // Email менеджера, куда шлются уведомления о выигрышах.
    // Может быть переопределён в таблице settings (manager_email).
    'manager_email' => 'manager@krzmi.example',
    'mail_from'     => 'no-reply@krzmi.example',

    // 'mail' | 'log' — log пишет письма в server-php/logs/mail.log (удобно для разработки)
    'mail_transport' => 'log',

    // Секрет для подписи/генерации токенов
    'app_secret' => 'CHANGE_ME_TO_RANDOM_STRING',
];
