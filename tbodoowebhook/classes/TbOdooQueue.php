<?php
/**
 * Odoo Webhooks by Terrabit
 *
 * @author    Terrabit Solutions SRL
 * @copyright 2026 Terrabit Solutions SRL
 * @license   https://opensource.org/licenses/MIT MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The outbox of the module: one row per event to deliver, kept afterwards as the delivery log.
 *
 * A hook only writes here and never calls Odoo, so placing an order never waits on Odoo.
 * Rows are claimed one at a time with a short lease (locked_until), so the shutdown sender
 * and the cron never deliver the same row twice.
 */
class TbOdooQueue
{
    const TABLE = 'tbodoo_queue';

    const STATE_PENDING = 'pending';
    const STATE_DELIVERED = 'delivered';
    const STATE_FAILED = 'failed';

    const EVENT_ORDER_CREATED = 'order.created';
    const EVENT_ORDER_STATUS = 'order.status_changed';

    /** Minutes to wait after the n-th failed attempt; the last value repeats. */
    const BACKOFF_MINUTES = [1, 5, 15, 60, 360];
    const MAX_ATTEMPTS = 10;
    const LEASE_SECONDS = 120;

    const KEEP_DELIVERED_DAYS = 30;
    const KEEP_FAILED_DAYS = 90;

    /** Times come from MySQL, the same clock as the NOW() of the due queries. */
    const SQL_NOW = ['type' => 'sql', 'value' => 'NOW()'];

    /**
     * @return string
     */
    public static function table()
    {
        return _DB_PREFIX_ . self::TABLE;
    }

    /**
     * @return bool
     */
    public static function install()
    {
        $sql = 'CREATE TABLE IF NOT EXISTS `' . self::table() . '` (
            `id_tbodoo_queue` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_shop` INT UNSIGNED NOT NULL DEFAULT 0,
            `id_order` INT UNSIGNED NOT NULL DEFAULT 0,
            `event` VARCHAR(64) NOT NULL,
            `event_id` CHAR(36) NOT NULL,
            `payload` MEDIUMTEXT NOT NULL,
            `state` VARCHAR(16) NOT NULL DEFAULT \'pending\',
            `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
            `next_try` DATETIME NOT NULL,
            `locked_until` DATETIME NULL DEFAULT NULL,
            `lock_token` CHAR(32) NULL DEFAULT NULL,
            `http_code` INT NOT NULL DEFAULT 0,
            `response` TEXT NULL,
            `error` VARCHAR(255) NULL DEFAULT NULL,
            `date_add` DATETIME NOT NULL,
            `date_upd` DATETIME NOT NULL,
            `delivered_at` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`id_tbodoo_queue`),
            KEY `state_next_try` (`state`, `next_try`),
            KEY `order_shop_state` (`id_order`, `id_shop`, `state`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4';

        return (bool) Db::getInstance()->execute($sql);
    }

    /**
     * @return bool
     */
    public static function uninstall()
    {
        return (bool) Db::getInstance()->execute('DROP TABLE IF EXISTS `' . self::table() . '`');
    }

