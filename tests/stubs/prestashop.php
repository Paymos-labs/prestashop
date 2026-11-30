<?php

declare(strict_types=1);

namespace {
// PrestaShop front-controller base: the module's callback controller extends
// it; inside a running shop it always exists.
if (!class_exists('ModuleFrontController')) {
    class ModuleFrontController
    {
        public $module;
        public $context;

        public function initContent()
        {
        }

        public function setTemplate($template)
        {
        }
    }
}

if (!class_exists('ModuleAdminController')) {
    class ModuleAdminController
    {
        public $module;
        public $context;
        public $tabAccess = array();
        public $errors = array();
        public $confirmations = array();

        public function init()
        {
        }

        public function viewAccess($disable = false)
        {
            return true;
        }

        public function postProcess()
        {
        }
    }
}

if (!class_exists('Module')) {
    class Module
    {
        public $id = 1;
        public $name = 'paymos';
        public $active = true;
        /** @var array<string, object|false> */
        public static $instances = array();
        /** @var bool|null */
        public static $permissionConfigure = null;

        public static function getInstanceByName($name)
        {
            return self::$instances[$name] ?? false;
        }

        public static function getPermissionStatic($idModule, $variable, $employee = null)
        {
            if (self::$permissionConfigure !== null && $variable === 'configure') {
                return self::$permissionConfigure;
            }

            return true;
        }
    }
}

if (!class_exists('PaymentModule')) {
    class PaymentModule extends Module
    {
        public $currentOrder = 0;
        public $displayName = 'Paymos';
        public $context;

        public function l($string, $specific = false, $locale = null)
        {
            return (string) $string;
        }

        public function displayConfirmation($string)
        {
            return '<div class="conf">' . $string . '</div>';
        }

        public function displayError($error)
        {
            return '<div class="error">' . $error . '</div>';
        }

        public function fetch($templatePath, $cacheId = null, $compileId = null)
        {
            return (string) $templatePath;
        }

        public function isRegisteredInHook($hook)
        {
            return true;
        }

        public function registerHook($hook)
        {
            return true;
        }

        public function getCurrency($currentIdCurrency = null)
        {
            return array(array('id_currency' => (int) ($currentIdCurrency ?: 1)));
        }
    }
}

if (!class_exists('PrestaShopLogger')) {
    class PrestaShopLogger
    {
        /** @var array<int, array<string, mixed>> */
        public static $logs = array();

        public static function addLog($message, $severity = 1, $errorCode = null, $objectType = null, $objectId = null, $allowDuplicate = false, $idEmployee = null)
        {
            self::$logs[] = array('message' => (string) $message, 'severity' => (int) $severity, 'objectType' => $objectType);
            return true;
        }
    }
}

if (!class_exists('Cart')) {
    class Cart
    {
        const BOTH = 3;
    }
}

if (!class_exists('Currency')) {
    class Currency
    {
        public $id;
        public $iso_code = 'USD';
        public $precision = 2;
        /** @var array<int, array{iso_code: string, precision: int}> */
        public static $map = array();

        public function __construct($id = null)
        {
            $this->id = (int) $id;
            if (isset(self::$map[$this->id])) {
                $this->iso_code = self::$map[$this->id]['iso_code'];
                $this->precision = self::$map[$this->id]['precision'];
            }
        }
    }
}

if (!class_exists('OrderState')) {
    class OrderState
    {
        public $id;
        public $name = array();
        public $send_email = false;
        public $color = '';
        public $hidden = false;
        public $delivery = false;
        public $shipped = false;
        public $paid = false;
        public $logable = false;
        public $invoice = false;
        public $module_name = '';
        /** @var array<int, bool> */
        public static $validIds = array();

        public function __construct($id = null)
        {
            $idInt = (int) $id;
            if ($idInt > 0 && (count(self::$validIds) === 0 || !empty(self::$validIds[$idInt]))) {
                $this->id = $idInt;
            } else {
                $this->id = 0;
            }
        }

        public function add()
        {
            if (!$this->id) {
                $this->id = 99;
            }
            return true;
        }
    }
}

if (!class_exists('OrderHistory')) {
    class OrderHistory
    {
        public $id = 0;
        public $id_order = 0;
        public $id_order_state = 0;
        /** @var bool */
        public static $nextAddResult = true;
        /** @var int */
        public static $nextHistoryId = 101;
        /** @var bool */
        public static $persistStateOnAdd = true;

        public function changeIdOrderState($newOrderState, $idOrder, $useExistingPayment = false)
        {
            $this->id_order_state = (int) $newOrderState;
        }

        public function addWithemail($autodate = true, $templateVars = false, $context = null)
        {
            if (self::$persistStateOnAdd) {
                $this->id = self::$nextHistoryId;
                \Order::$states[(int) $this->id_order] = (int) $this->id_order_state;
            } else {
                $this->id = 0;
            }
            return self::$nextAddResult;
        }
    }
}

if (!class_exists('Message')) {
    class Message
    {
        public $id = 0;
        public $message = '';
        public $id_order = 0;
        public $id_cart = 0;
        public $id_customer = 0;
        public $private = 1;
        /** @var array<int, Message> */
        public static $saved = array();

        public function add()
        {
            $this->id = count(self::$saved) + 1;
            self::$saved[] = $this;
            return true;
        }
    }
}

if (!class_exists('OrderSlip')) {
    class OrderSlip
    {
        public $id = 0;
    }
}

if (!class_exists('HelperForm')) {
    class HelperForm
    {
        public $module;
        public $name_controller = '';
        public $token = '';
        public $currentIndex = '';
        public $submit_action = '';
        public $default_form_language = 1;
        public $fields_value = array();
        /** @var array<int, array<string, mixed>> */
        public static $lastForms = array();
        /** @var HelperForm|null */
        public static $lastInstance = null;

        public function generateForm($fieldsForm)
        {
            self::$lastForms = $fieldsForm;
            self::$lastInstance = $this;
            return '<form action="' . htmlspecialchars((string) $this->currentIndex, ENT_QUOTES, 'UTF-8') . '"></form>';
        }
    }
}

if (!class_exists('Media')) {
    class Media
    {
        public static function getMediaPath($path)
        {
            return (string) $path;
        }
    }
}

}

namespace PrestaShop\PrestaShop\Core\Payment {
    if (!class_exists(PaymentOption::class)) {
        class PaymentOption
        {
            public $moduleName = '';
            public $callToActionText = '';
            public $action = '';
            public $additionalInformation = '';
            public $logo = '';

            public function setModuleName($v) { $this->moduleName = $v; return $this; }
            public function setCallToActionText($v) { $this->callToActionText = $v; return $this; }
            public function setAction($v) { $this->action = $v; return $this; }
            public function setAdditionalInformation($v) { $this->additionalInformation = $v; return $this; }
            public function setLogo($v) { $this->logo = $v; return $this; }
        }
    }
}
