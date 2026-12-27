<?php

declare(strict_types=1);

namespace PrestaShop\PrestaShop\Core\CommandBus {
    if (!interface_exists(CommandBusInterface::class)) {
        interface CommandBusInterface
        {
            public function handle($command);
        }
    }
}

namespace PrestaShop\PrestaShop\Core\Module\Exception {
    if (!interface_exists(ModuleErrorInterface::class)) {
        interface ModuleErrorInterface
        {
        }
    }
}

namespace PrestaShop\PrestaShop\Core\Domain\Order\Exception {
    if (!class_exists(OrderException::class)) {
        class OrderException extends \RuntimeException
        {
        }
    }
}

namespace PrestaShop\PrestaShop\Core\Domain\Order {
    if (!class_exists(VoucherRefundType::class)) {
        class VoucherRefundType
        {
            const PRODUCT_PRICES_REFUND = 0;
        }
    }
}

namespace PrestaShop\PrestaShop\Core\Domain\Order\Command {
    if (!class_exists(IssueStandardRefundCommand::class)) {
        class IssueStandardRefundCommand
        {
            private $orderId;
            private $details;
            private $shipping;
            private $creditSlip;
            private $voucher;
            private $voucherType;

            public function __construct($orderId, $details = array(), $shipping = true, $creditSlip = true, $voucher = false, $voucherType = 0)
            {
                $this->orderId = $orderId;
                $this->details = $details;
                $this->shipping = $shipping;
                $this->creditSlip = $creditSlip;
                $this->voucher = $voucher;
                $this->voucherType = $voucherType;
            }

            public function getOrderId()
            {
                $id = (int) $this->orderId;
                return new class($id) {
                    private $v;
                    public function __construct($v) { $this->v = $v; }
                    public function getValue() { return $this->v; }
                };
            }
        }
    }

    if (!class_exists(IssuePartialRefundCommand::class)) {
        class IssuePartialRefundCommand
        {
            private $orderId;
            private $details;
            private $shipping;
            private $restock;
            private $creditSlip;
            private $voucher;
            private $voucherType;

            public function __construct($orderId, $details = array(), $shipping = '0', $restock = false, $creditSlip = true, $voucher = false, $voucherType = 0)
            {
                $this->orderId = $orderId;
                $this->details = $details;
                $this->shipping = $shipping;
                $this->restock = $restock;
                $this->creditSlip = $creditSlip;
                $this->voucher = $voucher;
                $this->voucherType = $voucherType;
            }

            public function getOrderId()
            {
                $id = (int) $this->orderId;
                return new class($id) {
                    private $v;
                    public function __construct($v) { $this->v = $v; }
                    public function getValue() { return $this->v; }
                };
            }
        }
    }

    if (!class_exists(IssueReturnProductCommand::class)) {
        class IssueReturnProductCommand
        {
            private $orderId;

            public function __construct($orderId)
            {
                $this->orderId = $orderId;
            }

            public function getOrderId()
            {
                $id = (int) $this->orderId;
                return new class($id) {
                    private $v;
                    public function __construct($v) { $this->v = $v; }
                    public function getValue() { return $this->v; }
                };
            }
        }
    }
}

namespace PrestaShop\PrestaShop\Adapter {
    if (!class_exists(SymfonyContainer::class)) {
        class SymfonyContainer
        {
            public static $instance = null;

            public static function getInstance()
            {
                return self::$instance;
            }
        }
    }
}

namespace {
    class Configuration
    {
        /** @var array<string, mixed> */
        public static $values = array();
        /** @var array<string, mixed> */
        public static $globalValues = array();
        /** @var array<int, array<string, mixed>> */
        public static $shopValues = array();

        public static function get($key, $idLang = null, $idShopGroup = null, $idShop = null)
        {
            if ($idShop !== null && isset(self::$shopValues[(int) $idShop]) && array_key_exists($key, self::$shopValues[(int) $idShop])) {
                return self::$shopValues[(int) $idShop][$key];
            }

            return self::$values[$key] ?? false;
        }

        public static function updateValue($key, $value, $html = false, $idShopGroup = null, $idShop = null)
        {
            if ($idShop !== null) {
                self::$shopValues[(int) $idShop][$key] = $value;
                return true;
            }
            self::$values[$key] = $value;
            return true;
        }

        public static function getGlobalValue($key, $idLang = null)
        {
            if (array_key_exists($key, self::$globalValues)) {
                return self::$globalValues[$key];
            }

            return self::$values[$key] ?? false;
        }

        public static function updateGlobalValue($key, $value, $html = false)
        {
            self::$globalValues[$key] = $value;
            return true;
        }

        public static function deleteByName($key)
        {
            unset(self::$values[$key], self::$globalValues[$key]);
            foreach (self::$shopValues as $shopId => $entries) {
                unset(self::$shopValues[$shopId][$key]);
            }
            return true;
        }
    }

    class Tools
    {
        /** @var array<string, mixed> */
        public static $values = array();
        /** @var array<int, string> */
        public static $redirects = array();

