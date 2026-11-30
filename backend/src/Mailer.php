<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';

/**
 * Отправка писем менеджеру о выигрышах.
 * Транспорты: 'mail' (функция mail()) или 'log' (файл backend/logs/mail.log).
 */
final class Mailer
{
    public static function notifyWin(array $client, array $prize): bool
    {
        $cfg = require __DIR__ . '/../config/config.php';

        // email менеджера можно переопределить в таблице settings
        $to = $cfg['manager_email'] ?? '';
        try {
            $v = Database::pdo()->prepare("SELECT svalue FROM settings WHERE skey = 'manager_email'");
            $v->execute();
            $to = $v->fetchColumn() ?: $to;
        } catch (Throwable) {
            /* оставляем из конфига */
        }

        $subject = '🎉 Колесо фортуны KRZMI: выигрыш — ' . $prize['name'];

        $body  = "Клиент выиграл приз в колесе фортуны KRZMI.\n\n";
        $body .= "Клиент:    " . ($client['full_name'] ?? '—') . "\n";
        $body .= "Телефон:   " . ($client['phone'] ?? '—') . "\n";
        $body .= "Email:     " . ($client['email'] ?? '—') . "\n";
        $body .= "Заказ №:   " . ($client['order_no'] ?? '—') . "\n";
        $body .= "Комментарий: " . ($client['comment'] ?? '—') . "\n\n";
        $body .= "Приз:      " . $prize['name'] . "\n";
        $body .= "Остаток на складе после выдачи: " . max(0, (int)$prize['stock'] - 1) . " шт.\n\n";
        $body .= "Дата: " . date('Y-m-d H:i:s') . "\n";
        $body .= "Не забудьте связаться с клиентом для уточнения условий и сроков получения приза.\n";

        $headers = "From: " . ($cfg['mail_from'] ?? 'no-reply@krzmi.example') . "\r\n"
                 . "Content-Type: text/plain; charset=UTF-8\r\n";

        if (($cfg['mail_transport'] ?? 'log') === 'log') {
            $dir = __DIR__ . '/../logs';
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $ok = file_put_contents(
                $dir . '/mail.log',
                "==== " . date('c') . " => $to | $subject\n$body\n\n",
                FILE_APPEND
            ) !== false;
            return (bool)$ok;
        }

        // mail() требует корректно настроенного MTA на сервере
        return mail($to, '=?UTF-8?B?' . base64_encode($subject) . '=?=', $body, $headers);
    }
}
