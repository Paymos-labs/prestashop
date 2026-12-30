<?php
/**
 * Paymos — accept stablecoin payments (USDT / USDC) on PrestaShop.
 *
 * Hosted-checkout payment module. The customer is redirected to the Paymos
 * hosted checkout; a signed webhook drives the order state. All crypto-critical
 * logic (request signing, webhook verification, status mapping, amount guarding,
 * reverse verification) lives in the vendored Paymos PHP SDK — this module is a
 * thin PrestaShop shell over it.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/src/Autoloader.php';
\PaymosPrestaShop\Autoloader::register();

use PaymosPrestaShop\Config;
use PaymosPrestaShop\Migrations;
use PaymosPrestaShop\PrestaShopDb;
use PaymosPrestaShop\Requirements;
use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

class Paymos extends PaymentModule
{
    /** @var array<int, string> */
    private $postErrors = array();

    /**
     * Custom order states created on install, keyed by the Configuration key that
     * stores the resulting state id. Each carries its presentation.
     *
     * @var array<string, array<string, mixed>>
     */
    private static $customStates = array(
        'PAYMOS_OS_PENDING' => array(
            'name' => 'Awaiting Paymos payment',
            'color' => '#5A6BFF',
            'paid' => false,
            'logable' => false,
        ),
        'PAYMOS_OS_CONFIRMING' => array(
            'name' => 'Paymos payment confirming',
            'color' => '#34C77B',
            'paid' => false,
            'logable' => false,
        ),
        'PAYMOS_OS_MANUAL_REVIEW' => array(
            'name' => 'Paymos payment — manual review',
            'color' => '#F0A33A',
            'paid' => false,
            'logable' => false,
        ),
    );

    public function __construct()
    {
        $this->name = 'paymos';
        $this->tab = 'payments_gateways';
        $this->version = '1.8.22';
        $this->author = 'Paymos';
        $this->need_instance = 0;
        // A fixed maximum: the Addons validator rejects 'compatible with whatever is
        // installed' (_PS_VERSION_), and every declared version is a promise to test it.
        // The minimum is 1.7.8.0, the first PrestaShop that runs on PHP 7.4, the
        // module's own floor (Requirements::PHP_MIN); 1.7.6 and 1.7.7 stop at 7.3.
        $this->ps_versions_compliancy = array('min' => '1.7.8.0', 'max' => '9.99.99');
        $this->controllers = array('validation', 'callback', 'pending', 'reconcile');
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Paymos');
        $this->description = $this->l('Add Paymos at checkout, track payment states in your back office, and accept orders after payment verification.');
        $this->confirmUninstall = $this->l('Are you sure you want to uninstall Paymos? Your existing orders keep their history.');
    }

    public function install()
    {
        // PrestaShop core enforces ps_versions_compliancy, not the PHP version,
        // and 1.7.8 still runs on PHP 7.1-7.3. Refuse before anything is written.
        if (!Requirements::phpSupported(PHP_VERSION)) {
            $this->_errors[] = $this->l('Paymos requires PHP 7.4 or later.');

            return false;
        }

        if (!parent::install()) {
            return false;
        }

        if (!$this->registerHook('paymentOptions') || !$this->registerHook('paymentReturn')) {
            return false;
        }

        if (!$this->ensureRefundHooks()) {
            return false;
        }

        if (!$this->installOrderStates()) {
            return false;
        }

        list($idShopGroup, $idShop) = $this->currentShopIds();
        Configuration::updateValue('PAYMOS_MODE', 'sandbox', false, $idShopGroup, $idShop);

        return Migrations::install(new PrestaShopDb());
    }

    public function uninstall()
    {
        // Order states are intentionally left in place: PrestaShop forbids
        // deleting a state that historical orders reference, and silently
        // orphaning past orders is worse than a leftover state. Only the module
        // tables (when no refund history exists), hidden refund tab, and
        // config keys are removed.
        Migrations::uninstall(new PrestaShopDb());
        $this->uninstallRefundTab();

        Configuration::deleteByName('PAYMOS_MODE');
        Configuration::deleteByName('PAYMOS_SANDBOX_API_KEY');
        Configuration::deleteByName('PAYMOS_SANDBOX_API_SECRET');
        Configuration::deleteByName('PAYMOS_SANDBOX_PROJECT_ID');
        Configuration::deleteByName('PAYMOS_SANDBOX_WEBHOOK_SECRET');
        Configuration::deleteByName('PAYMOS_LIVE_API_KEY');
        Configuration::deleteByName('PAYMOS_LIVE_API_SECRET');
        Configuration::deleteByName('PAYMOS_LIVE_PROJECT_ID');
        Configuration::deleteByName('PAYMOS_LIVE_WEBHOOK_SECRET');
        Configuration::deleteByName('PAYMOS_CREDENTIALS_V1');
        Configuration::deleteByName('PAYMOS_CONNECT_STATE_V1');

        return parent::uninstall();
    }

    public function hookPaymentOptions($params)
    {
        if (!$this->active || !isset($params['cart']) || !is_object($params['cart'])) {
            return array();
        }

        $cart = $params['cart'];

        if (!$this->checkCurrency($cart)) {
            return array();
        }

        if ($this->isSplitCart($cart)) {
            return array();
        }

        if ($this->pendingOrderStateId() <= 0) {
            return array();
        }

        if (method_exists($cart, 'getOrderTotal') && (float) $cart->getOrderTotal(true, Cart::BOTH) <= 0.0) {
            return array();
        }

        if (!$this->hasValidActiveCredentials()) {
            return array();
        }

        $option = new PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText($this->l('Pay with stablecoins (USDT / USDC)'))
            ->setAction($this->context->link->getModuleLink($this->name, 'validation', array(), true))
            ->setAdditionalInformation($this->fetch('module:paymos/views/templates/hook/payment_options.tpl'));

        // Only attach a logo when the brand asset is actually present, so the
        // option never renders a broken image.
        $logoFile = _PS_MODULE_DIR_ . $this->name . '/logo.png';
        if (is_file($logoFile)) {
            $option->setLogo(Media::getMediaPath($logoFile));
        }

        return array($option);
    }

    public function hookPaymentReturn($params)
    {
        if (!$this->active || !isset($params['order'])) {
            return '';
        }

        $order = $params['order'];
        if ($order->module !== $this->name) {
            return '';
        }

        $this->context->smarty->assign(array(
            'paymos_status_message' => $this->l('Your Paymos payment is being verified. This order will update automatically once the payment is confirmed on-chain.'),
        ));

        return $this->fetch('module:paymos/views/templates/hook/payment_return.tpl');
    }

    public function getContent()
    {
        $this->ensureRefundHooks();
        $refundOutput = '';
        if (Tools::isSubmit('paymosRefund')) {
            try {
                $orderId = (int) Tools::getValue('paymos_order_id');
                $this->assertRefundPermission($orderId, 'AdminModules');
                foreach (array('amount', 'currency', 'network', 'address', 'destination_address', 'parts') as $field) {
                    if (Tools::getValue($field) !== false) {
                        throw new \RuntimeException('refund_mode_only');
                    }
                }
                $intent = \PaymosPrestaShop\RefundAdapter::forModule($this)->request(
                    $orderId,
                    (string) Tools::getValue('paymos_refund_mode'),
                    (string) Tools::getValue('paymos_refund_token')
                );
                $refundOutput = $this->displayConfirmation(
                    $this->l('Refund requested through Paymos. Status:') . ' ' . $intent->cashState()
                );
            } catch (\Throwable $exception) {
                if (class_exists('PrestaShopLogger')) {
                    PrestaShopLogger::addLog('[Paymos] Refund request failed: ' . $exception->getMessage(), 3, null, 'PaymosPrestaShop');
                }
                $refundOutput = $this->displayError($this->l('The refund request did not complete. Check the refunds listed below before you try again.'));
            }
        }

        if (Tools::isSubmit('paymosConnectStart')) {
            $this->handleConnectAction('start');
        }
        if (Tools::isSubmit('paymosConnectPoll')) {
            $this->handleConnectAction('poll');
        }

        $output = '';

        if (Tools::isSubmit('paymosDisconnect')) {
            try {
                $this->assertConfigurePermission();
                $this->assertSingleShopContext();
                $this->disconnectShop();
                $output .= $this->displayConfirmation($this->l('Paymos disconnected for this shop.'));
            } catch (\Throwable $exception) {
                if (class_exists('PrestaShopLogger')) {
                    PrestaShopLogger::addLog('[Paymos] Disconnect failed: ' . $exception->getMessage(), 3, null, 'PaymosPrestaShop');
                }
                $output .= $this->displayError($this->humanizeAdminError($exception->getMessage()));
            }
        }

        if (Tools::isSubmit('submitPaymos')) {
            try {
                $this->assertConfigurePermission();
                $this->assertSingleShopContext();
                $this->postValidation();
                if (count($this->postErrors) === 0) {
                    $this->postProcess();
                    $output .= $this->displayConfirmation($this->l('Settings updated.'));
                } else {
                    foreach ($this->postErrors as $error) {
                        $output .= $this->displayError($error);
                    }
                }
            } catch (\Throwable $exception) {
                if (class_exists('PrestaShopLogger')) {
                    PrestaShopLogger::addLog('[Paymos] Settings update denied: ' . $exception->getMessage(), 3, null, 'PaymosPrestaShop');
                }
                $output .= $this->displayError($this->humanizeAdminError($exception->getMessage()));
            }
        }

        return $refundOutput . $output . $this->renderConnect() . $this->renderConfigStatus() . $this->renderForm()
            . $this->refundPanel((int) Tools::getValue('paymos_order_id'), 'module');
    }

    /**
     * Detect carts that PrestaShop's validateOrder() will split across multiple
     * orders (multiple delivery addresses or multiple carrier packages).
     *
     * @param object $cart
     * @return bool
     */
    public function isSplitCart($cart)
    {
        if (!is_object($cart)) {
            return false;
        }

        if (method_exists($cart, 'getDeliveryOptionList')) {
            $deliveryOptionList = $cart->getDeliveryOptionList();
            if (is_array($deliveryOptionList) && count($deliveryOptionList) > 1) {
                return true;
            }
        }

        if (method_exists($cart, 'getPackageList')) {
            $packageList = $cart->getPackageList();
            if (is_array($packageList)) {
                $packageCount = 0;
                foreach ($packageList as $addressPackages) {
                    if (is_array($addressPackages)) {
                        $packageCount += count($addressPackages);
                    }
                }
                if ($packageCount > 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Check whether the currently active mode has valid, decryptable credentials.
     *
     * @param int|null $idShop
     * @return bool
     */
    public function hasValidActiveCredentials($idShop = null)
    {
        try {
            Config::fromSettings($this->currentSettings($idShop));
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Read the global PAYMOS_OS_PENDING order state id (falling back to shop scope
     * for legacy installations created prior to global state storage).
     *
     * @return int
     */
    public function pendingOrderStateId()
    {
        if (method_exists('Configuration', 'getGlobalValue')) {
            $global = (int) Configuration::getGlobalValue('PAYMOS_OS_PENDING');
            if ($global > 0) {
                return $global;
            }
        }

        return (int) Configuration::get('PAYMOS_OS_PENDING');
    }

    /**
     * Whether the current Back Office employee may configure Paymos settings or
     * run Connect / Disconnect actions.
     *
     * @return bool
     */
    public function canConfigure()
    {
        $employee = isset($this->context->employee) ? $this->context->employee : null;
        if (!$employee || !method_exists($employee, 'isLoggedBack') || !$employee->isLoggedBack()) {
            return false;
        }

        if (method_exists('Module', 'getPermissionStatic') && isset($this->id) && (int) $this->id > 0) {
            if (!Module::getPermissionStatic((int) $this->id, 'configure', $employee)) {
                return false;
            }
        }

        foreach (array('AdminModules', 'AdminModulesSf', 'AdminModulesManage') as $tabClass) {
            $tabId = (int) Tab::getIdFromClassName($tabClass);
            if ($tabId <= 0) {
                continue;
            }
            $access = Profile::getProfileAccess((int) $employee->id_profile, $tabId);
            if (!empty($access['edit']) || !empty($access['configure'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Enforce HTTP POST, authenticated Back Office configure permission, and
     * AdminModules CSRF token before any Connect, Disconnect, or Settings write.
     */
    public function assertConfigurePermission()
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            throw new \RuntimeException('paymos_admin_method_not_allowed');
        }
        if (!$this->canConfigure()) {
            throw new \RuntimeException('paymos_admin_forbidden');
        }
        $expected = (string) Tools::getAdminTokenLite('AdminModules');
        $provided = (string) Tools::getValue('paymos_csrf');
        if ($expected === '' || !hash_equals($expected, $provided)) {
            throw new \RuntimeException('paymos_admin_csrf_invalid');
        }
    }

    /**
     * Normalize scheme + host case-insensitively and drop default ports / trailing
     * slash while preserving path case sensitivity.
     *
     * @param string $url
     * @return string
     */
    public static function normalizeOriginUrl($url)
    {
        $raw = rtrim(trim((string) $url), '/');
        if ($raw === '') {
            return '';
        }
        $parts = parse_url($raw);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $raw;
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $defaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
        $portSuffix = ($port !== null && !$defaultPort) ? (':' . $port) : '';
        $path = isset($parts['path']) ? rtrim((string) $parts['path'], '/') : '';

        return $scheme . '://' . $host . $portSuffix . $path;
    }

    private function installOrderStates()
    {
        foreach (self::$customStates as $configKey => $definition) {
            $existing = method_exists('Configuration', 'getGlobalValue')
                ? (int) Configuration::getGlobalValue($configKey)
                : 0;
            if ($existing <= 0) {
                $existing = (int) Configuration::get($configKey);
            }
            if ($existing > 0) {
                if (method_exists('Configuration', 'updateGlobalValue')) {
                    Configuration::updateGlobalValue($configKey, $existing);
                }
                continue;
            }

            $state = new OrderState();
            $state->name = array();
            foreach (Language::getLanguages(false) as $language) {
                $state->name[$language['id_lang']] = $definition['name'];
            }
            $state->send_email = false;
            $state->color = $definition['color'];
            $state->hidden = false;
            $state->delivery = false;
            $state->shipped = false;
            $state->paid = (bool) $definition['paid'];
            $state->logable = (bool) $definition['logable'];
            $state->invoice = false;
            $state->module_name = $this->name;

            if (!$state->add()) {
                return false;
            }

            if (method_exists('Configuration', 'updateGlobalValue')) {
                Configuration::updateGlobalValue($configKey, (int) $state->id);
            } else {
                Configuration::updateValue($configKey, (int) $state->id);
            }
        }

        return true;
    }

    private function checkCurrency($cart)
    {
        $currencyOrder = new Currency((int) $cart->id_currency);
        $currenciesModule = $this->getCurrency((int) $cart->id_currency);

        if (!is_array($currenciesModule)) {
            return false;
        }

        foreach ($currenciesModule as $currencyModule) {
            if ($currencyOrder->id == $currencyModule['id_currency']) {
                return true;
            }
        }

        return false;
    }

    private function postValidation()
    {
        $mode = Tools::getValue('PAYMOS_MODE');
        if (!in_array($mode, array('sandbox', 'live'), true)) {
            $this->postErrors[] = $this->l('Select a valid mode (Sandbox or Live).');
        }
    }

    private function postProcess()
    {
        list($idShopGroup, $idShop) = $this->currentShopIds();
        Configuration::updateValue('PAYMOS_MODE', (string) Tools::getValue('PAYMOS_MODE'), false, $idShopGroup, $idShop);
    }

    private function disconnectShop()
    {
        list($idShopGroup, $idShop) = $this->currentShopIds();
        Configuration::updateValue('PAYMOS_CREDENTIALS_V1', '', false, $idShopGroup, $idShop);
        Configuration::updateValue('PAYMOS_CONNECT_STATE_V1', '', false, $idShopGroup, $idShop);
        Config::resetForTests();
    }

    private function renderConfigStatus()
    {
        $encoded = trim((string) $this->shopConfigGet('PAYMOS_CREDENTIALS_V1'));
        $hasStoredEnvelope = $encoded !== '';
        $mode = $this->shopConfigGet('PAYMOS_MODE') ?: 'sandbox';
        $isConnected = false;
        $connectionWarning = '';
        $masked = '';
        $projectId = '';

        if ($hasStoredEnvelope) {
            try {
                $settings = $this->currentSettings();
                try {
                    $config = Config::fromSettings($settings);
                    $isConnected = true;
                    $masked = $config->maskedApiKey();
                    $projectId = $config->projectId();
                } catch (\InvalidArgumentException $e) {
                    $connectionWarning = $this->l('Paymos is not configured for the selected mode. Switch modes or click Connect Paymos to reconnect.');
                }
            } catch (\Throwable $e) {
                if (class_exists('PrestaShopLogger')) {
                    PrestaShopLogger::addLog('[Paymos] Stored credentials could not be decrypted: ' . $e->getMessage(), 3, null, 'PaymosPrestaShop');
                }
                $connectionWarning = $this->l('Stored Paymos credentials could not be decrypted. Click Connect Paymos to reconnect this shop.');
            }
        }

        $this->context->smarty->assign(array(
            'paymos_is_connected' => $isConnected,
            'paymos_has_generated' => $isConnected,
            'paymos_has_stored_envelope' => $hasStoredEnvelope,
            'paymos_connection_warning' => $connectionWarning,
            'paymos_can_configure' => $this->canConfigure(),
            'paymos_disconnect_url' => $this->adminModuleUrl(array(), true),
            'paymos_csrf' => Tools::getAdminTokenLite('AdminModules'),
            'paymos_mode' => $mode,
            'paymos_masked_key' => $masked,
            'paymos_project_id' => $projectId,
            'paymos_callback_url' => $this->context->link->getModuleLink($this->name, 'callback', array(), true),
            'paymos_reconcile_url' => $this->reconcileUrl(),
        ));

        return $this->fetch('module:paymos/views/templates/admin/config_status.tpl');
    }

    /**
     * Public HTTP URL of the reconcile cron, including the secure token the cron
     * checks (Tools::hash('paymos/reconcile')). Shown in the admin panel so the
     * merchant can wire it into a scheduler.
     */
    private function reconcileUrl()
    {
        return $this->context->link->getModuleLink(
            $this->name,
            'reconcile',
            array('token' => Tools::hash('paymos/reconcile')),
            true
        );
    }

    private function renderForm()
    {
        if (!$this->canConfigure()) {
            return '';
        }

        $fieldsForm = array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Paymos settings'),
                    'icon' => 'icon-cogs',
                ),
                'description' => $this->l('Connect this shop to the project currently selected in Paymos. Official packages contain no merchant secrets.'),
                'input' => array(
                    array(
                        'type' => 'hidden',
                        'name' => 'paymos_csrf',
                    ),
                    array(
                        'type' => 'radio',
                        'label' => $this->l('Mode'),
                        'name' => 'PAYMOS_MODE',
                        'values' => array(
                            array('id' => 'mode_sandbox', 'value' => 'sandbox', 'label' => $this->l('Sandbox')),
                            array('id' => 'mode_live', 'value' => 'live', 'label' => $this->l('Live')),
                        ),
                    ),
                ),
                'submit' => array(
                    'title' => $this->l('Save'),
                ),
            ),
        );

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        // Never concatenate onto AdminController::$currentIndex (null on PrestaShop 9 Symfony ModuleController).
        $helper->currentIndex = $this->adminModuleUrl(array(), false);
        $helper->submit_action = 'submitPaymos';
        $helper->default_form_language = (int) $this->context->language->id;
        $helper->fields_value = array(
            'paymos_csrf' => Tools::getAdminTokenLite('AdminModules'),
            'PAYMOS_MODE' => $this->shopConfigGet('PAYMOS_MODE') ?: 'sandbox',
        );

        return $helper->generateForm(array($fieldsForm));
    }

    /**
     * Build an AdminModules URL safely across PrestaShop 1.7.8, 8.2, and 9.0.
     *
     * @param array<string, string> $params
     * @param bool                  $withToken
     * @return string
     */
    public function adminModuleUrl(array $params = array(), $withToken = true)
    {
        $query = array_merge(array('configure' => $this->name), $params);
        if (isset($this->context->link) && method_exists($this->context->link, 'getAdminLink')) {
            return (string) $this->context->link->getAdminLink('AdminModules', (bool) $withToken, array(), $query);
        }

        $base = 'index.php?controller=AdminModules';
        if ($withToken) {
            $query['token'] = Tools::getAdminTokenLite('AdminModules');
        }

        return $base . '&' . http_build_query($query);
    }

    /**
     * @param int|null $idShop
     * @return array<string, mixed>
     */
    private function currentSettings($idShop = null)
    {
        $settings = array(
            'PAYMOS_MODE' => $this->shopConfigGet('PAYMOS_MODE', $idShop),
        );

        $encoded = trim($this->shopConfigGet('PAYMOS_CREDENTIALS_V1', $idShop));
        if ($encoded !== '') {
            $payload = \Paymos\Plugin\AesGcmEnvelope::open($encoded, $this->keyMaterial(), 'paymos-prestashop-credentials-v1');
            if (!isset($payload['schema'], $payload['environments'])
                || (int) $payload['schema'] !== 1
                || !is_array($payload['environments'])) {
                throw new \RuntimeException('Stored Paymos credentials have an invalid schema.');
            }
            $environments = \Paymos\Plugin\CredentialSet::normalize($payload['environments']);
            foreach ($environments as $environment => $values) {
                foreach ($values as $field => $value) {
                    $settings['PAYMOS_' . strtoupper($environment) . '_' . strtoupper($field)] = $value;
                }
            }
        }

        return $settings;
    }

    private function renderConnect()
    {
        $canConfigure = $this->canConfigure();
        $multishopWarning = Shop::getContext() !== Shop::CONTEXT_SHOP
            ? $this->l('Select a specific shop in the Back Office shop selector before connecting or changing Paymos settings.')
            : '';

        $config = array(
            'start_url' => $this->adminModuleUrl(array('paymosConnectStart' => '1'), true),
            'poll_url' => $this->adminModuleUrl(array('paymosConnectPoll' => '1'), true),
            'csrf' => Tools::getAdminTokenLite('AdminModules'),
            'labels' => array(
                'connect_store' => $this->l('Connect this store to Paymos.'),
                'connect_starting' => $this->l('Starting secure connection…'),
                'connect_waiting' => $this->l('Waiting for approval. Code: '),
                'connect_open' => $this->l('Open the approval page'),
                'connect_blocked' => $this->l('Your browser blocked the approval tab. '),
                'connect_code' => $this->l(' Code: '),
                'connect_failed' => $this->l('Could not connect to Paymos. Please try again.'),
            ),
        );

        $this->context->smarty->assign(array(
            'paymos_can_configure' => $canConfigure,
            'paymos_multishop_warning' => $multishopWarning,
            'paymos_connect_json' => json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        ));

        return $this->fetch('module:paymos/views/templates/admin/connect.tpl');
    }

    /**
     * Execute a Connect AJAX action and return [status_code, payload] without
     * exiting, so HTTP wiring and unit tests share one code path.
     *
     * @param string $action 'start'|'poll'
     * @return array{status: int, payload: array<string, mixed>}
     */
    public function processConnectAction($action)
    {
        try {
            $this->assertConfigurePermission();
        } catch (\Throwable $e) {
            $status = $e->getMessage() === 'paymos_admin_method_not_allowed' ? 405 : 403;
            return array(
                'status' => $status,
                'payload' => array('error' => $this->humanizeAdminError($e->getMessage())),
            );
        }

        if ($action === 'start') {
            return array('status' => 200, 'payload' => $this->startConnection());
        }

        return array('status' => 200, 'payload' => $this->pollConnection());
    }

    private function handleConnectAction($action)
    {
        $response = $this->processConnectAction($action);
        $this->connectJson($response['payload'], $response['status']);
    }

    private function startConnection()
    {
        if (Shop::getContext() !== Shop::CONTEXT_SHOP) {
            return array('error' => $this->l('Select a specific shop in the Back Office shop selector before connecting or changing Paymos settings.'));
        }

        if (stripos($this->sourceUrl(), 'https://') !== 0) {
            return array('error' => $this->l('Paymos needs your shop URL to be HTTPS. PrestaShop is reporting an http:// address because SSL is disabled in Shop Parameters → General. Turn on both SSL settings there, then connect again.'));
        }

        try {
            $returnUrl = isset($_POST['paymos_return_url']) ? (string) $_POST['paymos_return_url'] : '';
            $state = (new \Paymos\Connect\DeviceConnectClient('https://app.paymos.io'))->start('prestashop', $this->sourceUrl(), $returnUrl);
            $this->saveProtected('PAYMOS_CONNECT_STATE_V1', array(
                'schema' => 1,
                'expires_at' => time() + (int) $state['expires_in'],
                'state' => $state,
            ), 'paymos-prestashop-connect-state-v1');
            return array('verification_url' => $state['verification_url'], 'user_code' => $state['user_code'], 'interval' => $state['interval']);
        } catch (\Throwable $exception) {
            if (class_exists('PrestaShopLogger')) {
                PrestaShopLogger::addLog('[Paymos] Connect start failed: ' . $exception->getMessage(), 3, null, 'PaymosPrestaShop');
            }
            return array('error' => $this->l('Could not start Paymos connection. Check PrestaShop logs and try again.'));
        }
    }

    private function pollConnection()
    {
        if (Shop::getContext() !== Shop::CONTEXT_SHOP) {
            return array('error' => $this->l('Select a specific shop in the Back Office shop selector before connecting or changing Paymos settings.'));
        }

        try {
            $payload = $this->loadProtected('PAYMOS_CONNECT_STATE_V1', 'paymos-prestashop-connect-state-v1');
            if (!isset($payload['state']['device_code']) || time() >= (int) ($payload['expires_at'] ?? 0)) {
                return array('error' => $this->l('No active Paymos connection request.'));
            }
            $result = (new \Paymos\Connect\DeviceConnectClient('https://app.paymos.io'))->poll((string) $payload['state']['device_code']);
            if ($result['status'] === 'connected') {
                if (($result['plugin'] ?? '') !== 'prestashop'
                    || self::normalizeOriginUrl((string) ($result['source_url'] ?? '')) !== self::normalizeOriginUrl($this->sourceUrl())) {
                    return array('error' => $this->l('Paymos connection response does not match this shop.'));
                }
                $this->saveProtected('PAYMOS_CREDENTIALS_V1', array(
                    'schema' => 1,
                    'environments' => \Paymos\Plugin\CredentialSet::normalize($result['credentials']),
                ), 'paymos-prestashop-credentials-v1');
                $this->clearConnectState();
                Config::resetForTests();
                return array('status' => 'connected');
            }
            if (in_array($result['status'], array('authorization_pending', 'slow_down'), true)) {
                return array('status' => $result['status']);
            }
            $this->clearConnectState();
            return array('error' => $this->l('Paymos connection was denied or expired.'));
        } catch (\Throwable $exception) {
            if (class_exists('PrestaShopLogger')) {
                PrestaShopLogger::addLog('[Paymos] Connect poll failed: ' . $exception->getMessage(), 3, null, 'PaymosPrestaShop');
            }
            return array('error' => $this->l('Could not complete Paymos connection. Check PrestaShop logs and try again.'));
        }
    }

    private function clearConnectState()
    {
        list($idShopGroup, $idShop) = $this->currentShopIds();
        Configuration::updateValue('PAYMOS_CONNECT_STATE_V1', '', false, $idShopGroup, $idShop);
    }

    private function connectJson(array $payload, $statusCode = 200)
    {
        http_response_code((int) $statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload);
        exit;
    }

    private function sourceUrl()
    {
        if (isset($this->context->shop) && is_object($this->context->shop) && method_exists($this->context->shop, 'getBaseURL')) {
            $url = trim((string) $this->context->shop->getBaseURL(true, true));
            if ($url !== '') {
                return rtrim($url, '/');
            }
        }

        $baseUri = defined('__PS_BASE_URI__') ? (string) __PS_BASE_URI__ : '/';
        return rtrim((string) Tools::getShopDomainSsl(true) . $baseUri, '/');
    }

    private function keyMaterial()
    {
        if (!defined('_COOKIE_KEY_') || trim((string) _COOKIE_KEY_) === '') {
            throw new \RuntimeException('PrestaShop installation key is not configured.');
        }
        return (string) _COOKIE_KEY_;
    }

    private function saveProtected($key, array $payload, $aad)
    {
        list($idShopGroup, $idShop) = $this->currentShopIds();
        if (!Configuration::updateValue($key, \Paymos\Plugin\AesGcmEnvelope::seal($payload, $this->keyMaterial(), $aad), false, $idShopGroup, $idShop)) {
            throw new \RuntimeException($this->l('PrestaShop could not save the Paymos connection. Click Connect Paymos to try again.'));
        }
    }

    private function loadProtected($key, $aad, $idShop = null)
    {
        $encoded = trim($this->shopConfigGet($key, $idShop));
        return $encoded === '' ? array() : \Paymos\Plugin\AesGcmEnvelope::open($encoded, $this->keyMaterial(), $aad);
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function currentShopIds()
    {
        $idShop = isset($this->context->shop->id) && (int) $this->context->shop->id > 0
            ? (int) $this->context->shop->id
            : null;
        $idShopGroup = isset($this->context->shop->id_shop_group) && (int) $this->context->shop->id_shop_group > 0
            ? (int) $this->context->shop->id_shop_group
            : null;
        if ($idShop !== null && $idShopGroup === null && class_exists('Shop') && method_exists('Shop', 'getGroupFromShop')) {
            $resolvedGroup = (int) Shop::getGroupFromShop($idShop);
            if ($resolvedGroup > 0) {
                $idShopGroup = $resolvedGroup;
            }
        }

        return array($idShopGroup, $idShop);
    }

    /**
     * Read a shop-scoped Configuration key explicitly for $idShop (or current context shop).
     *
     * @param string   $key
     * @param int|null $idShop
     * @return string
     */
    private function shopConfigGet($key, $idShop = null)
    {
        if ($idShop !== null && (int) $idShop > 0) {
            $shopId = (int) $idShop;
            $shopGroupId = class_exists('Shop') && method_exists('Shop', 'getGroupFromShop')
                ? ((int) Shop::getGroupFromShop($shopId) ?: null)
                : null;
            return (string) Configuration::get($key, null, $shopGroupId, $shopId);
        }

        list($idShopGroup, $contextShopId) = $this->currentShopIds();
        if ($contextShopId !== null) {
            return (string) Configuration::get($key, null, $idShopGroup, $contextShopId);
        }

        return (string) Configuration::get($key);
    }

    private function assertSingleShopContext()
    {
        if (Shop::getContext() !== Shop::CONTEXT_SHOP) {
            throw new \RuntimeException('paymos_multishop_context_required');
        }
    }

    private function humanizeAdminError($code)
    {
        switch ($code) {
            case 'paymos_admin_method_not_allowed':
                return $this->l('Invalid request method.');
            case 'paymos_admin_csrf_invalid':
                return $this->l('Invalid security token. Reload the page and try again.');
            case 'paymos_admin_forbidden':
                return $this->l('You do not have permission to configure Paymos.');
            case 'paymos_multishop_context_required':
                return $this->l('Select a specific shop in the Back Office shop selector before connecting or changing Paymos settings.');
            default:
                return $this->l('The Paymos action could not be completed. Reload the page and try again.');
        }
    }

    /**
     * Shared settings reader used by the front controllers, reconciler, and refund adapter.
     *
     * @param int|null $idShop
     * @return array<string, mixed>
     */
    public function paymosSettings($idShop = null)
    {
        return $this->currentSettings($idShop);
    }

    /**
     * @param string   $environment
     * @param int|null $idShop
     * @return array<string, mixed>
     */
    public function paymosRefundCredentials($environment, $idShop = null)
    {
        $payload = $this->loadProtected('PAYMOS_CREDENTIALS_V1', 'paymos-prestashop-credentials-v1', $idShop);
        $values = \Paymos\Plugin\CredentialSet::normalize($payload['environments'] ?? array());
        return $values[$environment] ?? array();
    }

    private function ensureRefundHooks()
    {
        foreach (array('displayAdminOrderMain', 'actionOrderSlipAdd', 'actionEmailSendBefore') as $hook) {
            if (!$this->isRegisteredInHook($hook) && !$this->registerHook($hook)) {
                return false;
            }
        }
        return $this->installRefundTab();
    }

    private function installRefundTab()
    {
        if (!class_exists('Tab')) {
            return true;
        }
        $existingId = (int) Tab::getIdFromClassName('AdminPaymosRefund');
        if ($existingId > 0) {
            return true;
        }
        $tab = new Tab();
        $tab->active = 1;
        $tab->class_name = 'AdminPaymosRefund';
        $tab->name = array();
        if (class_exists('Language') && method_exists('Language', 'getLanguages')) {
            foreach (Language::getLanguages(false) as $language) {
                $tab->name[(int) $language['id_lang']] = 'Paymos Refunds';
            }
        }
        $tab->id_parent = -1;
        $tab->module = $this->name;

        return (bool) $tab->add();
    }

    private function uninstallRefundTab()
    {
        if (!class_exists('Tab')) {
            return true;
        }
        $tabId = (int) Tab::getIdFromClassName('AdminPaymosRefund');
        if ($tabId <= 0) {
            return true;
        }
        $tab = new Tab($tabId);
        if (Validate::isLoadedObject($tab)) {
            return (bool) $tab->delete();
        }

        return true;
    }

    /**
     * Enforce RBAC, POST, CSRF, and shop isolation on refund actions.
     *
     * @param int    $orderId
     * @param string $tokenController Controller name whose admin token must match paymos_refund_csrf.
     */
    public function assertRefundPermission($orderId, $tokenController = 'AdminPaymosRefund')
    {
        $employee = isset($this->context->employee) ? $this->context->employee : null;
        $access = $employee && method_exists($employee, 'isLoggedBack') && $employee->isLoggedBack()
            ? Profile::getProfileAccess((int) $employee->id_profile, (int) Tab::getIdFromClassName('AdminOrders'))
            : array();
        $order = new Order((int) $orderId);
        $expectedToken = (string) Tools::getAdminTokenLite($tokenController);
        $providedToken = (string) Tools::getValue('paymos_refund_csrf');
        if (!$this->active
            || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST'
            || empty($access['edit'])
            || $expectedToken === ''
            || !hash_equals($expectedToken, $providedToken)
            || !Validate::isLoadedObject($order)
            || $order->module !== 'paymos'
            || Shop::getContext() !== Shop::CONTEXT_SHOP
            || (int) $order->id_shop !== (int) $this->context->shop->id) {
            throw new \RuntimeException('refund_admin_forbidden');
        }
    }

    public function paymosNativeRefund($orderId, $command)
    {
        $this->assertRefundPermission($orderId, 'AdminPaymosRefund');
        $db = new \PaymosPrestaShop\RefundDatabase();
        \PaymosPrestaShop\RefundIntentStore::install($db);
        $store = new \PaymosPrestaShop\RefundIntentStore($db);
        $native = new \PaymosPrestaShop\RefundNativePlatform($store);
        $draft = $native->commandDraft($command, $native->snapshot((int) $orderId));
        return \PaymosPrestaShop\RefundAdapter::forModule($this)->request(
            (int) $orderId,
            'full',
            (string) Tools::getValue('paymos_refund_token'),
            $draft
        );
    }

    public function hookDisplayAdminOrderMain($params)
    {
        return $this->refundPanel((int) ($params['id_order'] ?? 0), 'order');
    }

    public function hookActionOrderSlipAdd($params)
    {
        \PaymosPrestaShop\RefundNativePlatform::captureSlip($params);
    }

    public function hookActionEmailSendBefore($params)
    {
        return \PaymosPrestaShop\RefundNativePlatform::captureMail($params);
    }

    private function refundPanel($orderId, $returnTo = 'order')
    {
        if ($orderId <= 0) {
            $this->context->smarty->assign(array(
                'paymos_lookup_url' => $this->adminModuleUrl(array(), false),
                'paymos_modules_token' => Tools::getAdminTokenLite('AdminModules'),
            ));

            return $this->fetch('module:paymos/views/templates/admin/refund_lookup.tpl');
        }

        $order = new Order($orderId);
        $employee = isset($this->context->employee) ? $this->context->employee : null;
        $access = $employee && method_exists($employee, 'isLoggedBack') && $employee->isLoggedBack()
            ? Profile::getProfileAccess((int) $employee->id_profile, (int) Tab::getIdFromClassName('AdminOrders'))
            : array();
        if (!Validate::isLoadedObject($order) || $order->module !== 'paymos'
            || empty($access['view']) || Shop::getContext() !== Shop::CONTEXT_SHOP
            || (int) $order->id_shop !== (int) $this->context->shop->id) {
            return '';
        }

        try {
            $db = new \PaymosPrestaShop\RefundDatabase();
            \PaymosPrestaShop\RefundIntentStore::install($db);
            $store = new \PaymosPrestaShop\RefundIntentStore($db);
            $native = new \PaymosPrestaShop\RefundNativePlatform($store);
            $token = \PaymosPrestaShop\RefundIntentStore::uuid();
            $historyItems = array();
            $pendingMode = null;
            $blocked = false;
            foreach ($store->forPayment('prestashop:' . $orderId) as $intent) {
                $observationText = '';
                if ($intent->observation() !== null) {
                    $observationText = $intent->observation()->principalDecimal() . ' '
                        . $intent->observation()->currency() . '/' . $intent->observation()->network();
                }
                $intentData = $intent->toArray();
                $historyItems[] = array(
                    'summary' => $intent->operationId() . ' ' . $intent->mode() . ' ' . $intent->cashState() . ' ' . $intent->projectionState(),
                    'observation' => $observationText,
                    'meta' => trim(((string) ($intentData['review_reason'] ?? '')) . ' ' . json_encode($intentData['effects'])),
                );
                if (in_array($intent->cashState(), array('unknown', 'not_submitted', 'created', 'processing'), true)) {
                    $token = $intentData['request_token'];
                    $pendingMode = $intent->mode();
                }
                if ($intent->projectionState() === 'native_review' || ($intent->mode() === 'full' && $intent->cashState() === 'completed')) {
                    $blocked = true;
                }
            }
            foreach ($store->unboundForPayment('prestashop:' . $orderId) as $unbound) {
                $cash = $store->decode($unbound['payload']);
                $historyItems[] = array(
                    'summary' => $unbound['withdrawal_id'] . ' ' . $cash['mode'] . ' ' . $cash['status'] . ' ' . ((string) ($unbound['review_reason'] ?? '')),
                    'observation' => '',
                    'meta' => '',
                );
                if ($unbound['review_reason'] !== null) {
                    $blocked = true;
                }
            }

            $summary = array();
            $previewUnavailable = false;
            try {
                $summary = \PaymosPrestaShop\RefundAdapter::forModule($this)->preview($orderId);
            } catch (\Throwable $exception) {
                $previewUnavailable = true;
            }

            $fullEligibilityReason = $pendingMode === 'full' ? null : $native->fullEligibilityReason($orderId);
            $fullIneligibleMessage = $fullEligibilityReason !== null
                ? $this->fullIneligibilityMessage($fullEligibilityReason)
                : '';

            $fullAllowed = $pendingMode !== null
                ? $pendingMode === 'full'
                : (!empty($summary['can_refund_full']) && $fullEligibilityReason === null);
            $overAllowed = $pendingMode !== null
                ? $pendingMode === 'overpayment'
                : !empty($summary['can_refund_overpayment']);

            $disableFull = $blocked || !$fullAllowed || empty($access['edit']);
            $disableOverpayment = $blocked || !$overAllowed || empty($access['edit']);

            $csrf = Tools::getAdminTokenLite('AdminPaymosRefund');
            $refundActionUrl = $this->context->link->getAdminLink('AdminPaymosRefund', true);

            $flashStatus = (string) Tools::getValue('paymos_refund_status');
            $flashState = (string) Tools::getValue('paymos_refund_state');
            $allowedFlashStates = array('not_submitted', 'unknown', 'created', 'processing', 'completed', 'failed', 'cancelled', 'review');

            $this->context->smarty->assign(array(
                'paymos_order_id' => $orderId,
                'paymos_refund_action_url' => $refundActionUrl,
                'paymos_refund_token' => $token,
                'paymos_refund_csrf' => $csrf,
                'paymos_return_to' => $returnTo,
                'paymos_full_refund_amount' => $summary['full_refund_amount'] ?? $this->l('Calculated by Paymos before the refund is sent.'),
                'paymos_overpayment_refund_amount' => $summary['overpayment_refund_amount'] ?? $this->l('Calculated by Paymos before the refund is sent.'),
                'paymos_sender_address' => $summary['sender_address'] ?? '',
                'paymos_refund_history' => $historyItems,
                'paymos_preview_unavailable' => $previewUnavailable,
                'paymos_full_ineligible_message' => $fullIneligibleMessage,
                'paymos_disable_full' => $disableFull,
                'paymos_disable_overpayment' => $disableOverpayment,
                'paymos_refund_flash_ok' => $flashStatus === 'ok',
                'paymos_refund_flash_error' => $flashStatus === 'error',
                'paymos_refund_flash_state' => in_array($flashState, $allowedFlashStates, true) ? $flashState : '',
                'paymos_refund_js_json' => json_encode(
                    array('paymos_refund_token' => $token, 'paymos_refund_csrf' => $csrf),
                    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                ),
            ));

            return $this->fetch('module:paymos/views/templates/admin/refund_panel.tpl');
        } catch (\Throwable $exception) {
            if (class_exists('PrestaShopLogger')) {
                PrestaShopLogger::addLog('[Paymos] Failed loading refund panel: ' . $exception->getMessage(), 3, null, 'PaymosPrestaShop');
            }
            return '<div class="panel">' . htmlspecialchars($this->l('Paymos refunds could not be loaded. Reload the page to try again.'), ENT_QUOTES, 'UTF-8') . '</div>';
        }
    }

    private function fullIneligibilityMessage($reason)
    {
        switch ($reason) {
            case 'discounts':
                return $this->l('Full refund from PrestaShop is unavailable for orders with discounts. Issue this refund from the Paymos Dashboard.');
            case 'wrapping':
                return $this->l('Full refund from PrestaShop is unavailable for orders with gift wrapping. Issue this refund from the Paymos Dashboard.');
            case 'split_order':
                return $this->l('Full refund from PrestaShop is unavailable for split multi-order references. Issue this refund from the Paymos Dashboard.');
            case 'already_refunded':
                return $this->l('This order already has a native credit slip or refunded products in PrestaShop. Issue any remaining refund from the Paymos Dashboard.');
            case 'not_paid':
                return $this->l('Full refund from PrestaShop is available only for paid orders.');
            default:
                return $this->l('Full refund from PrestaShop is unavailable for this order. Issue this refund from the Paymos Dashboard.');
        }
    }
}