        public static function getValue($key, $default = false)
        {
            return array_key_exists($key, self::$values) ? self::$values[$key] : $default;
        }

        public static function isSubmit($submit)
        {
            return array_key_exists($submit, self::$values);
        }

        public static function getAdminTokenLite($controller)
        {
            return 'admin-csrf-' . $controller;
        }

        public static function hash($passwd)
        {
            return md5((defined('_COOKIE_KEY_') ? _COOKIE_KEY_ : '') . (string) $passwd);
        }

        public static function getShopDomainSsl($http = false, $entities = false)
        {
            return ($http ? 'https://' : '') . 'fallback.example.test';
        }

        public static function redirect($url, $baseUri = null)
        {
            self::$redirects[] = (string) $url;
        }

        public static function redirectAdmin($url)
        {
            self::$redirects[] = (string) $url;
        }

        public static function ps_round($value, $precision = 0)
        {
            return round((float) $value, (int) $precision, PHP_ROUND_HALF_UP);
        }
    }

    class Profile
    {
        /** @var array<string, string> */
        public static $access = array('view' => '1', 'edit' => '1');
        /** @var array<int, array<string, string>> */
        public static $accessByTab = array();

        public static function getProfileAccess($profile, $tab)
        {
            if (isset(self::$accessByTab[(int) $tab])) {
                return self::$accessByTab[(int) $tab];
            }

            return self::$access;
        }
    }

    class Tab
    {
        public $id = 0;
        public $active = 1;
        public $class_name = '';
        public $name = array();
        public $id_parent = -1;
        public $module = '';
        /** @var array<string, int> */
        public static $idsByClass = array(
            'AdminOrders' => 1,
            'AdminModules' => 2,
        );

        public function __construct($id = null)
        {
            $this->id = (int) $id;
        }

        public static function getIdFromClassName($name)
        {
            return self::$idsByClass[(string) $name] ?? 0;
        }

        public function add()
        {
            $this->id = max(array_merge(array(10), array_values(self::$idsByClass))) + 1;
            self::$idsByClass[(string) $this->class_name] = $this->id;
            return true;
        }

        public function delete()
        {
            foreach (self::$idsByClass as $class => $id) {
                if ((int) $id === (int) $this->id) {
                    unset(self::$idsByClass[$class]);
                }
            }
            return true;
        }
    }

    class Shop
    {
        const CONTEXT_SHOP = 1;
        const CONTEXT_GROUP = 2;
        const CONTEXT_ALL = 4;
        public static $context = 1;
        /** @var array<int, int> */
        public static $groupsByShop = array();

        public static function getContext()
        {
            return self::$context;
        }

        public static function getGroupFromShop($idShop)
        {
            return self::$groupsByShop[(int) $idShop] ?? 1;
        }
    }

    class Order
    {
        public $id;
        public $id_shop = 1;
        public $id_cart = 24;
        public $id_customer = 77;
        public $id_currency = 1;
        public $id_lang = 1;
        public $module = 'paymos';
        public $total_paid = '100.00';
        public $current_state = 1;
        public $reference = 'ORDERREF';
        public $secure_key = 'order_secret_key';
        public static $shopId = 1;
        /** @var array<int, int> */
        public static $states = array();
        /** @var array<int, string> */
        public static $modulesById = array();
        /** @var array<string, array<int, object>> */
        public static $byReference = array();
        /** @var bool */
        public static $paid = true;

        public function __construct($id)
        {
            $this->id = (int) $id;
            $this->id_shop = self::$shopId;
            if (isset(self::$states[$this->id])) {
                $this->current_state = self::$states[$this->id];
            }
            if (isset(self::$modulesById[$this->id])) {
                $this->module = self::$modulesById[$this->id];
            }
        }

        public function getCurrentState()
        {
            return isset(self::$states[$this->id]) ? self::$states[$this->id] : $this->current_state;
        }

        public function hasBeenPaid()
        {
            return self::$paid;
        }

        public function hasBeenDelivered()
        {
            return false;
        }

        public static function getByReference($reference)
        {
            return self::$byReference[(string) $reference] ?? array();
        }
    }

    class Customer
    {
        public $id = 1;
        public $id_default_group = 1;
        public $email = 'buyer@example.test';
        public $secure_key = 'order_secret_key';
        /** @var array<int, string> */
        public static $emailsById = array();

        public function __construct($id)
        {
            $this->id = (int) $id;
            if (array_key_exists($this->id, self::$emailsById)) {
                $this->email = self::$emailsById[$this->id];
            }
        }
    }

    class Group
    {
        /** @var mixed */
        public static $priceDisplayMethod = 0;

        public static function getPriceDisplayMethod($id)
        {
            return self::$priceDisplayMethod;
        }
    }
    if (!defined('PS_TAX_INC')) { define('PS_TAX_INC', 0); }

    class Validate
    {
        public static function isLoadedObject($object)
        {
            return is_object($object) && isset($object->id) && (int) $object->id > 0;
        }
    }
}
