<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Mailer.php';

/**
 * Ядро бизнес-логики колеса фортуны:
 *  - получение призов для колеса (публично, без остатков)
 *  - валидация токена
 *  - атомарная крутка с выбором приза пропорционально остатку
 */
final class WheelService
{
    /** MySQL требует/поддерживает FOR UPDATE; SQLite — нет */
    private static function isMysql(PDO $pdo): bool
    {
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }
    /** Сегменты колеса для клиента (без информации об остатках!) */
    public static function segments(): array
    {
        $rows = Database::pdo()->query(
            'SELECT id, name, color, image_path, description
               FROM prizes
              WHERE is_active = 1
              ORDER BY sort_order, id'
        )->fetchAll();
        return $rows;
    }

    /** Статус токена для отображения страницы клиенту */
    public static function tokenStatus(string $token): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT t.id AS token_id, t.token, t.used, t.spun_at, t.expires_at,
                    c.id AS client_id, c.full_name, c.email, c.phone, c.order_no,
                    p.name AS prize_name, p.color AS prize_color, p.id AS prize_id,
                    p.image_path AS prize_image, p.description AS prize_description
               FROM tokens t
               JOIN clients c ON c.id = t.client_id
          LEFT JOIN prizes p ON p.id = t.prize_id
              WHERE t.token = ?'
        );
        $st->execute([$token]);
        $row = $st->fetch();
        if (!$row) {
            return ['valid' => false, 'reason' => 'invalid_token'];
        }
        if ($row['expires_at'] !== null && strtotime($row['expires_at']) < time()) {
            return ['valid' => false, 'reason' => 'expired', 'client' => $row['full_name']];
        }
        if ((int)$row['used'] === 1) {
            // уже крутили — вернуть результат, повторная крутка запрещена
            return [
                'valid'  => true,
                'used'   => true,
                'client' => ['name' => $row['full_name'], 'order_no' => $row['order_no']],
                'win'    => $row['prize_name'] !== null ? [
                    'prize_id'   => (int)$row['prize_id'],
                    'prize_name' => $row['prize_name'],
                    'name'       => $row['prize_name'],
                    'color'      => $row['prize_color'],
                    'image_path' => $row['prize_image'] ?? null,
                    'description' => $row['prize_description'] ?? null,
                    'spun_at'    => $row['spun_at'],
                ] : null,
            ];
        }
        return [
            'valid'  => true,
            'used'   => false,
            'client' => ['name' => $row['full_name'], 'order_no' => $row['order_no']],
        ];
    }

    /**
     * Крутка колеса. Атомарно: блокирует строки призов, выбирает победителя
     * взвешенно по остатку (stock*weight; stock=0 -> шанс 0%), списывает 1 шт.,
     * помечает токен использованным, пишет win и шлёт письмо менеджеру.
     */
    public static function spin(string $token): array
    {
        $pdo = Database::pdo();

        $st = $pdo->prepare('SELECT id, client_id, used, expires_at FROM tokens WHERE token = ?');
        $st->execute([$token]);
        $tok = $st->fetch();

        if (!$tok) {
            self::log(null, null, null, 'invalid_token');
            return ['ok' => false, 'error' => 'Токен не найден или ссылка некорректна.', 'code' => 404];
        }
        if ($tok['expires_at'] !== null && strtotime($tok['expires_at']) < time()) {
            self::log((int)$tok['id'], (int)$tok['client_id'], null, 'expired');
            return ['ok' => false, 'error' => 'Срок действия ссылки истёк.', 'code' => 410];
        }

        $pdo->beginTransaction();
        try {
            // Защита от повторной крутки на уровне транзакции
            $st = $pdo->prepare('SELECT used FROM tokens WHERE id = ?'
                . (self::isMysql($pdo) ? ' FOR UPDATE' : '')); // SQLite не поддерживает FOR UPDATE
            $st->execute([$tok['id']]);
            if ((int)$st->fetchColumn() === 1) {
                $pdo->rollBack();
                self::log((int)$tok['id'], (int)$tok['client_id'], null, 'already_used');
                return ['ok' => false, 'error' => 'Эта ссылка уже была использована.', 'code' => 409];
            }

            // Активные призы с остатком > 0, блокируем строки.
            // ПОРЯДОК = как у segments() (sort_order, id): индекс победителя
            // должен совпадать с индексом сегмента на колесе фронтенда.
            $prizes = $pdo->query(
                'SELECT id, name, color, image_path, description, stock, weight
                   FROM prizes
                  WHERE is_active = 1 AND stock > 0
                  ORDER BY sort_order, id'
                  . (self::isMysql($pdo) ? ' FOR UPDATE' : '') // SQLite не поддерживает FOR UPDATE
            )->fetchAll();

            if (!$prizes) {
                $pdo->rollBack();
                self::log((int)$tok['id'], (int)$tok['client_id'], null, 'no_prizes');
                return ['ok' => false, 'error' => 'Призы закончились. Свяжитесь с менеджером.', 'code' => 503];
            }

            $winner = self::pickWeighted($prizes);

            // Списываем 1 штуку (страховка stock > 0 в условии UPDATE)
            $upd = $pdo->prepare('UPDATE prizes SET stock = stock - 1 WHERE id = ? AND stock > 0');
            $upd->execute([$winner['id']]);
            if ($upd->rowCount() !== 1) {
                // гонкая ситуация — приз только что закончился
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Приз только что закончился, попробуйте ещё раз.', 'code' => 409];
            }

            $now = self::isMysql($pdo) ? 'NOW()' : "datetime('now')"; // SQLite не знает NOW()
            $pdo->prepare("UPDATE tokens SET used = 1, spun_at = $now, prize_id = ? WHERE id = ?")
                ->execute([$winner['id'], $tok['id']]);

            // wins.prize_name есть в актуальных схемах; в старых БД её может не быть
            // (если авто-миграция ещё не отработала) — вставляем без неё через JOIN-фолбэк.
            try {
                $pdo->prepare('INSERT INTO wins (token_id, client_id, prize_id, prize_name) VALUES (?,?,?,?)')
                    ->execute([$tok['id'], $tok['client_id'], $winner['id'], $winner['name']]);
            } catch (PDOException $e) {
                if (!preg_match('/prize_name/i', $e->getMessage())) throw $e;
                $pdo->prepare('INSERT INTO wins (token_id, client_id, prize_id) VALUES (?,?,?)')
                    ->execute([$tok['id'], $tok['client_id'], $winner['id']]);
            }

            $winId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        self::log((int)$tok['id'], (int)$tok['client_id'], (int)$winner['id'], 'won');

        // Данные клиента для письма
        $cs = $pdo->prepare('SELECT * FROM clients WHERE id = ?');
        $cs->execute([$tok['client_id']]);
        $client = $cs->fetch() ?: [];

        // Письмо менеджеру (не критично для успеха операции).
        // Подробный результат пишем в error_log — иначе «письмо не пришло» неотличимо
        // от «ошибка SMTP» / «кривой адрес» / «конфиг не перечитан».
        $mailRes = Mailer::notifyWinDetailed($client, $winner);
        $emailed = (bool)$mailRes['ok'];
        if (!$emailed) {
            self::log((int)$tok['id'], (int)$tok['client_id'], (int)$winner['id'], 'mail_fail');
            error_log('WheelService: письмо о выигрыше НЕ отправлено: ' . ($mailRes['error'] ?? '?')
                . " (to={$mailRes['to']}, источник адреса: {$mailRes['to_source']})");
        } elseif (!empty($mailRes['note'])) {
            error_log('WheelService: ' . $mailRes['note']);
        }
        $pdo->prepare('UPDATE wins SET emailed = ? WHERE id = ?')->execute([$emailed ? 1 : 0, $winId]);

        // Индекс выбранного сегмента среди ВСЕХ активных сегментов —
        // фронтенд домножит его до нужного угла остановки колеса
        $allIds = array_column(self::segments(), 'id');
        $index = array_search((int)$winner['id'], array_map('intval', $allIds), true);

        return [
            'ok' => true,
            'win' => [
                'prize_id'   => (int)$winner['id'],
                'name'       => $winner['name'],
                'color'      => $winner['color'],
                'image_path' => $winner['image_path'],
                'description' => $winner['description'] ?? null,
                'segment_index' => $index !== false ? (int)$index : 0,
                'remaining'  => (int)$winner['stock'] - 1,
            ],
            'client' => ['name' => $client['full_name'] ?? null],
        ];
    }

    /**
     * Взвешенный псевдослучайный выбор: вероятность приза
     * пропорциональна stock * weight. При stock=0 приз не участвует.
     */
    private static function pickWeighted(array $prizes): array
    {
        $total = 0.0;
        foreach ($prizes as $p) {
            $total += max(0, (int)$p['stock']) * max(0.001, (float)$p['weight']);
        }
        $r = mt_rand() / mt_getrandmax() * $total; // (0, total]
        $acc = 0.0;
        foreach ($prizes as $p) {
            $acc += max(0, (int)$p['stock']) * max(0.001, (float)$p['weight']);
            if ($r <= $acc) {
                return $p;
            }
        }
        return end($prizes);
    }

    private static function log(?int $tokenId, ?int $clientId, ?int $prizeId, string $result): void
    {
        try {
            Database::pdo()->prepare(
                'INSERT INTO spin_log (token_id, client_id, prize_id, result) VALUES (?,?,?,?)'
            )->execute([$tokenId, $clientId, $prizeId, $result]);
        } catch (Throwable) {
            // журнал не должен ломать основной поток
        }
    }
}
