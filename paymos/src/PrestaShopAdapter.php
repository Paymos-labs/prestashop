<?php
/**
 * PrestaShop runtime adapter for Paymos order mutations, locking, and logging.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

declare(strict_types=1);

namespace PaymosPrestaShop;

use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\InvoicePresentation;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * PrestaShopAdapterInterface implementation over real PrestaShop objects
 * (\Order, \OrderHistory, \Configuration, \PrestaShopLogger). Runtime-only — the
 * unit tests inject a fake adapter instead.
 *
 * Order-state ids for the Paymos-specific states (pending / confirming /
 * manual_review) are persisted globally in PrestaShop Configuration at module
 * install under PAYMOS_OS_* keys. paid/failed/cancelled map to PrestaShop core
 * states (PS_OS_PAYMENT / PS_OS_ERROR / PS_OS_CANCELED) so they stay consistent
 * with the rest of the shop.
 */
final class PrestaShopAdapter implements PrestaShopAdapterInterface
{
    /** @var string */
    private $orderLock = '';

    /** @var object|null */
    private $db;

    /** Logical action key → PrestaShop Configuration key holding the state id. */
    private const STATE_KEYS = array(
        'pending' => 'PAYMOS_OS_PENDING',
        'confirming' => 'PAYMOS_OS_CONFIRMING',
        'manual_review' => 'PAYMOS_OS_MANUAL_REVIEW',
        'paid' => 'PS_OS_PAYMENT',
        'failed' => 'PS_OS_ERROR',
        'cancelled' => 'PS_OS_CANCELED',
        'refunded' => 'PS_OS_REFUND',
    );

    /** Paymos-owned state keys stored globally across multi-shop installations. */
    private const GLOBAL_STATE_KEYS = array(
        'PAYMOS_OS_PENDING',
        'PAYMOS_OS_CONFIRMING',
        'PAYMOS_OS_MANUAL_REVIEW',
    );

    /**
     * @param object|null $db Optional \Db override for tests.
     */
    public function __construct($db = null)
    {
        $this->db = $db;
    }

    public function withOrderLock($orderId, callable $operation)
    {
        $db = $this->db();
        $prefix = defined('_DB_PREFIX_') ? (string) _DB_PREFIX_ : '';
        $name = 'paymos_ps_' . substr(hash('sha256', $prefix . ':' . (int) $orderId), 0, 48);
        if ($this->orderLock !== '') {
            throw new \RuntimeException('Nested Paymos order lock is not supported.');
        }
        $escapedName = $this->escapeLockName($db, $name);
        if ((string) $db->getValue("SELECT GET_LOCK('" . $escapedName . "', 0)", false) !== '1') {
            throw new \Paymos\Exception\EventInProgressException('Paymos PrestaShop order is busy.');
        }
        $this->orderLock = $name;
        try {
            return $operation();
        } finally {
            $this->orderLock = '';
            $db->getValue("SELECT RELEASE_LOCK('" . $escapedName . "')", false);
        }
    }

    /**
     * Acquire a per-cart advisory MySQL lock around orderExists() + validateOrder()
     * so concurrent checkout clicks cannot create duplicate orders for one cart.
     *
     * @param int      $cartId
     * @param callable $operation
     * @param int      $timeoutSeconds
     * @return mixed
     */
    public function withCartLock($cartId, callable $operation, $timeoutSeconds = 5)
    {
        $db = $this->db();
        $name = self::cartLockName((int) $cartId);
        $escapedName = $this->escapeLockName($db, $name);
        $timeout = max(0, (int) $timeoutSeconds);
        if ((string) $db->getValue("SELECT GET_LOCK('" . $escapedName . "', " . $timeout . ')', false) !== '1') {
            throw new \Paymos\Exception\EventInProgressException('Paymos PrestaShop cart is busy.');
        }
        try {
            return $operation();
        } finally {
            $db->getValue("SELECT RELEASE_LOCK('" . $escapedName . "')", false);
        }
    }

    /**
     * Deterministic MySQL GET_LOCK name (<= 64 chars) namespaced by DB prefix.
     *
     * @param int $cartId
     * @return string
     */
    public static function cartLockName($cartId)
    {
        $prefix = defined('_DB_PREFIX_') ? (string) _DB_PREFIX_ : '';

        return 'paymos_cart_' . substr(hash('sha256', $prefix . ':' . (int) $cartId), 0, 48);
    }

