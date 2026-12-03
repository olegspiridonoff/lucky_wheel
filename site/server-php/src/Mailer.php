<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';

/**
 * Отправка писем менеджеру о выигрышах.
 * Транспорты:
 *   'log'       — пишет письма в server-php/logs/mail.log (удобно для разработки);
 *   'mail'      — встроенная функция mail() (нужен настроенный MTA на сервере);
 *   'smtp'      — SMTP напрямую (настройки в config/local-config.php, секция smtp;
 *                 поддерживаются STARTTLS/SSL и авторизация LOGIN/PLAIN);
 *   'phpmailer' — через PHPMailer (если установлен composer require phpmailer/phpmailer).
 */
final class Mailer
{
    private const CRLF = "\r\n";

    /**
     * Коннект к MySQL. Сначала пытается использовать настройки из
     * config/local-config.php (локальная разработка), при его отсутствии —
     * из config/config.php (продовый конфиг).
     */
    public static function cfg(): array
    {
        $base = require __DIR__ . '/../config/config.php';
        $localFile = __DIR__ . '/../config/local-config.php';
        if (is_file($localFile)) {
            $local = require $localFile;
            foreach (['db', 'smtp'] as $sec) {
                if (!empty($local[$sec])) {
                    $base[$sec] = array_merge($base[$sec] ?? [], $local[$sec]);
                }
            }
            foreach (['frontend_url','manager_email','mail_from','mail_transport','app_secret'] as $k) {
                if (isset($local[$k])) {
                    $base[$k] = $local[$k];
                }
            }
        }
        return $base;
    }

