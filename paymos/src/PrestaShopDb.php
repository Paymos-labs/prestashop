<?php
/**
 * PrestaShop database adapter for Paymos stores.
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
 * DbInterface implementation over PrestaShop's \Db singleton.
 *
 * PrestaShop's \Db::insert() interpolates string values verbatim without
 * escaping, and with $null_values = true also turns intentional empty strings
 * ('') into SQL NULL (breaking NOT NULL columns). We therefore escape every
 * string value explicitly via \Db::escape($value, true) and map explicit PHP
 * null to PrestaShop's SQL NULL literal marker while passing $null_values=false.
 *
 * Duplicate-key inserts return false (not throw) so EventStore dedup handles
 * concurrent redeliveries cleanly across PrestaShop 8 and 9.
 */
final class PrestaShopDb implements DbInterface
{
    /** MySQL "Duplicate entry for key" error number. */
    private const ERR_DUP_ENTRY = 1062;

    /** @var \Db */
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db !== null ? $db : \Db::getInstance();
    }

    public function execute($sql)
    {
        return (bool) $this->db->execute($sql);
    }

    public function getValue($sql)
    {
        $value = $this->db->getValue($sql, false);

        return $value === false || $value === null ? '' : (string) $value;
    }

    public function getRow($sql)
    {
        $row = $this->db->getRow($sql, false);

        return is_array($row) && count($row) > 0 ? $row : null;
    }

    public function getRows($sql)
    {
        $rows = $this->db->executeS($sql);

        return is_array($rows) ? $rows : array();
    }

    /**
     * Duplicate-key inserts must report false, never throw: that is how the webhook
     * event store recognises a redelivery. PrestaShop 8 raises a plain
     * PrestaShopException here rather than the PrestaShopDatabaseException one would
     * expect, so catching only the latter let every repeated webhook escape as a fatal
     * — a 500 that Paymos then retries forever. PrestaShopDatabaseException extends
     * PrestaShopException, so the wider catch covers both.
     */
    public function insert($table, array $row)
    {
        $escaped = $this->prepareInsertRow($row);

        try {
            return (bool) $this->db->insert($table, $escaped, false, true, \Db::INSERT, false);
        } catch (\PrestaShopException $e) {
            if ((int) $this->db->getNumberError() === self::ERR_DUP_ENTRY) {
                return false;
            }

            throw $e;
        }
    }

    public function escape($value)
    {
        if (is_object($this->db) && method_exists($this->db, 'escape')) {
            return (string) $this->db->escape((string) $value, true);
        }

        return addslashes((string) $value);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function prepareInsertRow(array $row)
    {
        $escaped = array();
        foreach ($row as $column => $value) {
            if ($value === null) {
                $escaped[$column] = array('type' => 'sql', 'value' => 'NULL');
            } elseif (is_bool($value)) {
                $escaped[$column] = (int) $value;
            } elseif (is_int($value) || is_float($value)) {
                $escaped[$column] = $value;
            } else {
                $escaped[$column] = $this->escape((string) $value);
            }
        }

        return $escaped;
    }
}
