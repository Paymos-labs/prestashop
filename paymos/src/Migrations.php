<?php
/**
 * Database schema installer and uninstaller for Paymos PrestaShop tables.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

declare(strict_types=1);

namespace PaymosPrestaShop;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Owns the module tables. `event_id` is the PRIMARY KEY of the dedup table —
 * a unique-key insert is the only race-proof dedup primitive, exactly as the
 * Paymos plugin canon mandates.
 */
final class Migrations
{
    public const INVOICES_TABLE = 'paymos_invoice';
    public const EVENTS_TABLE = 'paymos_webhook_event';

    public static function install($db)
    {
        $invoiceTable = self::table(self::INVOICES_TABLE);
        $eventTable = self::table(self::EVENTS_TABLE);

        $db->execute('CREATE TABLE IF NOT EXISTS `' . $invoiceTable . '` (
            `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_order` INT(11) UNSIGNED NOT NULL,
            `id_cart` INT(11) UNSIGNED NOT NULL,
            `paymos_invoice_id` VARCHAR(128) NOT NULL,
            `external_order_id` VARCHAR(191) NOT NULL,
            `environment` VARCHAR(16) NOT NULL,
            `project_id` VARCHAR(128) NOT NULL,
            `amount` VARCHAR(64) NOT NULL,
            `currency` VARCHAR(16) NOT NULL,
            `payment_url` MEDIUMTEXT NOT NULL,
            `status` VARCHAR(64) NOT NULL,
            `renew_count` INT(11) UNSIGNED NOT NULL DEFAULT 0,
            `paid_late_noted` VARCHAR(128) NULL,
            `created_at` DATETIME NULL,
            `updated_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `paymos_invoice_id` (`paymos_invoice_id`),
            UNIQUE KEY `external_order_id` (`external_order_id`),
            KEY `id_order` (`id_order`),
            KEY `id_cart` (`id_cart`),
            KEY `environment` (`environment`),
            KEY `project_id` (`project_id`),
            KEY `status` (`status`)
        ) ENGINE=' . self::engine() . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

        $db->execute('CREATE TABLE IF NOT EXISTS `' . $eventTable . '` (
            `event_id` VARCHAR(128) NOT NULL,
            `owner_token` CHAR(32) NOT NULL DEFAULT \'\',
            `expires_at` INT(11) UNSIGNED NOT NULL,
            `created_at` INT(11) UNSIGNED NOT NULL,
            PRIMARY KEY (`event_id`),
            KEY `expires_at` (`expires_at`)
        ) ENGINE=' . self::engine() . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

        if (count($db->getRows('SHOW COLUMNS FROM `' . $eventTable . '` LIKE \'owner_token\'')) === 0) {
            try {
                $db->execute('ALTER TABLE `' . $eventTable . '` ADD COLUMN `owner_token` CHAR(32) NOT NULL DEFAULT \'\'');
            } catch (\Throwable $e) {
                // A shop whose ALTER failed keeps working until the next
                // request retries it; expired rows still age out by TTL.
            }
        }

        if (count($db->getRows('SHOW COLUMNS FROM `' . $invoiceTable . '` LIKE \'paid_late_noted\'')) === 0) {
            $db->execute('ALTER TABLE `' . $invoiceTable . '` ADD COLUMN `paid_late_noted` VARCHAR(128) NULL');
        }

        $paymentUrlColumns = $db->getRows('SHOW COLUMNS FROM `' . $invoiceTable . '` LIKE \'payment_url\'');
        if (count($paymentUrlColumns) > 0 && is_array($paymentUrlColumns[0])) {
            $rawType = isset($paymentUrlColumns[0]['Type'])
                ? $paymentUrlColumns[0]['Type']
                : (isset($paymentUrlColumns[0]['type']) ? $paymentUrlColumns[0]['type'] : '');
            $columnType = strtolower(trim((string) $rawType));
            if ($columnType === 'text' || $columnType === 'tinytext' || strpos($columnType, 'varchar') === 0) {
                $db->execute('ALTER TABLE `' . $invoiceTable . '` MODIFY COLUMN `payment_url` MEDIUMTEXT NOT NULL');
            }
        }

        RefundIntentStore::install($db);

        return true;
    }

    public static function uninstall($db)
    {
        $db->execute('DROP TABLE IF EXISTS `' . self::table(self::EVENTS_TABLE) . '`');
        $hasFinancialHistory = false;
        $historyTables = array(
            self::table(self::INVOICES_TABLE),
            self::table('paymos_refund_intent'),
            self::table('paymos_refund_projection'),
            self::table('paymos_refund_unbound'),
        );
        foreach ($historyTables as $table) {
            if (count($db->getRows('SHOW TABLES LIKE \'' . $db->escape($table) . '\'')) > 0
                && count($db->getRows('SELECT * FROM `' . $table . '` LIMIT 1')) > 0) {
                $hasFinancialHistory = true;
            }
        }
        if (!$hasFinancialHistory) {
            $db->execute('DROP TABLE IF EXISTS `' . self::table(self::INVOICES_TABLE) . '`');
            foreach (array('installation', 'intent', 'projection', 'unbound') as $name) {
                $db->execute('DROP TABLE IF EXISTS `' . self::table('paymos_refund_' . $name) . '`');
            }
        }

        return true;
    }

    public static function table($name)
    {
        $prefix = defined('_DB_PREFIX_') ? constant('_DB_PREFIX_') : '';

        return $prefix . $name;
    }

    private static function engine()
    {
        return defined('_MYSQL_ENGINE_') ? constant('_MYSQL_ENGINE_') : 'InnoDB';
    }
}
