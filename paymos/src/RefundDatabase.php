<?php
/**
 * Master-connection database adapter for Paymos refund stores.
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

/** Refund reads always use the master connection without the query cache. */
final class RefundDatabase implements DbInterface
{
    /** @var \Db */
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db ?: \Db::getInstance();
    }

    public function execute($sql)
    {
        if (!$this->db->execute($sql)) {
            throw new \RuntimeException('refund_database_write_failed');
        }
        return true;
    }

    public function getRows($sql)
    {
        $rows = $this->db->executeS($sql, true, false);
        if (!is_array($rows)) {
            throw new \RuntimeException('refund_database_read_failed');
        }
        return $rows;
    }

    public function getRow($sql)
    {
        $rows = $this->getRows($sql);
        return count($rows) ? $rows[0] : null;
    }

    public function getValue($sql)
    {
        $row = $this->getRow($sql);
        return $row === null ? '' : (string) reset($row);
    }

    public function insert($table, array $row)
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

        if (!$this->db->insert($table, $escaped, false, false, \Db::INSERT, false)) {
            throw new \RuntimeException('refund_database_insert_failed');
        }
        return true;
    }

    public function escape($value)
    {
        return (string) $this->db->escape((string) $value, true);
    }
}