    public function assertOrderLockOwned()
    {
        if ($this->orderLock !== '') {
            $db = $this->db();
            $escapedName = $this->escapeLockName($db, $this->orderLock);
            if ((string) $db->getValue(
                "SELECT IS_USED_LOCK('" . $escapedName . "') = CONNECTION_ID()",
                false
            ) !== '1') {
                throw new \RuntimeException('Paymos PrestaShop order lock was lost.');
            }
        }
    }

    public function getOrder($orderId)
    {
        $order = new \Order((int) $orderId);
        if (!\Validate::isLoadedObject($order)) {
            return array();
        }

        $currency = class_exists('\\Currency') ? new \Currency((int) $order->id_currency) : null;
        $currencyIso = is_object($currency) && \Validate::isLoadedObject($currency) ? (string) $currency->iso_code : '';
        $precision = is_object($currency) && \Validate::isLoadedObject($currency) && isset($currency->precision)
            ? max(0, (int) $currency->precision)
            : 2;

        $rawTotal = isset($order->total_paid) ? $order->total_paid : '';
        $normalizedTotal = is_numeric($rawTotal)
            ? self::roundAmount($rawTotal, $precision)
            : trim((string) $rawTotal);

        $result = array(
            'id_order' => (int) $order->id,
            'id_cart' => isset($order->id_cart) ? (int) $order->id_cart : 0,
            'id_customer' => isset($order->id_customer) ? (int) $order->id_customer : 0,
            'id_shop' => isset($order->id_shop) ? (int) $order->id_shop : 0,
            'total' => $normalizedTotal,
            'currency' => $currencyIso,
            'currency_precision' => $precision,
            'current_state' => isset($order->current_state) ? (int) $order->current_state : 0,
            'reference' => isset($order->reference) ? (string) $order->reference : '',
        );

        if (method_exists($order, 'getProducts')) {
            $products = $this->extractOrderProducts($order, $precision);
            if (count($products) > 0) {
                $result['products'] = $products;
            }
        }

        return $result;
    }

    /**
     * Extract native OrderDetail rows in the order currency without breaking
     * minimal test stubs where Product classes are not loaded.
     *
     * @return array<int, mixed>
     */
    private function extractOrderProducts(\Order $order, int $precision): array
    {
        $rows = $order->getProducts();
        if (!is_array($rows) || count($rows) === 0) {
            return array();
        }

        if (count($rows) > InvoicePresentation::MAX_ITEMS) {
            return array_fill(0, count($rows), array(
                'title' => 'Item',
                'quantity' => 1,
                'unit_amount' => $precision > 0 ? ('1.' . str_repeat('0', $precision)) : '1',
            ));
        }

        $customerId = isset($order->id_customer) ? (int) $order->id_customer : 0;
        $taxIncluded = $this->usesTaxIncludedDisplay($customerId);
        $idLang = isset($order->id_lang) ? (int) $order->id_lang : 0;
        $idShop = isset($order->id_shop) ? (int) $order->id_shop : 0;
        $productCache = array();
        $products = array();

        foreach ($rows as $row) {
            if (!is_array($row)) {
                $products[] = $row;
                continue;
            }

            $productId = isset($row['product_id']) && is_numeric($row['product_id'])
                ? (int) $row['product_id']
                : (isset($row['id_product']) && is_numeric($row['id_product']) ? (int) $row['id_product'] : 0);
            $title = isset($row['product_name']) && is_string($row['product_name'])
                ? $row['product_name']
                : (isset($row['name']) && is_string($row['name']) ? $row['name'] : null);
            $quantity = array_key_exists('product_quantity', $row)
                ? $row['product_quantity']
                : (array_key_exists('quantity', $row) ? $row['quantity'] : null);

            $priceKey = $taxIncluded ? 'unit_price_tax_incl' : 'unit_price_tax_excl';
            if (array_key_exists($priceKey, $row)) {
                $rawUnit = $row[$priceKey];
                if (!$taxIncluded && is_numeric($rawUnit)) {
                    // order_detail keeps the tax-excluded unit price with six
                    // decimals; the shop shows it rounded to the currency.
                    $rawUnit = self::roundAmount($rawUnit, $precision);
                }
            } elseif (array_key_exists('unit_price_tax_incl', $row)) {
                $rawUnit = $row['unit_price_tax_incl'];
            } elseif (array_key_exists('product_price', $row)) {
                $rawUnit = $row['product_price'];
            } else {
                $rawUnit = null;
            }

            $productObj = $this->loadProduct($productId, $idLang, $idShop, $productCache);
            $description = $this->extractProductDescription($productObj, $idLang);

            $products[] = array(
                'title' => $title,
                'description' => $description,
                'quantity' => $quantity,
                'unit_amount' => self::formatUnitAmount($rawUnit, $precision),
            );
        }

        return $products;
    }