    public static function notifyWin(array $client, array $prize): bool
    {
        $cfg = self::cfg();

        // email менеджера можно переопределить в таблице settings
        $to = $cfg['manager_email'] ?? '';
        try {
            $v = Database::pdo()->prepare("SELECT svalue FROM settings WHERE skey = 'manager_email'");
            $v->execute();
            $to = $v->fetchColumn() ?: $to;
        } catch (Throwable) {
            /* оставляем из конфига */
        }

        // Без Message-ID письма попадают в спам (особенно Gmail); без Date-заголовка
        // на некоторых MTA теряется порядок/тайминг. Генерируем один раз на письмо.
        $msgId = sprintf('kw-%s-%s@%s', date('YmdHis'), bin2hex(random_bytes(6)),
            preg_replace('/^[^@]*@/', '', (string)($cfg['mail_from'] ?? 'localhost')) ?: 'localhost');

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

        $transport = (string)($cfg['mail_transport'] ?? 'log');

        // Диагностика: при любом транспорте, кроме log, пишем запись в mail.log —
        // иначе «письмо не дошло» неотличимо от «письмо вообще не формировалось».
        if ($transport !== 'log') {
            $dir = __DIR__ . '/../logs';
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            file_put_contents(
                $dir . '/mail.log',
                "==== " . date('c') . " => $to | $subject [transport=$transport]\n$body\n\n",
                FILE_APPEND
            );
        }

        if ($transport === 'log') {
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

        if ($transport === 'smtp') {
            return self::sendSmtp($to, $subject, $body, $cfg, $msgId);
        }

        if ($transport === 'phpmailer') {
            $pm = __DIR__ . '/../vendor/autoload.php';
            if (!is_file($pm)) {
                error_log('Mailer: mail_transport=phpmailer, но vendor/autoload.php не найден (composer require phpmailer/phpmailer)');
                return false;
            }
            require_once $pm;
            try {
                $m = new \PHPMailer\PHPMailer(true);
                $smtp = $cfg['smtp'] ?? [];
                $m->isSMTP();
                $m->Host       = $smtp['host'] ?? '';
                $m->Port       = (int)($smtp['port'] ?? 465);
                $m->SMTPAuth   = !empty($smtp['username']);
                $m->Username   = $smtp['username'] ?? '';
                $m->Password   = $smtp['password'] ?? '';
                $enc = strtolower((string)($smtp['encryption'] ?? ''));
                if ($enc === 'ssl') { $m->SMTPSecure = 'ssl'; }
                elseif ($enc === 'tls' || $enc === 'starttls') { $m->SMTPSecure = 'tls'; }
                $m->CharSet = 'UTF-8';
                $m->setFrom((string)($cfg['mail_from'] ?? ''), (string)($smtp['from_name'] ?? ''));
                $m->addAddress($to);
                $m->Subject = $subject;
                $m->Body    = $body;
                $m->send();
                return true;
            } catch (Throwable $e) {
                error_log('Mailer PHPMailer: ' . $e->getMessage());
                return false;
            }
        }

        // mail() требует корректно настроенного MTA на сервере.
        // Передаём заголовки без последней CRLF (модификаторы-параметры 5-го аргумента).
        $mailHeaders = "From: " . ($cfg['mail_from'] ?? 'no-reply@krzmi.example') . self::CRLF
                     . 'Message-ID: <' . $msgId . '>' . self::CRLF
                     . 'MIME-Version: 1.0' . self::CRLF
                     . "Content-Type: text/plain; charset=UTF-8";
        return mail($to, '=?UTF-8?B?' . base64_encode($subject) . '=?=', $body, $mailHeaders);
    }

    /* ------------------------- SMTP (без внешних зависимостей) ------------------------- */

    private static function sendSmtp(string $to, string $subject, string $body, array $cfg, string $msgId = ''): bool
    {
        $smtp  = $cfg['smtp'] ?? [];
        $host  = (string)($smtp['host'] ?? '');
        $port  = (int)($smtp['port'] ?? 465);
        $user  = (string)($smtp['username'] ?? '');
        $pass  = (string)($smtp['password'] ?? '');
        $enc   = strtolower((string)($smtp['encryption'] ?? ($port === 465 ? 'ssl' : 'tls')));
        $from  = (string)($cfg['mail_from'] ?? $user);
        $fromName = (string)($smtp['from_name'] ?? '');

        if ($host === '' || $to === '') {
            error_log('Mailer: не задан smtp.host/manager_email в конфигурации');
            return false;
        }

        $timeout = (float)($smtp['timeout'] ?? 10);
        $remote  = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $ctx = stream_context_create(['ssl' => [
            'verify_peer'      => (bool)($smtp['verify_peer'] ?? true),
            'verify_peer_name' => (bool)($smtp['verify_peer'] ?? true),
        ]]);
        $sock = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$sock) {
            error_log("Mailer SMTP: не удалось подключиться к $remote — $errstr ($errno)");
            return false;
        }
        stream_set_timeout($sock, (int)$timeout);

        try {
            self::smtpExpect($sock, [220]);
            $ehlo = self::smtpCmd($sock, 'EHLO ' . (gethostname() ?: 'localhost'), [250]);

            if ($enc === 'starttls') {
                self::smtpCmd($sock, 'STARTTLS', [220]);
                if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('Не удалось включить STARTTLS');
                }
                $ehlo = self::smtpCmd($sock, 'EHLO ' . (gethostname() ?: 'localhost'), [250]);
            }

            if ($user !== '') {
                $mech = strtoupper($ehlo);
                if (str_contains($mech, 'AUTH=LOGIN')) {
                    self::smtpCmd($sock, 'AUTH LOGIN', [334]);
                    self::smtpCmd($sock, base64_encode($user), [334]);
                    self::smtpCmd($sock, base64_encode($pass), [235]);
                } else {
                    self::smtpCmd($sock, 'AUTH PLAIN ' .
                        base64_encode("\0" . $user . "\0" . $pass), [235]);
                }
            }

            self::smtpCmd($sock, "MAIL FROM:<{$from}>", [250]);
            self::smtpCmd($sock, "RCPT TO:<{$to}>", [250, 251]);
            self::smtpCmd($sock, 'DATA', [354]);

            $fromHeader = $fromName !== ''
                ? sprintf('"%s" <%s>', str_replace('"', '', $fromName), $from)
                : $from;
            $msg  = 'From: ' . $fromHeader . self::CRLF;
            $msg .= 'To: <' . $to . '>' . self::CRLF;
            if ($msgId !== '') {
                $msg .= 'Message-ID: <' . $msgId . '>' . self::CRLF;
            }
            $msg .= 'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=' . self::CRLF;
            $msg .= 'Date: ' . date('r') . self::CRLF;
            $msg .= 'MIME-Version: 1.0' . self::CRLF;
            $msg .= 'Content-Type: text/plain; charset=UTF-8' . self::CRLF;
            $msg .= 'Content-Transfer-Encoding: 8bit' . self::CRLF;
            $msg .= self::CRLF;
            // byte-stuffing: строки, начинающиеся с '.', удваиваются
            $lines = preg_split("/\r\n|\n/", str_replace("\r\n", "\n", $body));
            foreach ($lines as $ln) {
                $msg .= (str_starts_with($ln, '.') ? '.' . $ln : $ln) . self::CRLF;
            }
            $msg .= '.' . self::CRLF;
            self::smtpCmd($sock, $msg, [250]);
            @self::smtpCmd($sock, 'QUIT', [221]);
            return true;
        } catch (Throwable $e) {
            error_log('Mailer SMTP: ' . $e->getMessage());
            return false;
        } finally {
            fclose($sock);
        }
    }

    private static function smtpRead($sock): string
    {
        $data = '';
        while (($line = fgets($sock, 515)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break; // последняя строка многострочного ответа
            }
        }
        return $data;
    }

    private static function smtpCode(string $resp): int
    {
        return (int)substr(ltrim($resp), 0, 3);
    }

    private static function smtpExpect($sock, array $codes): string
    {
        $resp = self::smtpRead($sock);
        if (!in_array(self::smtpCode($resp), $codes, true)) {
            throw new RuntimeException('SMTP-ответ вне ожидания: ' . trim($resp));
        }
        return $resp;
    }

    /**
     * Отправка команды (или готового блока DATA, который уже сам заканчивается CRLF)
     * и ожидание кода ответа.
     */
    private static function smtpCmd($sock, string $cmd, array $codes): string
    {
        if (!str_ends_with($cmd, self::CRLF)) {
            $cmd .= self::CRLF;
        }
        fwrite($sock, $cmd);
        return self::smtpExpect($sock, $codes);
    }
}