    /**
     * Queues an order event, or folds it into the pending row of the same order.
     *
     * Odoo reads the order back from PrestaShop, so one delivery per order is enough while
     * nothing has been sent yet: the pending row takes the latest status. An "order.created"
     * row stays "order.created", so Odoo knows the order may be new to it.
     *
     * @param string $event
     * @param int $idOrder
     * @param int $idShop
     * @param array $payload without event / event_id, they are set here
     *
     * @return int the id of the queue row
     */
    public static function enqueueOrderEvent($event, $idOrder, $idShop, array $payload)
    {
        $db = Db::getInstance();
        $pending = $db->getRow(
            'SELECT `id_tbodoo_queue`, `event`, `event_id`, `payload` FROM `' . self::table() . '`'
            . ' WHERE `id_order` = ' . (int) $idOrder
            . ' AND `id_shop` = ' . (int) $idShop
            . ' AND `state` = \'' . self::STATE_PENDING . '\''
            . ' AND `attempts` = 0'
            . ' AND (`locked_until` IS NULL OR `locked_until` < NOW())'
            . ' ORDER BY `id_tbodoo_queue` DESC'
        );

        if ($pending) {
            $previous = json_decode($pending['payload'], true);
            if ($pending['event'] === self::EVENT_ORDER_CREATED) {
                $event = self::EVENT_ORDER_CREATED;
            }
            if (is_array($previous) && array_key_exists('previous_state', $previous)) {
                // keep the status the order had before the first of the folded changes
                $payload['previous_state'] = $previous['previous_state'];
            }
            $payload = ['event' => $event, 'event_id' => $pending['event_id']] + $payload;
            $db->update(
                self::TABLE,
                [
                    'event' => pSQL($event),
                    'payload' => pSQL(self::encode($payload), true),
                    'date_upd' => self::SQL_NOW,
                ],
                '`id_tbodoo_queue` = ' . (int) $pending['id_tbodoo_queue']
            );

            return (int) $pending['id_tbodoo_queue'];
        }

        $eventId = TbOdooSigner::uuid4();
        $payload = ['event' => $event, 'event_id' => $eventId] + $payload;
        $now = self::SQL_NOW;
        $db->insert(self::TABLE, [
            'id_shop' => (int) $idShop,
            'id_order' => (int) $idOrder,
            'event' => pSQL($event),
            'event_id' => pSQL($eventId),
            'payload' => pSQL(self::encode($payload), true),
            'state' => self::STATE_PENDING,
            'attempts' => 0,
            'next_try' => $now,
            'date_add' => $now,
            'date_upd' => $now,
        ]);

        return (int) $db->Insert_ID();
    }

    /**
     * @param array $payload
     *
     * @return string
     */
    public static function encode(array $payload)
    {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Takes a lease on a due row. Returns the row, or false when it is not due or someone else has it.
     *
     * @param int $id
     * @param bool $force claim it even if its next try is later (the Retry button)
     *
     * @return array|false
     */
    public static function claim($id, $force = false)
    {
        $token = bin2hex(random_bytes(16));
        $db = Db::getInstance();
        $db->execute(
            'UPDATE `' . self::table() . '`'
            . ' SET `locked_until` = DATE_ADD(NOW(), INTERVAL ' . (int) self::LEASE_SECONDS . ' SECOND),'
            . ' `lock_token` = \'' . pSQL($token) . '\''
            . ' WHERE `id_tbodoo_queue` = ' . (int) $id
            . ' AND `state` = \'' . self::STATE_PENDING . '\''
            . ($force ? '' : ' AND `next_try` <= NOW()')
            . ' AND (`locked_until` IS NULL OR `locked_until` < NOW())'
        );
        if ((int) $db->Affected_Rows() !== 1) {
            return false;
        }

        $row = $db->getRow(
            'SELECT * FROM `' . self::table() . '` WHERE `id_tbodoo_queue` = ' . (int) $id
            . ' AND `lock_token` = \'' . pSQL($token) . '\''
        );

        return $row ?: false;
    }

    /**
     * The ids of the rows due now, oldest first.
     *
     * @param int $limit
     *
     * @return int[]
     */
    public static function dueIds($limit)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT `id_tbodoo_queue` FROM `' . self::table() . '`'
            . ' WHERE `state` = \'' . self::STATE_PENDING . '\' AND `next_try` <= NOW()'
            . ' AND (`locked_until` IS NULL OR `locked_until` < NOW())'
            . ' ORDER BY `next_try` ASC, `id_tbodoo_queue` ASC LIMIT ' . (int) $limit
        );