    /**
     * Round a numeric amount using PrestaShop's Tools::ps_round when available,
     * formatting with dot decimal separator to the currency precision.
     *
     * @param mixed $amount
     */
    public static function roundAmount($amount, int $precision): string
    {
        $precision = max(0, $precision);
        $floatVal = (float) $amount;
        if (class_exists('\\Tools') && method_exists('\\Tools', 'ps_round')) {
            $rounded = (float) \Tools::ps_round($floatVal, $precision);
        } else {
            $rounded = round($floatVal, $precision, PHP_ROUND_HALF_UP);
        }

        return number_format($rounded, $precision, '.', '');
    }

    private function usesTaxIncludedDisplay(int $customerId): bool
    {
        if ($customerId > 0 && class_exists('\\Customer') && class_exists('\\Group') && defined('PS_TAX_INC')) {
            try {
                $customer = new \Customer($customerId);
                if (isset($customer->id_default_group)) {
                    $method = \Group::getPriceDisplayMethod((int) $customer->id_default_group);
                    if (is_numeric($method)) {
                        return (int) $method === (int) PS_TAX_INC;
                    }
                }
            } catch (\Throwable $e) {
                return true;
            }
        }

        return true;
    }

    /**
     * @param array<int, object|null> $cache
     * @return object|null
     */
    private function loadProduct(int $productId, int $idLang, int $idShop, array &$cache)
    {
        if ($productId <= 0 || !class_exists('\\Product')) {
            return null;
        }
        if (array_key_exists($productId, $cache)) {
            return $cache[$productId];
        }

        try {
            $product = new \Product($productId, false, $idLang > 0 ? $idLang : null, $idShop > 0 ? $idShop : null);
            $cache[$productId] = \Validate::isLoadedObject($product) ? $product : null;
        } catch (\Throwable $e) {
            $cache[$productId] = null;
        }

        return $cache[$productId];
    }

    /**
     * @param object|null $productObj
     */
    private function extractProductDescription($productObj, int $idLang): ?string
    {
        if (!is_object($productObj)) {
            return null;
        }

        if (isset($productObj->description_short)) {
            $short = self::localizedString($productObj->description_short, $idLang);
            if ($short !== null && trim($short) !== '') {
                return $short;
            }
        }
        if (isset($productObj->description)) {
            $full = self::localizedString($productObj->description, $idLang);
            if ($full !== null && trim($full) !== '') {
                return $full;
            }
        }

        return null;
    }