        return array_map('intval', array_column($rows ?: [], 'id_tbodoo_queue'));
    }

    /**
     * Records the outcome of an attempt and releases the lease.
     *
     * @param array $row the claimed row
     * @param array $result from TbOdooSender::send()
     */
    public static function recordAttempt(array $row, array $result)
    {
        $attempts = (int) $row['attempts'] + 1;
        $now = self::SQL_NOW;
        $data = [
            'attempts' => $attempts,
            'http_code' => (int) $result['http_code'],
            'response' => pSQL($result['response'], true),
            'error' => pSQL(Tools::substr((string) $result['error'], 0, 255)),
            'locked_until' => null,
            'lock_token' => null,
            'date_upd' => $now,
        ];

        if ($result['outcome'] === TbOdooSender::OUTCOME_DELIVERED) {
            $data['state'] = self::STATE_DELIVERED;
            $data['delivered_at'] = $now;
        } elseif ($result['outcome'] === TbOdooSender::OUTCOME_FAILED || $attempts >= self::MAX_ATTEMPTS) {
            $data['state'] = self::STATE_FAILED;
        } else {
            $data['next_try'] = [
                'type' => 'sql',
                'value' => 'DATE_ADD(NOW(), INTERVAL ' . (int) self::backoffMinutes($attempts) . ' MINUTE)',
            ];
        }

        Db::getInstance()->update(self::TABLE, $data, '`id_tbodoo_queue` = ' . (int) $row['id_tbodoo_queue'], 0, true);
    }

    /**
     * @param int $attempts the attempts made so far, at least 1
     *
     * @return int
     */
    public static function backoffMinutes($attempts)
    {
        $steps = self::BACKOFF_MINUTES;
        $index = min(max($attempts, 1), count($steps)) - 1;

        return $steps[$index];
    }

    /**
     * Puts failed (or waiting) rows back in line, to be sent now.
     *
     * @param int[] $ids empty for every failed row
     *
     * @return int the number of rows requeued
     */
    public static function requeue(array $ids = [])
    {
        $where = $ids
            ? '`id_tbodoo_queue` IN (' . implode(',', array_map('intval', $ids)) . ')'
                . ' AND `state` IN (\'' . self::STATE_FAILED . '\', \'' . self::STATE_PENDING . '\')'
            : '`state` = \'' . self::STATE_FAILED . '\'';
        $db = Db::getInstance();
        $db->execute(
            'UPDATE `' . self::table() . '` SET `state` = \'' . self::STATE_PENDING . '\','
            . ' `attempts` = 0, `next_try` = NOW(), `locked_until` = NULL, `lock_token` = NULL,'
            . ' `date_upd` = NOW() WHERE ' . $where
        );

        return (int) $db->Affected_Rows();
    }

    /**
     * Deletes old delivered and failed rows.
     */
    public static function purge()
    {
        Db::getInstance()->execute(
            'DELETE FROM `' . self::table() . '` WHERE'
            . ' (`state` = \'' . self::STATE_DELIVERED . '\' AND `date_upd` < DATE_SUB(NOW(), INTERVAL '
            . (int) self::KEEP_DELIVERED_DAYS . ' DAY))'
            . ' OR (`state` = \'' . self::STATE_FAILED . '\' AND `date_upd` < DATE_SUB(NOW(), INTERVAL '
            . (int) self::KEEP_FAILED_DAYS . ' DAY))'
        );
    }

    /**
     * The latest rows, for the delivery log.
     *
     * @param string $state empty for all
     * @param int $limit
     *
     * @return array
     */
    public static function latest($state = '', $limit = 100)
    {
        $where = '';
        if (in_array($state, [self::STATE_PENDING, self::STATE_DELIVERED, self::STATE_FAILED], true)) {
            $where = ' WHERE `state` = \'' . pSQL($state) . '\'';
        }

        return Db::getInstance()->executeS(
            'SELECT `id_tbodoo_queue`, `id_shop`, `id_order`, `event`, `event_id`, `state`, `attempts`,'
            . ' `next_try`, `http_code`, `response`, `error`, `date_add`, `delivered_at`'
            . ' FROM `' . self::table() . '`' . $where
            . ' ORDER BY `id_tbodoo_queue` DESC LIMIT ' . (int) $limit
        ) ?: [];
    }

    /**
     * Row counts by state.
     *
     * @return array state => count
     */
    public static function counts()
    {
        $counts = [self::STATE_PENDING => 0, self::STATE_DELIVERED => 0, self::STATE_FAILED => 0];
        $rows = Db::getInstance()->executeS(
            'SELECT `state`, COUNT(*) AS `total` FROM `' . self::table() . '` GROUP BY `state`'
        ) ?: [];
        foreach ($rows as $row) {
            $counts[$row['state']] = (int) $row['total'];
        }

        return $counts;
    }
}