    /**
     * @param mixed $value
     */
    private static function localizedString($value, int $idLang): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value)) {
            if ($idLang > 0 && isset($value[$idLang]) && is_string($value[$idLang])) {
                return $value[$idLang];
            }
            foreach ($value as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    return $entry;
                }
            }
        }

        return null;
    }

    /**
     * Format decimal string up to currency precision without rounding away
     * extra significant fractional digits.
     *
     * @param mixed $raw
     */
    public static function formatUnitAmount($raw, int $precision = 2): ?string
    {
        if (is_int($raw)) {
            return $precision > 0 ? ($raw . '.' . str_repeat('0', $precision)) : (string) $raw;
        }
        if (is_float($raw)) {
            if (!is_finite($raw)) {
                return null;
            }
            if ($raw < 0.0) {
                return '-1';
            }
            if ($raw == 0.0) {
                $str = '0';
            } else {
                $str = json_encode($raw);
                if (!is_string($str) || $str === '' || strpos($str, ',') !== false || stripos($str, 'e') !== false) {
                    $str = rtrim(rtrim(sprintf('%.18F', $raw), '0'), '.');
                }
                if ($str === '' || $str === '0') {
                    return null;
                }
            }
        } elseif (is_string($raw)) {
            $str = trim($raw);
        } else {
            return null;
        }

        if ($str === '') {
            return null;
        }
        if (preg_match('/\A(0|[1-9][0-9]*)(?:\.([0-9]+))?\z/', $str, $m) !== 1) {
            return $str;
        }

        $intPart = $m[1];
        $fracPart = isset($m[2]) ? rtrim($m[2], '0') : '';
        if ($precision > 0 && strlen($fracPart) < $precision) {
            $fracPart = str_pad($fracPart, $precision, '0');
        }

        return $fracPart === '' ? $intPart : ($intPart . '.' . $fracPart);
    }

    public function orderHasBeenPaid($orderId)
    {
        $order = new \Order((int) $orderId);
        if (!\Validate::isLoadedObject($order)) {
            return false;
        }

        return (bool) $order->hasBeenPaid();
    }

    /**
     * Resolve the owning PrestaShop shop id for an order.
     *
     * @param int $orderId
     */
    public function orderShopId($orderId): int
    {
        $order = new \Order((int) $orderId);
        if (!\Validate::isLoadedObject($order)) {
            return 0;
        }

        return isset($order->id_shop) ? (int) $order->id_shop : 0;
    }

    /**
     * Read the shop-scoped PAYMOS_MODE configuration value normalized to
     * 'sandbox', 'live', or '' (fail closed).
     *
     * @param int|null $idShop
     */
    public function shopMode($idShop = null): string
    {
        $shopId = ($idShop !== null && (int) $idShop > 0) ? (int) $idShop : null;
        if ($shopId !== null) {
            $shopGroupId = class_exists('\\Shop') && method_exists('\\Shop', 'getGroupFromShop')
                ? ((int) \Shop::getGroupFromShop($shopId) ?: null)
                : null;
            $raw = (string) \Configuration::get('PAYMOS_MODE', null, $shopGroupId, $shopId);
        } else {
            $raw = (string) \Configuration::get('PAYMOS_MODE');
        }

        return EnvironmentGuard::normalize($raw);
    }

    public function setOrderState($orderId, $orderStateId)
    {
        $this->assertOrderLockOwned();
        $orderId = (int) $orderId;
        $orderStateId = (int) $orderStateId;
        if ($orderStateId <= 0) {
            throw new \RuntimeException('Paymos target order state is not configured.');
        }
        if (!\Validate::isLoadedObject(new \OrderState($orderStateId))) {
            throw new \RuntimeException('Paymos target order state was not found.');
        }

        $order = new \Order($orderId);
        if (!\Validate::isLoadedObject($order)) {
            throw new \RuntimeException('PrestaShop order was not found.');
        }

        // No-op if the order is already in the target state (avoids duplicate
        // history rows when the server re-delivers the same terminal event).
        $alreadyInState = (int) $order->getCurrentState() === $orderStateId;
        $prefix = defined('_DB_PREFIX_') ? (string) _DB_PREFIX_ : '';
        $lastHistoryState = (int) $this->db()->getValue('SELECT id_order_state FROM `' . $prefix
            . 'order_history` WHERE id_order = ' . $orderId . ' ORDER BY id_order_history DESC', false);
        if ($alreadyInState && $lastHistoryState === $orderStateId) {
            return;
        }

        $history = new \OrderHistory();
        $history->id_order = $orderId;
        $history->id_order_state = $orderStateId;
        if (!$alreadyInState) {
            $history->changeIdOrderState($orderStateId, $order);
        }

        $addedWithEmail = $history->addWithemail(true);
        $savedOrder = new \Order($orderId);
        $statePersisted = \Validate::isLoadedObject($savedOrder)
            && (int) $savedOrder->getCurrentState() === $orderStateId;

        if (!$addedWithEmail) {
            // OrderHistory::addWithemail() persists the order_history row and
            // updates orders.current_state BEFORE sending SMTP mail. If mail
            // fails after the DB write succeeded, do not roll back or fail the
            // webhook — log the mail warning and let tx_hash note, snapshot
            // finalization, and dedup commit proceed cleanly.
            if ((int) $history->id > 0 && $statePersisted) {
                $this->log('PrestaShop order state persisted, but notification email failed.', array(
                    'id_order' => $orderId,
                    'id_order_state' => $orderStateId,
                    'id_order_history' => (int) $history->id,
                ));

                return;
            }

            throw new \RuntimeException('PrestaShop order history could not be saved.');
        }

        if (!$statePersisted) {
            throw new \RuntimeException('PrestaShop order state was not persisted.');
        }
    }

    public function orderStateId($actionKey)
    {
        $key = isset(self::STATE_KEYS[$actionKey]) ? self::STATE_KEYS[$actionKey] : 'PAYMOS_OS_PENDING';
        $stateId = $this->readStateConfig($key);
        if ($stateId > 0) {
            return $stateId;
        }

        // Manual-review has no core fallback; default it to the awaiting state so
        // a held order never silently lands in an unknown state.
        if ($actionKey === 'manual_review') {
            return $this->readStateConfig('PAYMOS_OS_PENDING');
        }

        return 0;
    }

    public function addOrderNote($orderId, $note)
    {
        $this->assertOrderLockOwned();
        $order = new \Order((int) $orderId);
        if (!\Validate::isLoadedObject($order)) {
            throw new \RuntimeException('PrestaShop order for note was not found.');
        }

        $text = (string) $note;
        $message = new \Message();
        $message->message = function_exists('mb_substr')
            ? mb_substr($text, 0, 1600, 'UTF-8')
            : substr($text, 0, 1600);
        $message->id_order = (int) $order->id;
        $message->id_cart = (int) $order->id_cart;
        $message->id_customer = (int) $order->id_customer;
        $message->private = 1;
        if (!$message->add()) {
            throw new \RuntimeException('PrestaShop order note could not be saved.');
        }
    }

    public function hasOrderNote($orderId, $needle)
    {
        $orderId = (int) $orderId;
        $needle = (string) $needle;
        if ($orderId <= 0 || $needle === '') {
            return false;
        }

        $db = $this->db();
        if (!is_object($db)) {
            return false;
        }

        $prefix = defined('_DB_PREFIX_') ? (string) _DB_PREFIX_ : '';
        if (method_exists($db, 'executeS')) {
            $rows = $db->executeS(
                'SELECT `message` FROM `' . $prefix . 'message` WHERE `id_order` = ' . $orderId . ' AND `private` = 1',
                true,
                false
            );
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (is_array($row) && isset($row['message']) && strpos((string) $row['message'], $needle) !== false) {
                        return true;
                    }
                }

                return false;
            }
        }

        if (method_exists($db, 'getValue')) {
            $escaped = $this->escapeLockName($db, $needle);
            $found = $db->getValue(
                'SELECT 1 FROM `' . $prefix . 'message` WHERE `id_order` = ' . $orderId
                . " AND `private` = 1 AND INSTR(`message`, '" . $escaped . "') > 0 LIMIT 1",
                false
            );

            return (string) $found === '1';
        }

        return false;
    }

    public function log($message, array $context = array())
    {
        $line = '[Paymos] ' . (string) $message;
        if (count($context) > 0) {
            $line .= ' ' . json_encode($context);
        }

        // Severity 3 = error in PrestaShop's log levels.
        \PrestaShopLogger::addLog($line, 3, null, 'PaymosPrestaShop');
    }

    private function readStateConfig(string $key): int
    {
        if (in_array($key, self::GLOBAL_STATE_KEYS, true) && method_exists('\\Configuration', 'getGlobalValue')) {
            $global = (int) \Configuration::getGlobalValue($key);
            if ($global > 0) {
                return $global;
            }
        }

        return (int) \Configuration::get($key);
    }

    /**
     * @return object
     */
    private function db()
    {
        return $this->db !== null ? $this->db : \Db::getInstance();
    }

    /**
     * @param object $db
     */
    private function escapeLockName($db, string $name): string
    {
        if (is_object($db) && method_exists($db, 'escape')) {
            return (string) $db->escape($name, true);
        }

        return addslashes($name);
    }
}
