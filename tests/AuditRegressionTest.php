<?php

declare(strict_types=1);

use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Exception\EventInProgressException;
use Paymos\Exception\RateLimitException;
use Paymos\Exception\ServerException;
use Paymos\Exception\UnavailableException;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Plugin\AesGcmEnvelope;
use Paymos\Plugin\CredentialSet;
use Paymos\Plugin\RefundIntent;
use Paymos\Webhook\WebhookEvent;
use PaymosPrestaShop\CallbackProcessor;
use PaymosPrestaShop\Config;
use PaymosPrestaShop\GatewayCheckout;
use PaymosPrestaShop\InMemoryEventStore;
use PaymosPrestaShop\InMemoryInvoiceStore;
use PaymosPrestaShop\Migrations;
use PaymosPrestaShop\OrderMapper;
use PaymosPrestaShop\PendingPage;
use PaymosPrestaShop\PrestaShopAdapter;
use PaymosPrestaShop\PrestaShopDb;
use PaymosPrestaShop\Reconciler;
use PaymosPrestaShop\RefundAdapter;
use PaymosPrestaShop\RefundBlockedException;
use PaymosPrestaShop\RefundCommandBus;
use PaymosPrestaShop\RefundDatabase;
use PaymosPrestaShop\RefundIntentStore;
use PaymosPrestaShop\RefundNativePlatform;

/**
 * Strict mock \Db mimicking real PrestaShop \Db::insert() behavior:
 *   - Interpolates string values verbatim into SQL single quotes WITHOUT escaping.
 *   - Rejects unescaped single quotes or dangling backslashes (syntax error!).
 *   - Converts '' into SQL NULL whenever $nullValues === true (PrestaShop's trap).
 *   - Rejects any HTML-stripping pSQL() corruption by tracking escape($v, $htmlOk).
 */
final class AuditStrictPrestaShopDb
{
    /** @var array<int, string> */
    public $queries = array();

    /** @var array<int, array<string, mixed>> */
    public $insertedRows = array();

    /** @var array<int, array{value: string, html_ok: bool}> */
    public $escapeCalls = array();

    /** @var array<string, string> */
    public $scalarResponses = array();

    /** @var array<int, string> */
    public $locks = array();

    public function escape($str, $htmlOk = false)
    {
        $this->escapeCalls[] = array('value' => (string) $str, 'html_ok' => (bool) $htmlOk);
        $escaped = str_replace(
            array('\\', "\0", "\n", "\r", "'", '"', "\x1a"),
            array('\\\\', '\\0', '\\n', '\\r', "\\'", '\\"', '\\Z'),
            (string) $str
        );
        if (!$htmlOk) {
            // Mimic real PrestaShop pSQL($str, false) which strips HTML and runs nl2br!
            $escaped = strip_tags(nl2br($escaped));
        }

        return $escaped;
    }

    public function insert($table, $data, $nullValues = false, $useCache = true, $type = 1, $addPrefix = true)
    {
        $parts = array();
        foreach ($data as $col => $val) {
            if (is_array($val) && isset($val['type']) && $val['type'] === 'sql') {
                $parts[$col] = $val['value'];
                continue;
            }
            if ($val === null || ($val === '' && $nullValues)) {
                $parts[$col] = 'NULL';
                continue;
            }
            if (is_int($val) || is_float($val)) {
                $parts[$col] = (string) $val;
                continue;
            }
            $s = (string) $val;
            // Verify the string is validly MySQL-escaped when interpolated into '...':
            $len = strlen($s);
            for ($i = 0; $i < $len; $i++) {
                if ($s[$i] === '\\') {
                    if ($i + 1 >= $len) {
                        throw new \PrestaShopDatabaseException('SQL syntax error: dangling backslash in column ' . $col);
                    }
                    $i++;
                    continue;
                }
                if ($s[$i] === "'") {
                    throw new \PrestaShopDatabaseException('SQL syntax error: unescaped apostrophe in column ' . $col . ': ' . $s);
                }
            }
            $parts[$col] = "'" . $s . "'";
        }

        $sql = 'INSERT INTO `' . $table . '` (`' . implode('`, `', array_keys($parts)) . '`) VALUES (' . implode(', ', array_values($parts)) . ')';
        $this->queries[] = $sql;
        $this->insertedRows[] = array('table' => $table, 'parts' => $parts, 'null_values' => $nullValues, 'raw' => $data);

        return true;
    }

    public function execute($sql)
    {
        $this->queries[] = (string) $sql;
        return true;
    }

    public function executeS($sql, $array = true, $useCache = true)
    {
        $this->queries[] = (string) $sql;
        return array();
    }

    public function getValue($sql, $useCache = true)
    {
        $this->queries[] = (string) $sql;
        if (preg_match("/SELECT GET_LOCK\('([^']+)'/", (string) $sql, $m)) {
            $this->locks[] = 'GET:' . $m[1];
            return $this->scalarResponses['GET_LOCK'] ?? '1';
        }
        if (preg_match("/SELECT RELEASE_LOCK\('([^']+)'/", (string) $sql, $m)) {
            $this->locks[] = 'RELEASE:' . $m[1];
            return '1';
        }
        if (preg_match("/SELECT IS_USED_LOCK\('([^']+)'/", (string) $sql, $m)) {
            return $this->scalarResponses['IS_USED_LOCK'] ?? '1';
        }
        if (strpos((string) $sql, 'order_history') !== false) {
            return $this->scalarResponses['order_history'] ?? '0';
        }

        return '';
    }

    public function getRow($sql, $useCache = true)
    {
        $this->queries[] = (string) $sql;
        return false;
    }

    public function getNumberError()
    {
        return 0;
    }
}

final class AuditNativeMappingDb implements \PaymosPrestaShop\DbInterface
{
    public $mappings = array();
    public $payments = array(array('id_order_payment' => 5, 'id_currency' => 1, 'amount' => '100.00'));
    public $slips = array();
    public $siblings = array(array('id_order' => 42));
    public $shopId = 1;
    public $discounts = '0.00';
    public $wrapping = '0.00';

    public function execute($sql) { return true; }
    public function insert($table, array $row) { return true; }
    public function escape($value) { return addslashes((string) $value); }
    public function getValue($sql) { return ''; }
    public function getRow($sql) { return array('iso_code' => 'USD', 'precision' => 2); }
    public function getRows($sql)
    {
        if (strpos($sql, '`paymos_invoice`') !== false) { return $this->mappings; }
        if (strpos($sql, '`order_payment`') !== false) { return $this->payments; }
        if (strpos($sql, '`order_detail`') !== false) {
            return array(array(
                'id_order_detail' => 1, 'product_quantity' => 1, 'product_quantity_refunded' => 0,
                'product_quantity_return' => 0, 'product_quantity_reinjected' => 0,
                'total_price_tax_incl' => '100.00', 'total_price_tax_excl' => '83.33',
            ));
        }
        if (strpos($sql, '`order_slip`') !== false) { return $this->slips; }
        if (strpos($sql, 'SELECT `reference`') === 0) { return array(array('reference' => 'ORDER42')); }
        if (strpos($sql, 'SELECT id_order ') === 0 || strpos($sql, 'SELECT `id_order` ') === 0) { return $this->siblings; }
        if (strpos($sql, '`orders`') !== false) {
            return array(array(
                'id_order' => 42, 'module' => 'paymos', 'reference' => 'ORDER42',
                'id_currency' => 1, 'id_customer' => 2, 'id_shop' => $this->shopId,
                'total_paid_tax_incl' => '100.00', 'total_shipping_tax_incl' => '0.00',
                'total_discounts_tax_incl' => $this->discounts, 'total_wrapping_tax_incl' => $this->wrapping,
            ));
        }
        throw new RuntimeException('Unexpected SQL in AuditNativeMappingDb: ' . $sql);
    }
}

function audit_reset_globals(): void
{
    Configuration::$values = array();
    Configuration::$globalValues = array();
    Configuration::$shopValues = array();
    Tools::$values = array();
    Tools::$redirects = array();
    Profile::$access = array('view' => '1', 'edit' => '1');
    Profile::$accessByTab = array();
    Shop::$context = Shop::CONTEXT_SHOP;
    Shop::$groupsByShop = array();
    Order::$shopId = 1;
    Order::$states = array();
    Order::$modulesById = array();
    Order::$byReference = array();
    Order::$paid = true;
    Customer::$emailsById = array();
    Currency::$map = array();
    OrderState::$validIds = array();
    OrderHistory::$nextAddResult = true;
    OrderHistory::$nextHistoryId = 101;
    OrderHistory::$persistStateOnAdd = true;
    Message::$saved = array();
    Module::$instances = array();
    Module::$permissionConfigure = null;
    PrestaShopLogger::$logs = array();
    Tab::$idsByClass = array('AdminOrders' => 1, 'AdminModules' => 2);
    \PrestaShop\PrestaShop\Adapter\SymfonyContainer::$instance = null;
    unset($_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'], $_SERVER['REDIRECT_HTTP_X_WEBHOOK_SIGNATURE']);
}

function audit_make_paymos_module(array $overrides = array())
{
    $smarty = new class {
        public $assigned = array();
        public function assign($vars)
        {
            if (is_array($vars)) {
                $this->assigned = array_merge($this->assigned, $vars);
            }
        }
    };
    $link = new class {
        public $adminCalls = array();
        public function getAdminLink($controller, $withToken = true, $sfRouteParams = array(), $params = array())
        {
            $this->adminCalls[] = array('controller' => $controller, 'withToken' => $withToken, 'sf' => $sfRouteParams, 'params' => $params);
            $q = array_merge(array('controller' => $controller), $params);
            if ($withToken) {
                $q['token'] = Tools::getAdminTokenLite($controller);
            }
            return 'https://shop.example.test/admin/index.php?' . http_build_query($q);
        }
        public function getModuleLink($module, $controller, $params = array(), $ssl = null)
        {
            return 'https://shop.example.test/module/' . $module . '/' . $controller . (count($params) ? '?' . http_build_query($params) : '');
        }
        public function getPageLink($controller, $ssl = null, $idLang = null, $request = null)
        {
            $query = is_array($request) ? '?' . http_build_query($request) : '';
            return 'https://shop.example.test/' . $controller . $query;
        }
    };
    $employee = new class {
        public $id = 1;
        public $id_profile = 1;
        public $logged = true;
        public function isLoggedBack() { return $this->logged; }
    };
    $shop = new class {
        public $id = 1;
        public $id_shop_group = 1;
        public $baseUrl = 'https://shop1.example.test/';
        public function getBaseURL($autoSecure = false, $addBaseUri = true) { return $this->baseUrl; }
    };

    $module = new class extends Paymos {
        public $id = 10;
        public $name = 'paymos';
        public $active = true;
        public $displayName = 'Paymos';
        public $context;
        public $fetched = array();

        public function __construct() {}

        public function fetch($templatePath, $cacheId = null, $compileId = null)
        {
            $this->fetched[] = (string) $templatePath;
            return 'RENDERED:' . (string) $templatePath;
        }
    };

    $module->context = (object) array(
        'smarty' => $smarty,
        'link' => $link,
        'employee' => $employee,
        'shop' => $shop,
        'language' => (object) array('id' => 1),
    );

    foreach ($overrides as $k => $v) {
        if ($k === 'shop_id') { $shop->id = (int) $v; }
        elseif ($k === 'shop_url') { $shop->baseUrl = (string) $v; }
        elseif ($k === 'logged') { $employee->logged = (bool) $v; }
        elseif ($k === 'profile') { $employee->id_profile = (int) $v; }
    }

    return $module;
}

function audit_seal_credentials(array $environments): string
{
    if (!defined('_COOKIE_KEY_')) {
        define('_COOKIE_KEY_', 'unit-test-installation-key-not-a-credential');
    }

    return AesGcmEnvelope::seal(
        array('schema' => 1, 'environments' => CredentialSet::normalize($environments)),
        _COOKIE_KEY_,
        'paymos-prestashop-credentials-v1'
    );
}

/** Bug #1: SQL escaping in PrestaShopDb & RefundDatabase + no pSQL HTML/newline corruption. */
function test_audit_01_sql_escaping_and_null_handling_in_both_db_adapters()
{
    $payloads = array(
        'apostrophes' => "Men's Jacket — L'Oréal & L'avoir",
        'backslashes' => 'C:\\Users\\shop\\data\\',
        'json_quotes' => '{"title":"Men\'s \"Pro\" Coat","desc":"Line 1\\nLine 2"}',
        'html_script' => '<script>alert("xss")</script><b>Bold</b>',
        'newlines' => "first line\nsecond line\r\nthird line",
        'empty_string' => '',
        'explicit_null' => null,
        'integer' => 42,
    );

    foreach (array('PrestaShopDb', 'RefundDatabase') as $adapterClass) {
        $strict = new AuditStrictPrestaShopDb();
        $db = $adapterClass === 'PrestaShopDb' ? new PrestaShopDb($strict) : new RefundDatabase($strict);

        assertTrueValue($db->insert('ps_paymos_test', $payloads), $adapterClass . ' must insert tricky values cleanly.');
        assertSameValue(1, count($strict->insertedRows), $adapterClass . ' issues one insert.');
        $recorded = $strict->insertedRows[0];
        assertFalseValue($recorded['null_values'], $adapterClass . ' passes null_values=false so empty strings stay empty.');
        assertSameValue('NULL', $recorded['parts']['explicit_null'], $adapterClass . ' maps PHP null to SQL NULL literal.');
        assertSameValue("''", $recorded['parts']['empty_string'], $adapterClass . ' keeps intentional empty string as empty string, never NULL.');
        assertSameValue('42', $recorded['parts']['integer'], $adapterClass . ' preserves integer values.');

        foreach ($strict->escapeCalls as $call) {
            assertTrueValue($call['html_ok'], $adapterClass . ' must pass htmlOk=true so HTML tags and newlines are never stripped.');
        }

        // Verify escape() preserves HTML tags and newlines verbatim (only SQL-escaped).
        $escapedHtml = $db->escape("<script>x</script>\nline2");
        assertContainsValue('<script>', $escapedHtml, $adapterClass . '::escape must not strip HTML tags via pSQL().');
        assertFalseValue(strpos($escapedHtml, '<br') !== false, $adapterClass . '::escape must not inject <br> via nl2br.');
    }
}

/** Bug #2: composer.json PSR-4 autoload & build script dual autoloader. */
function test_audit_02_composer_psr4_autoload_and_build_script_dual_autoloader()
{
    $composer = json_decode((string) file_get_contents(PAYMOS_PRESTASHOP_PLUGIN_DIR . 'composer.json'), true);
    assertSameValue('paymos/src/', $composer['autoload']['psr-4']['PaymosPrestaShop\\'] ?? null, 'Monorepo composer.json declares PSR-4 autoload for PaymosPrestaShop.');

    $buildScriptPath = dirname(PAYMOS_PRESTASHOP_PLUGIN_DIR, 2) . '/scripts/build-prestashop-plugin.ps1';
    if (is_file($buildScriptPath)) {
        $buildScript = (string) file_get_contents($buildScriptPath);
        assertContainsValue("PaymosPrestaShop\\", $buildScript, 'Build script rewrites PSR-4 autoload and registers PaymosPrestaShop in vendor/autoload.php.');
        assertContainsValue("'Paymos\\\\' => __DIR__ . '/paymos/php-sdk/src/'", $buildScript, 'Packaged vendor/autoload.php registers Paymos SDK namespace.');
        assertContainsValue("'PaymosPrestaShop\\\\' => dirname(__DIR__) . '/src/'", $buildScript, 'Packaged vendor/autoload.php registers PaymosPrestaShop namespace.');
        assertContainsValue('vendor/index.php', str_replace('\\', '/', str_replace('$stagedVendor "index.php"', 'vendor/index.php', $buildScript)), 'Build script copies index.php into vendor/.');
    }
}

/** Bug #3: PS 9 null AdminController::$currentIndex replaced with Link::getAdminLink(). */
function test_audit_03_admin_module_url_avoids_null_current_index_on_ps9()
{
    audit_reset_globals();
    $module = audit_make_paymos_module();

    $startUrl = $module->adminModuleUrl(array('paymosConnectStart' => '1'), true);
    assertContainsValue('controller=AdminModules', $startUrl, 'adminModuleUrl targets AdminModules.');
    assertContainsValue('configure=paymos', $startUrl, 'adminModuleUrl includes configure=paymos.');
    assertContainsValue('paymosConnectStart=1', $startUrl, 'adminModuleUrl includes action query param.');
    assertContainsValue('token=admin-csrf-AdminModules', $startUrl, 'adminModuleUrl includes token when requested.');

    $noTokenUrl = $module->adminModuleUrl(array(), false);
    assertFalseValue(strpos($noTokenUrl, 'token=') !== false, 'HelperForm currentIndex omits duplicate token.');

    $source = (string) file_get_contents(PAYMOS_PRESTASHOP_MODULE_DIR . 'paymos.php');
    // Remove comments and verify AdminController::$currentIndex is never referenced in code.
    $codeOnly = preg_replace('!//.*$|/\*.*?\*/!ms', '', $source);
    assertFalseValue(strpos((string) $codeOnly, 'AdminController::$currentIndex') !== false, 'paymos.php must never rely on AdminController::$currentIndex.');
}

/** Bug #4: RBAC, POST, and CSRF verification on Connect, Disconnect, and Settings in getContent(). */
function test_audit_04_admin_connect_disconnect_and_settings_enforce_post_rbac_csrf()
{
    audit_reset_globals();
    $module = audit_make_paymos_module();

    // GET request refused (405).
    $_SERVER['REQUEST_METHOD'] = 'GET';
    Tools::$values = array('paymos_csrf' => 'admin-csrf-AdminModules');
    $res = $module->processConnectAction('start');
    assertSameValue(405, $res['status'], 'GET to Connect endpoint must return 405.');

    // POST without CSRF refused (403).
    $_SERVER['REQUEST_METHOD'] = 'POST';
    Tools::$values = array('paymos_csrf' => 'wrong-token');
    $res = $module->processConnectAction('poll');
    assertSameValue(403, $res['status'], 'Invalid CSRF token must return 403.');

    // POST by logged-out employee refused (403).
    $module->context->employee->logged = false;
    Tools::$values = array('paymos_csrf' => 'admin-csrf-AdminModules');
    $res = $module->processConnectAction('start');
    assertSameValue(403, $res['status'], 'Logged-out employee must return 403.');
    assertFalseValue($module->canConfigure(), 'Logged-out employee cannot configure.');

    // POST by employee without AdminModules edit/configure permission refused (403).
    $module->context->employee->logged = true;
    Profile::$accessByTab[2] = array('view' => '1', 'edit' => '0');
    assertFalseValue($module->canConfigure(), 'Employee lacking AdminModules edit cannot configure.');
    $res = $module->processConnectAction('start');
    assertSameValue(403, $res['status'], 'Missing AdminModules permission must return 403.');

    // Module::getPermissionStatic denial also blocks configure.
    Profile::$accessByTab[2] = array('view' => '1', 'edit' => '1');
    Module::$permissionConfigure = false;
    assertFalseValue($module->canConfigure(), 'Module configure permission denial must block configure.');
    Module::$permissionConfigure = null;

    // PrestaShop 8/9 replaces legacy AdminModules tab with AdminModulesSf / AdminModulesManage.
    $savedTabs = Tab::$idsByClass;
    Tab::$idsByClass = array('AdminOrders' => 1, 'AdminModulesSf' => 12, 'AdminModulesManage' => 13);
    Profile::$accessByTab[12] = array('view' => '1', 'edit' => '0');
    Profile::$accessByTab[13] = array('view' => '1', 'edit' => '0');
    assertFalseValue($module->canConfigure(), 'PS 8/9 employee without AdminModulesSf/Manage edit cannot configure.');
    Profile::$accessByTab[12] = array('view' => '1', 'edit' => '1');
    assertTrueValue($module->canConfigure(), 'PS 8/9 employee with AdminModulesSf edit can configure even without legacy AdminModules tab.');
    Tab::$idsByClass = $savedTabs;

    // Settings update (submitPaymos) rejects GET / missing CSRF and never writes PAYMOS_MODE.
    $_SERVER['REQUEST_METHOD'] = 'GET';
    Tools::$values = array('submitPaymos' => '1', 'PAYMOS_MODE' => 'live', 'paymos_csrf' => 'admin-csrf-AdminModules');
    $html = $module->getContent();
    assertContainsValue('Invalid request method.', $html, 'submitPaymos over GET is rejected.');
    assertSameValue(false, Configuration::get('PAYMOS_MODE', null, 1, 1), 'Rejected submitPaymos must not mutate PAYMOS_MODE.');

    // Valid POST + CSRF + permission writes PAYMOS_MODE scoped to shop 1.
    $_SERVER['REQUEST_METHOD'] = 'POST';
    Tools::$values = array('submitPaymos' => '1', 'PAYMOS_MODE' => 'live', 'paymos_csrf' => 'admin-csrf-AdminModules');
    $html = $module->getContent();
    assertContainsValue('Settings updated.', $html, 'Valid POST submitPaymos succeeds.');
    assertSameValue('live', Configuration::get('PAYMOS_MODE', null, 1, 1), 'Valid submitPaymos updates shop-scoped PAYMOS_MODE.');

    audit_reset_globals();
}

/** Bug #5: Callback & Reconcile bypass maintenance mode + geolocation, reject inactive/non-POST. */
function test_audit_05_callback_and_reconcile_bypass_maintenance_geolocation_and_enforce_guards()
{
    audit_reset_globals();

    foreach (array('PaymosCallbackModuleFrontController', 'PaymosReconcileModuleFrontController') as $class) {
        $ctrl = new $class();
        $maint = new ReflectionMethod($class, 'displayMaintenancePage');
        $geo = new ReflectionMethod($class, 'geolocationManagement');
        if (PHP_VERSION_ID < 80100) {
            $maint->setAccessible(true);
            $geo->setAccessible(true);
        }
        assertSameValue($class, $maint->getDeclaringClass()->getName(), $class . ' overrides displayMaintenancePage().');
        assertSameValue($class, $geo->getDeclaringClass()->getName(), $class . ' overrides geolocationManagement().');
        assertSameValue(null, $maint->invoke($ctrl), $class . ' displayMaintenancePage() is a no-op.');
        assertFalseValue($geo->invoke($ctrl, 'US'), $class . ' geolocationManagement() returns false.');
    }

    // Exercise callback.php inactive (503) and non-POST (405) guards directly.
    $callback = new class extends PaymosCallbackModuleFrontController {
        public $lastStatus = 0;
        public $lastBody = '';
        public $lastHeaders = array();
        protected function respond($statusCode, $body, array $headers = array())
        {
            $this->lastStatus = (int) $statusCode;
            $this->lastBody = (string) $body;
            $this->lastHeaders = $headers;
        }
    };
    $callback->module = (object) array('active' => false);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $callback->initContent();
    assertSameValue(503, $callback->lastStatus, 'Inactive module callback must return 503.');

    $callback->module = (object) array('active' => true);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $callback->initContent();
    assertSameValue(405, $callback->lastStatus, 'Non-POST callback must return 405.');
    assertSameValue(array('Allow: POST'), $callback->lastHeaders, '405 callback includes Allow: POST header.');

    audit_reset_globals();
}

/** Bug #6: Multi-shop isolation across Connect, sourceUrl, global order states, Reconciler, and Refunds. */
function test_audit_06_multishop_isolation_across_connect_source_url_states_reconciler_and_refunds()
{
    audit_reset_globals();

    // 1. Refuse Connect / Disconnect / Mode writes outside CONTEXT_SHOP.
    $module = audit_make_paymos_module(array('shop_id' => 1, 'shop_url' => 'https://shop1.example.test/fr/'));
    Shop::$context = Shop::CONTEXT_ALL;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    Tools::$values = array('paymos_csrf' => 'admin-csrf-AdminModules');
    $startRes = $module->processConnectAction('start');
    assertContainsValue('Select a specific shop', $startRes['payload']['error'] ?? '', 'Connect start refuses CONTEXT_ALL.');
    $pollRes = $module->processConnectAction('poll');
    assertContainsValue('Select a specific shop', $pollRes['payload']['error'] ?? '', 'Connect poll refuses CONTEXT_ALL.');

    // 2. sourceUrl() uses Shop::getBaseURL(true, true) per shop.
    $srcMethod = new ReflectionMethod($module, 'sourceUrl');
    if (PHP_VERSION_ID < 80100) { $srcMethod->setAccessible(true); }
    assertSameValue('https://shop1.example.test/fr', $srcMethod->invoke($module), 'sourceUrl uses shop 1 base URL.');
    $module->context->shop->baseUrl = 'https://shop2.example.test/';
    assertSameValue('https://shop2.example.test', $srcMethod->invoke($module), 'sourceUrl switches with shop 2 base URL.');

    // 3. Disconnecting Shop 1 leaves Shop 2 credentials and connect state untouched!
    Shop::$context = Shop::CONTEXT_SHOP;
    $creds1 = audit_seal_credentials(array('sandbox' => array('api_key' => 'pk_test_shop1', 'api_secret' => 'sk_test_shop1', 'project_id' => 'prj_shop1', 'webhook_secret' => 'whsec_shop1')));
    $creds2 = audit_seal_credentials(array('sandbox' => array('api_key' => 'pk_test_shop2', 'api_secret' => 'sk_test_shop2', 'project_id' => 'prj_shop2', 'webhook_secret' => 'whsec_shop2')));
    Configuration::updateValue('PAYMOS_CREDENTIALS_V1', $creds1, false, 1, 1);
    Configuration::updateValue('PAYMOS_CONNECT_STATE_V1', 'state_shop1', false, 1, 1);
    Configuration::updateValue('PAYMOS_CREDENTIALS_V1', $creds2, false, 1, 2);
    Configuration::updateValue('PAYMOS_CONNECT_STATE_V1', 'state_shop2', false, 1, 2);

    $module->context->shop->id = 1;
    Tools::$values = array('paymosDisconnect' => '1', 'paymos_csrf' => 'admin-csrf-AdminModules');
    $module->getContent();
    assertSameValue('', Configuration::get('PAYMOS_CREDENTIALS_V1', null, 1, 1), 'Shop 1 credentials cleared.');
    assertSameValue('', Configuration::get('PAYMOS_CONNECT_STATE_V1', null, 1, 1), 'Shop 1 connect state cleared.');
    assertSameValue($creds2, Configuration::get('PAYMOS_CREDENTIALS_V1', null, 1, 2), 'Shop 2 credentials preserved.');
    assertSameValue('state_shop2', Configuration::get('PAYMOS_CONNECT_STATE_V1', null, 1, 2), 'Shop 2 connect state preserved.');

    // 4. PAYMOS_OS_* states are read globally via Configuration::getGlobalValue().
    Configuration::updateGlobalValue('PAYMOS_OS_PENDING', 31);
    Configuration::updateGlobalValue('PAYMOS_OS_CONFIRMING', 32);
    Configuration::updateGlobalValue('PAYMOS_OS_MANUAL_REVIEW', 33);
    $adapter = new PrestaShopAdapter(new AuditStrictPrestaShopDb());
    assertSameValue(31, $adapter->orderStateId('pending'), 'pending order state read globally.');
    assertSameValue(32, $adapter->orderStateId('confirming'), 'confirming order state read globally.');
    assertSameValue(33, $adapter->orderStateId('manual_review'), 'manual_review order state read globally.');

    // 5. RefundNativePlatform::snapshot() reads PS_ORDER_RETURN scoped to order id_shop.
    Configuration::updateValue('PS_ORDER_RETURN', 1, false, 1, 1);
    Configuration::updateValue('PS_ORDER_RETURN', 0, false, 1, 2);
    $shopDb = new AuditNativeMappingDb();
    $shopDb->mappings = array(prestashop_snapshot(array('status' => 'paid')));
    $native = new RefundNativePlatform(new RefundIntentStore($shopDb));
    $shopDb->shopId = 1;
    assertTrueValue($native->snapshot(42)['returns_enabled'], 'Shop 1 reads PS_ORDER_RETURN=1.');
    $shopDb->shopId = 2;
    assertFalseValue($native->snapshot(42)['returns_enabled'], 'Shop 2 reads PS_ORDER_RETURN=0.');

    // 6. Reconciler::run() resolves per-order shop settings via settingsResolver.
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array('id_order' => 101, 'external_order_id' => 'ps_101_0', 'paymos_invoice_id' => 'inv_s2', 'project_id' => 'prj_shop2', 'created_at' => date('Y-m-d H:i:s', 1708990000))));
    $fakePs = new FakePrestaShopAdapter();
    $fakePs->orders[101] = prestashop_order(array('id_order' => 101, 'id_shop' => 2));
    $seenProjects = array();
    $transport = new MockTransport(array(new HttpResponse(200, json_encode(array(
        'invoice_id' => 'inv_s2', 'project_id' => 'prj_shop2', 'status' => 'paid', 'is_test' => true,
        'order' => array('external_id' => 'ps_101_0', 'amount' => '100', 'currency' => 'USD'),
    )), array())));
    $reconciler = new Reconciler(
        $store,
        $fakePs,
        static function ($env, $rowSettings) use ($transport, &$seenProjects) {
            $seenProjects[] = $rowSettings['PAYMOS_SANDBOX_PROJECT_ID'] ?? '';
            return new Client(new ClientConfig('pk_test_shop2', 'sk_test_shop2', 'https://api.paymos.test'), $transport);
        },
        null,
        static function ($idShop) {
            return prestashop_settings(array('PAYMOS_SANDBOX_PROJECT_ID' => 'prj_shop' . $idShop));
        }
    );
    assertSameValue(1, $reconciler->run(prestashop_settings(), 1709000000), 'Multi-shop reconciler completes order for shop 2.');
    assertSameValue(array('prj_shop2'), $seenProjects, 'Reconciler used shop 2 settings for order 101.');

    // 7. RefundAdapter resolves credentials and client per order id_shop.
    $seenRefundShops = array();
    list($_, $rfStore, $rfNative, $rfTransport) = prestashop_refund_fixture();
    $rfNative->identity['id_shop'] = 2;
    $rfClient = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $rfTransport);
    $rfAdapter = new RefundAdapter(
        $rfStore,
        $rfNative,
        static function ($env, $idShop = null) use (&$seenRefundShops) {
            $seenRefundShops[] = 'cred:' . (string) $idShop;
            return array('project_id' => 'prj_123', 'capabilities' => array('invoice_refunds_v1'), 'refund_contract_version' => 1);
        },
        static function ($env, $idShop = null) use ($rfClient, &$seenRefundShops) {
            $seenRefundShops[] = 'client:' . (string) $idShop;
            return $rfClient;
        }
    );
    $rfAdapter->preview(42);
    assertContainsValue('cred:2', implode(',', $seenRefundShops), 'RefundAdapter passes order id_shop to credentials loader.');
    assertContainsValue('client:2', implode(',', $seenRefundShops), 'RefundAdapter passes order id_shop to client factory.');

    audit_reset_globals();
}

/** Bug #7: Split multi-address / multi-package carts refused in hookPaymentOptions and validation. */
function test_audit_07_split_cart_detection_in_hook_and_validation()
{
    audit_reset_globals();
    $module = audit_make_paymos_module();
    Configuration::updateGlobalValue('PAYMOS_OS_PENDING', 31);
    Configuration::updateValue('PAYMOS_MODE', 'sandbox', false, 1, 1);
    Configuration::updateValue('PAYMOS_CREDENTIALS_V1', audit_seal_credentials(array(
        'sandbox' => array('api_key' => 'pk_test_123', 'api_secret' => 'sk_test_123', 'project_id' => 'prj_123', 'webhook_secret' => 'whsec_123'),
    )), false, 1, 1);

    $singleCart = new class {
        public $id_currency = 1;
        public function getDeliveryOptionList() { return array(10 => array('1,' => array())); }
        public function getPackageList() { return array(10 => array(0 => array())); }
        public function getOrderTotal($withTaxes = true, $type = 3) { return 50.0; }
    };
    $multiAddrCart = new class {
        public $id_currency = 1;
        public function getDeliveryOptionList() { return array(10 => array('1,' => array()), 11 => array('2,' => array())); }
        public function getPackageList() { return array(10 => array(0 => array()), 11 => array(0 => array())); }
        public function getOrderTotal($withTaxes = true, $type = 3) { return 50.0; }
    };
    $multiPackageCart = new class {
        public $id_currency = 1;
        public function getDeliveryOptionList() { return array(10 => array('1,2,' => array())); }
        public function getPackageList() { return array(10 => array(0 => array(), 1 => array())); }
        public function getOrderTotal($withTaxes = true, $type = 3) { return 50.0; }
    };

    assertFalseValue($module->isSplitCart($singleCart), 'Single-package cart is allowed.');
    assertTrueValue($module->isSplitCart($multiAddrCart), 'Multi-address cart is detected as split.');
    assertTrueValue($module->isSplitCart($multiPackageCart), 'Multi-carrier package cart is detected as split.');

    if (!defined('_PS_MODULE_DIR_')) {
        define('_PS_MODULE_DIR_', PAYMOS_PRESTASHOP_PLUGIN_DIR);
    }
    assertSameValue(1, count($module->hookPaymentOptions(array('cart' => $singleCart))), 'Single-package cart sees Paymos option.');
    assertSameValue(array(), $module->hookPaymentOptions(array('cart' => $multiAddrCart)), 'Multi-address cart hides Paymos option.');
    assertSameValue(array(), $module->hookPaymentOptions(array('cart' => $multiPackageCart)), 'Multi-package cart hides Paymos option.');

    $validationSource = (string) file_get_contents(PAYMOS_PRESTASHOP_MODULE_DIR . 'controllers/front/validation.php');
    assertContainsValue('isSplitCart($cart)', $validationSource, 'validation.php refuses split carts before validateOrder.');
    assertContainsValue('Order::getByReference(', $validationSource, 'validation.php verifies single order by reference after validateOrder.');

    audit_reset_globals();
}

/** Bug #8: Per-cart MySQL GET_LOCK, unconnected shop hidden, zero/negative amounts rejected. */
function test_audit_08_checkout_lock_unconnected_shop_and_zero_amount_rejected()
{
    audit_reset_globals();
    $module = audit_make_paymos_module();
    $cart = new class {
        public $id_currency = 1;
        public $total = 100.0;
        public function getDeliveryOptionList() { return array(1 => array('1,' => array())); }
        public function getPackageList() { return array(1 => array(0 => array())); }
        public function getOrderTotal($withTaxes = true, $type = 3) { return $this->total; }
    };

    // Unconnected shop -> no payment option.
    Configuration::updateGlobalValue('PAYMOS_OS_PENDING', 31);
    assertSameValue(array(), $module->hookPaymentOptions(array('cart' => $cart)), 'Unconnected shop hides Paymos at checkout.');

    // Connected, but pending state missing -> no payment option.
    Configuration::updateGlobalValue('PAYMOS_OS_PENDING', 0);
    Configuration::updateValue('PAYMOS_MODE', 'sandbox', false, 1, 1);
    Configuration::updateValue('PAYMOS_CREDENTIALS_V1', audit_seal_credentials(array(
        'sandbox' => array('api_key' => 'pk_test_123', 'api_secret' => 'sk_test_123', 'project_id' => 'prj_123', 'webhook_secret' => 'whsec_123'),
    )), false, 1, 1);
    assertSameValue(array(), $module->hookPaymentOptions(array('cart' => $cart)), 'Missing PAYMOS_OS_PENDING hides Paymos at checkout.');

    // Connected + state present, but zero-amount cart -> no payment option.
    Configuration::updateGlobalValue('PAYMOS_OS_PENDING', 31);
    $cart->total = 0.0;
    assertSameValue(array(), $module->hookPaymentOptions(array('cart' => $cart)), 'Zero-amount cart hides Paymos at checkout.');

    // Per-cart lock name <= 64 chars, releases in finally even on throw, throws when busy.
    $lockName = PrestaShopAdapter::cartLockName(987654);
    assertTrueValue(strlen($lockName) <= 64, 'Cart lock name respects MySQL 64-char limit.');

    $strictDb = new AuditStrictPrestaShopDb();
    $adapter = new PrestaShopAdapter($strictDb);
    $threw = false;
    try {
        $adapter->withCartLock(99, static function () {
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException $e) {
        $threw = true;
    }
    assertTrueValue($threw, 'Exception inside cart lock propagates.');
    assertSameValue(array('GET:' . PrestaShopAdapter::cartLockName(99), 'RELEASE:' . PrestaShopAdapter::cartLockName(99)), $strictDb->locks, 'Cart lock is released in finally even on exception.');

    $strictDb->scalarResponses['GET_LOCK'] = '0';
    $busyThrew = false;
    try {
        $adapter->withCartLock(99, static function () { return 'never'; });
    } catch (EventInProgressException $e) {
        $busyThrew = true;
    }
    assertTrueValue($busyThrew, 'Contended cart lock throws EventInProgressException.');

    // GatewayCheckout::amount() rejects 0 and negative values.
    foreach (array('0', '0.00', '-10.00') as $badTotal) {
        $fakePs = new FakePrestaShopAdapter();
        $fakePs->orders[42] = prestashop_order(array('total' => $badTotal));
        $rejected = false;
        try {
            (new GatewayCheckout(new InMemoryInvoiceStore(), $fakePs))->start(42, prestashop_settings());
        } catch (RuntimeException $e) {
            $rejected = strpos($e->getMessage(), 'positive decimal') !== false;
        }
        assertTrueValue($rejected, 'GatewayCheckout rejects amount ' . $badTotal . '.');
    }

    audit_reset_globals();
}

/** Bug #9: Stranded order after invoice-creation failure renders VIEW_FAILED. */
function test_audit_09_stranded_order_renders_view_failed_not_processing()
{
    $page = PendingPage::decide(11, 8, 14, false, null, true);
    assertSameValue(PendingPage::VIEW_FAILED, $page['view'], 'paymos_failed=1 renders VIEW_FAILED even while order remains pending.');
    assertSameValue('', $page['resume_url'], 'VIEW_FAILED never offers a resume link.');

    $validationSource = (string) file_get_contents(PAYMOS_PRESTASHOP_MODULE_DIR . 'controllers/front/validation.php');
    assertContainsValue('PendingPage::FAILED_PARAM', $validationSource, 'validation.php emits FAILED_PARAM for stranded orders.');
    $pendingSource = (string) file_get_contents(PAYMOS_PRESTASHOP_MODULE_DIR . 'controllers/front/pending.php');
    assertContainsValue('PendingPage::FAILED_PARAM', $pendingSource, 'pending.php reads FAILED_PARAM and passes it to PendingPage::decide().');
}

/** Bug #10: Gift wrapping rejected at preflight, 6-decimal OrderSlip rounded, empty customer email tolerated. */
function test_audit_10_refund_wrapping_preflight_6decimal_slip_rounding_and_empty_email()
{
    audit_reset_globals();

    // 1. Gift wrapping rejected in validDraft() during preflight.
    $native = new RefundNativePlatform(new RefundIntentStore(new PrestaShopRefundTestDb()));
    $snapshot = array(
        'amount_minor' => '10500', 'currency' => 'USD', 'delivered' => false, 'returns_enabled' => true,
        'shipping' => '0', 'discounts' => '0', 'wrapping' => '5.00', 'tax_included' => true,
        'details' => array(array('id_order_detail' => '1', 'product_quantity' => '1', 'total_price_tax_incl' => '100', 'total_price_tax_excl' => '100')),
    );
    $draft = $native->fullDraft($snapshot);
    assertFalseValue($native->validDraft($snapshot, $draft), 'Non-zero gift wrapping must fail validDraft() before any crypto leaves.');
    $snapshot['wrapping'] = '0.000000';
    assertTrueValue($native->validDraft($snapshot, $draft), 'Zero gift wrapping passes validDraft().');

    // 2. 6-decimal OrderSlip total rounds cleanly to currency precision in slipMatches().
    $slipDb = new AuditNativeMappingDb();
    $slipDb->mappings = array(prestashop_snapshot(array('status' => 'paid')));
    $slipPlatform = new RefundNativePlatform(new RefundIntentStore($slipDb));
    $snap = $slipPlatform->snapshot(42);
    $intent = new RefundIntent(array(
        'operation_id' => RefundIntentStore::uuid(),
        'request_token' => 'token-slip-round-01',
        'installation_id' => '11111111-1111-4111-8111-111111111111',
        'platform' => 'prestashop',
        'native_payment_key' => 'prestashop:42',
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'environment' => 'sandbox',
        'mode' => 'full',
        'full_draft' => $slipPlatform->fullDraft($snap),
        'native_identity' => $snap,
    ));
    $slipMatches = new ReflectionMethod($slipPlatform, 'slipMatches');
    if (PHP_VERSION_ID < 80100) { $slipMatches->setAccessible(true); }

    $slipDb->slips = array(array('id_order_slip' => '7', 'native_total' => '99.999998'));
    assertTrueValue($slipMatches->invoke($slipPlatform, $intent, '7'), '6-decimal slip total 99.999998 rounds to 100.00 and matches.');
    $slipDb->slips = array(array('id_order_slip' => '7', 'native_total' => '100.000001'));
    assertTrueValue($slipMatches->invoke($slipPlatform, $intent, '7'), '6-decimal slip total 100.000001 rounds to 100.00 and matches.');
    $slipDb->slips = array(array('id_order_slip' => '7', 'native_total' => '99.000001'));
    assertFalseValue($slipMatches->invoke($slipPlatform, $intent, '7'), 'Genuinely mismatched 6-decimal slip total 99.000001 is still rejected.');

    // 3. PS 8.2.x empty customer email allows applyFull() with mail=null; non-empty email still requires intercepted mail.
    $slipDb->slips = array();
    $bus = new class($slipDb) {
        private $db;
        public function __construct($db) { $this->db = $db; }
        public function handle($command) {
            $this->db->slips = array(array('id_order_slip' => '9', 'native_total' => '100.000000'));
            RefundNativePlatform::captureSlip(array('order' => new Order(42)));
        }
    };
    \PrestaShop\PrestaShop\Adapter\SymfonyContainer::$instance = new class($bus) {
        private $bus;
        public function __construct($bus) { $this->bus = $bus; }
        public function has($id) { return $id === 'paymos.refund_command_bus'; }
        public function get($id) { return $this->bus; }
    };

    // Empty email -> succeeds with mail=null.
    Customer::$emailsById[2] = '';
    $applied = $slipPlatform->applyFull($intent);
    assertSameValue('9', $applied['id'], 'Empty-email customer full refund records credit slip id.');
    assertSameValue(null, $applied['mail'], 'Empty-email customer full refund leaves mail null cleanly.');

    // Non-empty email without intercepted mail -> throws refund_native_mail_not_intercepted.
    $slipDb->slips = array();
    Customer::$emailsById[2] = 'buyer@example.test';
    $mailMissing = false;
    try {
        $slipPlatform->applyFull($intent);
    } catch (RuntimeException $e) {
        $mailMissing = $e->getMessage() === 'refund_native_mail_not_intercepted';
    }
    assertTrueValue($mailMissing, 'Non-empty customer email still requires credit_slip email interception.');

    audit_reset_globals();
}

/** Bug #11: RefundBlockedException implements ModuleErrorInterface & RefundCommandBus intercepts IssueReturnProductCommand. */
function test_audit_11_refund_command_bus_uses_module_error_interface_and_blocks_return_product()
{
    audit_reset_globals();

    $exc = new RefundBlockedException('Readable refund message');
    assertTrueValue($exc instanceof \PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorInterface, 'RefundBlockedException implements ModuleErrorInterface.');
    assertTrueValue($exc instanceof \PrestaShop\PrestaShop\Core\Domain\Order\Exception\OrderException, 'RefundBlockedException extends OrderException.');

    $inner = new class implements \PrestaShop\PrestaShop\Core\CommandBus\CommandBusInterface {
        public $handled = array();
        public function handle($command) { $this->handled[] = $command; return 'inner-ok'; }
    };
    $bus = new RefundCommandBus($inner);

    // Paymos order with IssueReturnProductCommand is blocked with RefundBlockedException.
    Order::$modulesById[42] = 'paymos';
    Module::$instances['paymos'] = (object) array('active' => true);
    $caught = null;
    try {
        $bus->handle(new \PrestaShop\PrestaShop\Core\Domain\Order\Command\IssueReturnProductCommand(42));
    } catch (RefundBlockedException $e) {
        $caught = $e;
    }
    assertTrueValue($caught !== null, 'IssueReturnProductCommand on Paymos order throws RefundBlockedException.');
    assertContainsValue('Paymos refunds panel', $caught->getMessage(), 'Blocked return message guides merchant clearly.');
    assertSameValue(array(), $inner->handled, 'Blocked return command never reaches inner bus.');

    // Paymos order with IssueStandardRefundCommand whose preflight fails throws human-readable RefundBlockedException.
    Module::$instances['paymos'] = new class {
        public $active = true;
        public function paymosNativeRefund($orderId, $command) {
            throw new RuntimeException('refund_partial_or_changed_draft');
        }
    };
    $caughtStd = null;
    try {
        $bus->handle(new \PrestaShop\PrestaShop\Core\Domain\Order\Command\IssueStandardRefundCommand(42));
    } catch (RefundBlockedException $e) {
        $caughtStd = $e;
    }
    assertTrueValue($caughtStd !== null, 'Standard refund failure throws RefundBlockedException.');
    assertContainsValue('Paymos only supports full refunds', $caughtStd->getMessage(), 'Standard refund error is humanized.');

    // Non-Paymos order passes through untouched.
    Order::$modulesById[99] = 'ps_wirepayment';
    assertSameValue('inner-ok', $bus->handle(new \PrestaShop\PrestaShop\Core\Domain\Order\Command\IssueReturnProductCommand(99)), 'Non-Paymos orders pass through to inner bus.');

    audit_reset_globals();
}

/** Bug #12: Dedicated AdminPaymosRefundController works for Order Managers without AdminModules access. */
function test_audit_12_admin_paymos_refund_controller_allows_order_manager_without_admin_modules()
{
    audit_reset_globals();

    $module = audit_make_paymos_module(array('shop_id' => 1, 'profile' => 3));
    // Order Manager: AdminOrders edit=1, AdminModules view=0 edit=0!
    Profile::$accessByTab[1] = array('view' => '1', 'edit' => '1');
    Profile::$accessByTab[2] = array('view' => '0', 'edit' => '0');
    assertFalseValue($module->canConfigure(), 'Order Manager cannot configure AdminModules.');

    $controller = new AdminPaymosRefundController();
    $controller->module = $module;
    $controller->context = $module->context;
    $controller->init();
    assertTrueValue($controller->viewAccess(), 'Order Manager has viewAccess on AdminPaymosRefundController.');

    // Valid POST with AdminPaymosRefund CSRF token succeeds!
    $_SERVER['REQUEST_METHOD'] = 'POST';
    Tools::$values = array(
        'paymosRefund' => '1',
        'paymos_order_id' => '42',
        'paymos_refund_mode' => 'full',
        'paymos_refund_token' => 'token-order-mgr-0001',
        'paymos_refund_csrf' => 'admin-csrf-AdminPaymosRefund',
    );
    $called = array();
    $res = $controller->handleRefundSubmission(static function ($orderId, $mode, $token) use (&$called) {
        $called = array($orderId, $mode, $token);
        return new class { public function cashState() { return 'created'; } };
    });
    assertTrueValue($res['ok'], 'Order Manager refund submission succeeds via AdminPaymosRefundController.');
    assertSameValue(array(42, 'full', 'token-order-mgr-0001'), $called, 'Executor received exact order, mode, and token.');

    // Wrong CSRF token (e.g. AdminModules token instead of AdminPaymosRefund) is rejected (403).
    Tools::$values['paymos_refund_csrf'] = 'admin-csrf-AdminModules';
    $resBadCsrf = $controller->handleRefundSubmission();
    assertFalseValue($resBadCsrf['ok'], 'Wrong controller CSRF token is rejected.');
    assertSameValue(403, $resBadCsrf['status_code'], 'Wrong CSRF token returns 403.');

    // Forbidden amount override parameter rejected.
    Tools::$values['paymos_refund_csrf'] = 'admin-csrf-AdminPaymosRefund';
    Tools::$values['amount'] = '12.34';
    $resBadField = $controller->handleRefundSubmission();
    assertFalseValue($resBadField['ok'], 'Amount field in refund POST is rejected.');
    assertSameValue('refund_mode_only', $resBadField['error_code'], 'Mode-only contract enforced.');

    // Tab registration and cleanup on install/uninstall.
    $installTab = new ReflectionMethod($module, 'installRefundTab');
    $uninstallTab = new ReflectionMethod($module, 'uninstallRefundTab');
    if (PHP_VERSION_ID < 80100) { $installTab->setAccessible(true); $uninstallTab->setAccessible(true); }
    assertTrueValue($installTab->invoke($module), 'installRefundTab registers AdminPaymosRefund.');
    assertTrueValue(Tab::getIdFromClassName('AdminPaymosRefund') > 0, 'AdminPaymosRefund tab exists after install.');
    assertTrueValue($uninstallTab->invoke($module), 'uninstallRefundTab removes AdminPaymosRefund.');
    assertSameValue(0, Tab::getIdFromClassName('AdminPaymosRefund'), 'AdminPaymosRefund tab removed on uninstall.');

    audit_reset_globals();
}

/** Bug #13: PrestaShopAdapter::setOrderState() succeeds with warning when email fails after persisted state. */
function test_audit_13_set_order_state_tolerates_email_failure_after_persisted_state()
{
    audit_reset_globals();

    $strictDb = new AuditStrictPrestaShopDb();
    $adapter = new PrestaShopAdapter($strictDb);
    Order::$states[42] = 1;
    OrderState::$validIds[5] = true;

    // Case 1: addWithemail returns false, but $history->id > 0 AND order state persisted to 5.
    OrderHistory::$nextAddResult = false;
    OrderHistory::$persistStateOnAdd = true;
    OrderHistory::$nextHistoryId = 555;
    $adapter->setOrderState(42, 5);
    assertSameValue(5, Order::$states[42], 'Order state persisted to 5.');
    assertTrueValue(count(PrestaShopLogger::$logs) >= 1, 'Email failure after persisted state is logged.');
    assertContainsValue('notification email failed', PrestaShopLogger::$logs[0]['message'], 'Log notes email failure.');

    // Case 2: addWithemail returns false AND state was NOT persisted -> MUST throw.
    Order::$states[42] = 1;
    OrderHistory::$nextAddResult = false;
    OrderHistory::$persistStateOnAdd = false;
    $threw = false;
    try {
        $adapter->setOrderState(42, 5);
    } catch (RuntimeException $e) {
        $threw = $e->getMessage() === 'PrestaShop order history could not be saved.';
    }
    assertTrueValue($threw, 'Real DB failure when history did not persist still throws.');

    audit_reset_globals();
}

/** Bug #14: Reconciler fail-closed + ACTION_IGNORE skip, OrderMapper no fallback, CallbackProcessor hardening. */
function test_audit_14_reconciler_fail_closed_order_mapper_no_fallback_callback_hardening()
{
    audit_reset_globals();

    // 1. Reconciler skips awaiting_client cleanly WITHOUT logging mismatch.
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array('created_at' => date('Y-m-d H:i:s', 1708990000))));
    $adapter = new FakePrestaShopAdapter();
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123', 'project_id' => 'prj_123', 'status' => 'awaiting_client', 'is_test' => true,
            'order' => array('external_id' => 'ps_42_0', 'amount' => '100', 'currency' => 'USD'),
        )), array()),
    )));
    $count = (new Reconciler($store, $adapter, static function () use ($client) { return $client; }))->run(prestashop_settings(), 1709000000);
    assertSameValue(0, $count, 'awaiting_client produces 0 updates.');
    assertSameValue(0, count($adapter->logs), 'awaiting_client does not log a spurious snapshot mismatch.');

    // 2. Reconciler fails CLOSED when any required field is empty/missing or is_test is non-boolean/wrong.
    $badInvoices = array(
        'missing_project_id' => array('invoice_id' => 'inv_123', 'status' => 'paid', 'is_test' => true, 'order' => array('external_id' => 'ps_42_0', 'amount' => '100', 'currency' => 'USD')),
        'empty_amount' => array('invoice_id' => 'inv_123', 'project_id' => 'prj_123', 'status' => 'paid', 'is_test' => true, 'order' => array('external_id' => 'ps_42_0', 'amount' => '', 'currency' => 'USD')),
        'wrong_invoice_id' => array('invoice_id' => 'inv_other', 'project_id' => 'prj_123', 'status' => 'paid', 'is_test' => true, 'order' => array('external_id' => 'ps_42_0', 'amount' => '100', 'currency' => 'USD')),
        'string_is_test' => array('invoice_id' => 'inv_123', 'project_id' => 'prj_123', 'status' => 'paid', 'is_test' => 'true', 'order' => array('external_id' => 'ps_42_0', 'amount' => '100', 'currency' => 'USD')),
        'wrong_is_test' => array('invoice_id' => 'inv_123', 'project_id' => 'prj_123', 'status' => 'paid', 'is_test' => false, 'order' => array('external_id' => 'ps_42_0', 'amount' => '100', 'currency' => 'USD')),
        'missing_currency' => array('invoice_id' => 'inv_123', 'project_id' => 'prj_123', 'status' => 'paid', 'is_test' => true, 'order' => array('external_id' => 'ps_42_0', 'amount' => '100', 'currency' => '')),
    );
    foreach ($badInvoices as $case => $badInvoice) {
        $s = new InMemoryInvoiceStore();
        $s->save(prestashop_snapshot(array('created_at' => date('Y-m-d H:i:s', 1708990000))));
        $a = new FakePrestaShopAdapter();
        $c = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
            new HttpResponse(200, json_encode($badInvoice), array()),
        )));
        $res = (new Reconciler($s, $a, static function () use ($c) { return $c; }))->run(prestashop_settings(), 1709000000);
        assertSameValue(0, $res, 'Reconciler must fail closed on ' . $case);
        assertSameValue(0, count($a->transitions), 'Reconciler must not transition order on ' . $case);
    }

    // 3. OrderMapper does NOT fall back to $row['amount'] / $row['currency'] when order total/currency is empty.
    foreach (array('total', 'currency') as $missingField) {
        $a = new FakePrestaShopAdapter();
        $a->orders[42][$missingField] = '';
        $event = new WebhookEvent(prestashop_invoice_event('evt_nofb', 'invoice.paid', 'paid'));
        $paid = (new OrderMapper($a))->apply($event, prestashop_snapshot());
        assertFalseValue($paid, 'OrderMapper must return false and fail safe to manual review when order ' . $missingField . ' is empty.');
        assertSameValue(9, $a->transitions[0]['id_order_state'], 'Order moved to manual review when ' . $missingField . ' is empty.');
        assertSameValue(1, count($a->notes), 'Manual review note recorded once when ' . $missingField . ' is empty.');
    }

    // 4. CallbackProcessor: paid_late fails if reverse verification fails (no note added).
    $lateStore = new InMemoryInvoiceStore();
    $lateStore->save(prestashop_snapshot(array('status' => 'expired')));
    $lateAdapter = new FakePrestaShopAdapter();
    $badReverseClient = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123', 'project_id' => 'prj_123', 'status' => 'awaiting_payment', 'is_test' => true,
            'order' => array('external_id' => 'ps_42_0', 'amount' => '100', 'currency' => 'USD'),
        )), array()),
    )));
    $lateBody = json_encode(prestashop_invoice_event('evt_late_forged', 'invoice.paid_late', 'expired'));
    $lateRes = (new CallbackProcessor($lateAdapter, $lateStore, new InMemoryEventStore(), static function () use ($badReverseClient) { return $badReverseClient; }))
        ->handle($lateBody, prestashop_signed_header('whsec_sandbox', $lateBody, 1709000000), prestashop_settings(), 1709000000);
    assertSameValue(400, $lateRes->statusCode(), 'Forged paid_late must fail reverse verification.');
    assertSameValue(0, count($lateAdapter->notes), 'Failed paid_late reverse-verify must not add order note.');

    // 5. CallbackProcessor: non-boolean is_test rejected; empty invoice_id rejected.
    $s5 = new InMemoryInvoiceStore();
    $s5->save(prestashop_snapshot());
    $a5 = new FakePrestaShopAdapter();
    $nonBoolBody = json_encode(prestashop_invoice_event('evt_str_test', 'invoice.paid', 'paid', array('data' => array('is_test' => 'true'))));
    $r5 = (new CallbackProcessor($a5, $s5, new InMemoryEventStore()))->handle($nonBoolBody, prestashop_signed_header('whsec_sandbox', $nonBoolBody, 1709000000), prestashop_settings(), 1709000000);
    assertSameValue(400, $r5->statusCode(), 'String is_test must be rejected.');

    $emptyInvBody = json_encode(prestashop_invoice_event('evt_no_inv', 'invoice.confirming', 'confirming', array('data' => array('invoice_id' => ''))));
    $r5b = (new CallbackProcessor($a5, $s5, new InMemoryEventStore()))->handle($emptyInvBody, prestashop_signed_header('whsec_sandbox', $emptyInvBody, 1709000000), prestashop_settings(), 1709000000);
    assertSameValue(400, $r5b->statusCode(), 'Empty invoice_id in event must be rejected.');

    // 6. Cross-mode webhook: UI mode is 'live' with NO live credentials, yet a sandbox webhook arrives and succeeds!
    Config::resetForTests();
    $sandboxOnlySettings = array(
        'PAYMOS_MODE' => 'live',
        'PAYMOS_SANDBOX_API_KEY' => 'pk_test_123',
        'PAYMOS_SANDBOX_API_SECRET' => 'sk_test_123',
        'PAYMOS_SANDBOX_PROJECT_ID' => 'prj_123',
        'PAYMOS_SANDBOX_WEBHOOK_SECRET' => 'whsec_sandbox',
    );
    $sCross = new InMemoryInvoiceStore();
    $sCross->save(prestashop_snapshot());
    $aCross = new FakePrestaShopAdapter();
    list($cCross) = prestashop_reverse_verify_client();
    $crossBody = json_encode(prestashop_invoice_event('evt_cross', 'invoice.paid', 'paid'));
    $rCross = (new CallbackProcessor($aCross, $sCross, new InMemoryEventStore(), static function () use ($cCross) { return $cCross; }))
        ->handle($crossBody, prestashop_signed_header('whsec_sandbox', $crossBody, 1709000000), $sandboxOnlySettings, 1709000000);
    assertSameValue(200, $rCross->statusCode(), 'Cross-mode sandbox webhook succeeds even when live mode has no credentials.');

    // 7. HTTP 409 for refund_payment_busy, 503 for transient API/network errors, 500 for DB errors, case-insensitive withdrawal.*.
    $sBusy = new InMemoryInvoiceStore();
    $sBusy->save(prestashop_snapshot());
    $paidBody = json_encode(prestashop_invoice_event('evt_transient', 'invoice.paid', 'paid'));
    $sig = prestashop_signed_header('whsec_sandbox', $paidBody, 1709000000);

    foreach (array(
        array(new UnavailableException(503, 'down'), 503),
        array(new ServerException(502, 'bad gateway'), 503),
        array(new RateLimitException(429, 'slow down'), 503),
        array(new RuntimeException('Paymos HTTP error: Connection timed out'), 503),
        array(new RuntimeException('refund_payment_busy'), 409),
        array(new PrestaShopDatabaseException('MySQL server has gone away'), 500),
    ) as $case) {
        list($ex, $expectedCode) = $case;
        $proc = new CallbackProcessor(new FakePrestaShopAdapter(), $sBusy, new InMemoryEventStore(), static function () use ($ex) {
            throw $ex;
        });
        $res = $proc->handle($paidBody, $sig, prestashop_settings(), 1709000000);
        assertSameValue($expectedCode, $res->statusCode(), get_class($ex) . ' (' . $ex->getMessage() . ') maps to HTTP ' . $expectedCode);
    }

    // Uppercase WITHDRAWAL.COMPLETED routes to refundAdapter.
    list($rfAdapter, $rfStore, $rfNative, $rfTransport) = prestashop_refund_fixture();
    $intent = $rfAdapter->request(42, 'overpayment', 'token-case-wd-00001');
    $wdBody = json_encode(array(
        'event_id' => 'evt_wd_upper',
        'event_type' => 'WITHDRAWAL.COMPLETED',
        'version' => 1,
        'occurred_at' => 1709000000,
        'data' => $rfTransport->wire['w_over'],
    ));
    $wdRes = (new CallbackProcessor(new FakePrestaShopAdapter(), new InMemoryInvoiceStore(), new InMemoryEventStore(), null, $rfAdapter))
        ->handle($wdBody, prestashop_signed_header('whsec_sandbox', $wdBody, 1709000000), prestashop_settings(), 1709000000);
    assertSameValue(200, $wdRes->statusCode(), 'Uppercase WITHDRAWAL.COMPLETED routes to refundAdapter cleanly.');

    // 8. Signature header extraction from HTTP_X_WEBHOOK_SIGNATURE, REDIRECT_HTTP_X_WEBHOOK_SIGNATURE, and getallheaders().
    assertSameValue('sig-direct', CallbackProcessor::extractSignatureHeader(array('HTTP_X_WEBHOOK_SIGNATURE' => 'sig-direct')), 'Extracts HTTP_X_WEBHOOK_SIGNATURE.');
    assertSameValue('sig-redirect', CallbackProcessor::extractSignatureHeader(array('REDIRECT_HTTP_X_WEBHOOK_SIGNATURE' => 'sig-redirect')), 'Extracts REDIRECT_HTTP_X_WEBHOOK_SIGNATURE.');
    assertSameValue('sig-header', CallbackProcessor::extractSignatureHeader(array(), array('X-Webhook-Signature' => 'sig-header')), 'Extracts from getallheaders() case-insensitively.');

    audit_reset_globals();
}

/** Bug #15: zh.php replaces zh-CN.php. */
function test_audit_15_chinese_translation_uses_zh_php()
{
    assertTrueValue(is_file(PAYMOS_PRESTASHOP_MODULE_DIR . 'translations/zh.php'), 'translations/zh.php must exist.');
    assertFalseValue(is_file(PAYMOS_PRESTASHOP_MODULE_DIR . 'translations/zh-CN.php'), 'Legacy translations/zh-CN.php must be removed.');
}

/** Bug #17: Corrupted/unreadable credentials and unconfigured active mode show warning, not green Connected. */
function test_audit_17_corrupted_credentials_warning_and_disconnect()
{
    audit_reset_globals();
    $module = audit_make_paymos_module();
    $renderStatus = new ReflectionMethod($module, 'renderConfigStatus');
    if (PHP_VERSION_ID < 80100) { $renderStatus->setAccessible(true); }

    // 1. Corrupted ciphertext -> NOT connected, warning shown.
    Configuration::updateValue('PAYMOS_MODE', 'sandbox', false, 1, 1);
    Configuration::updateValue('PAYMOS_CREDENTIALS_V1', 'corrupted-not-valid-gcm-payload', false, 1, 1);
    $renderStatus->invoke($module);
    $vars = $module->context->smarty->assigned;
    assertFalseValue($vars['paymos_is_connected'], 'Corrupted credentials must NOT report connected.');
    assertTrueValue($vars['paymos_has_stored_envelope'], 'Stored envelope flag allows Disconnect button to clear it.');
    assertContainsValue('could not be decrypted', $vars['paymos_connection_warning'], 'Corrupted credentials show decryption warning.');

    // 2. Valid sandbox credentials, but active mode switched to unconfigured live -> NOT connected, warning shown.
    Configuration::updateValue('PAYMOS_MODE', 'live', false, 1, 1);
    Configuration::updateValue('PAYMOS_CREDENTIALS_V1', audit_seal_credentials(array(
        'sandbox' => array('api_key' => 'pk_test_123', 'api_secret' => 'sk_test_123', 'project_id' => 'prj_123', 'webhook_secret' => 'whsec_123'),
    )), false, 1, 1);
    $renderStatus->invoke($module);
    $vars = $module->context->smarty->assigned;
    assertFalseValue($vars['paymos_is_connected'], 'Unconfigured active mode must NOT report connected.');
    assertContainsValue('not configured for the selected mode', $vars['paymos_connection_warning'], 'Unconfigured mode shows clear warning.');

    // 3. Switch mode back to sandbox -> connected!
    Configuration::updateValue('PAYMOS_MODE', 'sandbox', false, 1, 1);
    $renderStatus->invoke($module);
    $vars = $module->context->smarty->assigned;
    assertTrueValue($vars['paymos_is_connected'], 'Valid active mode reports connected.');
    assertSameValue('', $vars['paymos_connection_warning'], 'No warning when connected.');

    // 4. Config status template renders Disconnect button and error badge.
    $tpl = (string) file_get_contents(PAYMOS_PRESTASHOP_MODULE_DIR . 'views/templates/admin/config_status.tpl');
    assertContainsValue('paymosDisconnect', $tpl, 'config_status.tpl includes Disconnect action.');
    assertContainsValue('paymos_connection_warning', $tpl, 'config_status.tpl renders connection warning.');

    audit_reset_globals();
}

/** Bug #18: Uninstall drops all 4 refund tables when empty, cron/reconcile calls Migrations::install, HTTP 500 masks exceptions. */
function test_audit_18_uninstall_drops_all_refund_tables_cron_migrates_and_errors_masked()
{
    $db = new PrestaShopRefundTestDb();
    Migrations::uninstall($db);
    $drops = array_values(array_filter($db->queries, static function ($sql) { return strpos($sql, 'DROP TABLE') === 0; }));
    assertSameValue(6, count($drops), 'Uninstall with no refund history drops events, invoices, and all 4 refund tables.');
    $allDrops = implode("\n", $drops);
    foreach (array('paymos_webhook_event', 'paymos_invoice', 'paymos_refund_installation', 'paymos_refund_intent', 'paymos_refund_projection', 'paymos_refund_unbound') as $table) {
        assertContainsValue($table, $allDrops, 'Uninstall drops ' . $table . ' when no refund history exists.');
    }

    // BUG-1198: Non-empty invoice history preserves paymos_invoice and refund tables even with zero refund intents.
    $dbWithInvoice = new PrestaShopRefundTestDb();
    $dbWithInvoice->tables['invoice'] = array(array('paymos_invoice_id' => 'inv_paid_1'));
    Migrations::uninstall($dbWithInvoice);
    $dropsWithInvoice = array_values(array_filter($dbWithInvoice->queries, static function ($sql) { return strpos($sql, 'DROP TABLE') === 0; }));
    assertSameValue(1, count($dropsWithInvoice), 'Uninstall with non-empty invoice table drops only webhook events, preserving invoice bindings.');
    assertContainsValue('paymos_webhook_event', $dropsWithInvoice[0], 'Only webhook event dedup table is dropped.');

    $cronSource = (string) file_get_contents(PAYMOS_PRESTASHOP_MODULE_DIR . 'cron/reconcile.php');
    assertContainsValue('Migrations::install(', $cronSource, 'cron/reconcile.php ensures schema via Migrations::install().');
    assertFalseValue(strpos($cronSource, "echo 'Paymos reconcile failed: ' . \$e->getMessage()") !== false, 'cron/reconcile.php masks raw exception message in output.');

    $reconcileCtrlSource = (string) file_get_contents(PAYMOS_PRESTASHOP_MODULE_DIR . 'controllers/front/reconcile.php');
    assertFalseValue(strpos($reconcileCtrlSource, "respond(500, 'Paymos reconcile failed: ' . \$e->getMessage()") !== false, 'Front reconcile controller masks raw exception message in HTTP 500.');
}

/** Bug #19: Native full-refund eligibility pre-check detects discounts, wrapping, and split orders. */
function test_audit_19_refund_panel_checks_native_full_eligibility()
{
    audit_reset_globals();

    $db = new AuditNativeMappingDb();
    $db->mappings = array(prestashop_snapshot(array('status' => 'paid')));
    $native = new RefundNativePlatform(new RefundIntentStore($db));

    assertSameValue(null, $native->fullEligibilityReason(42), 'Clean paid order is eligible for full refund.');

    $db->discounts = '10.00';
    assertSameValue('discounts', $native->fullEligibilityReason(42), 'Discounted order reports discounts ineligibility.');

    $db->discounts = '0';
    $db->wrapping = '3.50';
    assertSameValue('wrapping', $native->fullEligibilityReason(42), 'Gift-wrapped order reports wrapping ineligibility.');

    $db->wrapping = '0';
    $db->siblings = array(array('id_order' => 42), array('id_order' => 43));
    assertSameValue('split_order', $native->fullEligibilityReason(42), 'Split order reference reports split_order ineligibility.');

    audit_reset_globals();
}

/** Bug #20: Addons Validator MIT headers, _PS_VERSION_ guards, index.php, and Smarty escaping. */
function test_audit_20_addons_validator_headers_guards_and_template_escaping()
{
    foreach (glob(PAYMOS_PRESTASHOP_MODULE_DIR . 'src/*.php') as $file) {
        if (basename($file) === 'index.php') { continue; }
        $content = (string) file_get_contents($file);
        assertContainsValue('@license', $content, basename($file) . ' has @license header.');
        assertContainsValue("if (!defined('_PS_VERSION_'))", $content, basename($file) . ' has _PS_VERSION_ guard.');
    }

    foreach (glob(PAYMOS_PRESTASHOP_MODULE_DIR . 'translations/*.php') as $file) {
        if (basename($file) === 'index.php') { continue; }
        $content = (string) file_get_contents($file);
        assertContainsValue('@license', $content, basename($file) . ' has @license header.');
        assertContainsValue("if (!defined('_PS_VERSION_'))", $content, basename($file) . ' has _PS_VERSION_ guard.');
    }

    assertContainsValue('@license', (string) file_get_contents(PAYMOS_PRESTASHOP_MODULE_DIR . 'config/index.php'), 'config/index.php has MIT header.');
    assertContainsValue('Location: ../', (string) file_get_contents(PAYMOS_PRESTASHOP_MODULE_DIR . 'config/index.php'), 'config/index.php redirects directory access.');
    assertTrueValue(is_file(PAYMOS_PRESTASHOP_MODULE_DIR . 'controllers/admin/index.php'), 'controllers/admin/index.php exists.');

    $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PAYMOS_PRESTASHOP_MODULE_DIR . 'views', FilesystemIterator::SKIP_DOTS));
    foreach ($iter as $tplFile) {
        if (!$tplFile->isFile() || $tplFile->getExtension() !== 'tpl') { continue; }
        $tpl = (string) file_get_contents($tplFile->getPathname());
        assertFalseValue(stripos($tpl, 'nofilter') !== false, $tplFile->getFilename() . ' avoids unescaped nofilter.');
    }
}

/** Bug #21: Zero-decimal / 3-decimal currency precision in GatewayCheckout and PrestaShopAdapter. */
function test_audit_21_currency_precision_zero_decimal_and_total_rounding()
{
    audit_reset_globals();

    $checkout = new GatewayCheckout(new InMemoryInvoiceStore(), new FakePrestaShopAdapter());
    $jpy = $checkout->buildInvoicePayload('prj_123', '1500', 'JPY', 'ps_1_0', '77', array(
        array('title' => 'Matcha Set', 'quantity' => 1, 'unit_amount' => 1500),
        array('title' => 'Teacup', 'quantity' => 2, 'unit_amount' => '750.000000'),
    ));
    assertSameValue('1500', $jpy['products'][0]['unit_amount'], 'JPY integer product omits .00.');
    assertSameValue('750', $jpy['products'][1]['unit_amount'], 'JPY 6-decimal string product omits .00.');

    $kwd = $checkout->buildInvoicePayload('prj_123', '10.500', 'KWD', 'ps_2_0', '77', array(
        array('title' => 'Spice', 'quantity' => 1, 'unit_amount' => 10.5),
    ));
    assertSameValue('10.500', $kwd['products'][0]['unit_amount'], 'KWD keeps 3 decimal places.');

    // PrestaShopAdapter::getOrder() normalizes total_paid to currency precision and exposes currency_precision.
    Currency::$map[1] = array('iso_code' => 'JPY', 'precision' => 0);
    $adapter = new PrestaShopAdapter(new AuditStrictPrestaShopDb());
    $orderData = $adapter->getOrder(42);
    assertSameValue('100', $orderData['total'], 'JPY order total normalized to 0 decimals.');
    assertSameValue(0, $orderData['currency_precision'], 'Order array exposes currency_precision.');

    audit_reset_globals();
}

/** Bug #22: Case-insensitive scheme/host normalization on source_url. */
function test_audit_22_source_url_is_case_insensitive()
{
    assertSameValue(
        Paymos::normalizeOriginUrl('https://shop.example.com/Store'),
        Paymos::normalizeOriginUrl('HTTPS://Shop.Example.COM:443/Store/'),
        'Scheme, host case, default :443 port, and trailing slash normalize identically.'
    );
    assertTrueValue(
        Paymos::normalizeOriginUrl('https://shop.example.com/Store') !== Paymos::normalizeOriginUrl('https://shop.example.com/store'),
        'Path case remains distinct.'
    );
    assertTrueValue(
        Paymos::normalizeOriginUrl('https://shop.example.com:8443') !== Paymos::normalizeOriginUrl('https://shop.example.com'),
        'Non-default port remains distinct.'
    );
}

/** Bug #23: the status page never shows an order to a visitor without its key. */
function test_audit_23_pending_page_opens_only_with_the_order_key()
{
    audit_reset_globals();
    $open = static function (array $query, $module = 'paymos', $paid = false) {
        Tools::$values = $query;
        Tools::$redirects = array();
        Order::$modulesById = array(42 => $module);
        Order::$paid = $paid;
        $page = new class extends PaymosPendingModuleFrontController {
            public $template = '';
            public function setTemplate($template) { $this->template = (string) $template; }
        };
        $page->module = audit_make_paymos_module();
        $page->context = $page->module->context;
        $page->initContent();

        return array('template' => $page->template, 'redirects' => Tools::$redirects, 'assigned' => $page->context->smarty->assigned);
    };

    foreach (array(
        'wrong key' => array(array('id_order' => '42', 'key' => 'order_secret_kez'), 'paymos'),
        'no key' => array(array('id_order' => '42'), 'paymos'),
        'no order' => array(array('key' => 'order_secret_key'), 'paymos'),
        'order of another payment module' => array(array('id_order' => '42', 'key' => 'order_secret_key'), 'ps_wirepayment'),
    ) as $case => list($query, $module)) {
        // Paid or not, the answer is the same: it does not reveal the state of somebody else's order.
        foreach (array(false, true) as $paid) {
            $result = $open($query, $module, $paid);
            assertSameValue(array('index.php?controller=history'), $result['redirects'], $case . ': the visitor is sent to their own orders.');
            assertSameValue(array(), $result['assigned'], $case . ': nothing about the order is shown.');
            assertSameValue('', $result['template'], $case . ': the page is not rendered.');
        }
    }

    $pending = $open(array('id_order' => '42', 'key' => 'order_secret_key'));
    assertSameValue(array(), $pending['redirects'], 'the buyer of an unpaid order stays on the page.');
    assertSameValue('module:paymos/views/templates/front/pending.tpl', $pending['template'], 'the buyer sees the status page.');
    assertSameValue('ORDERREF', $pending['assigned']['paymos_order_reference'], 'with their order.');

    $paid = $open(array('id_order' => '42', 'key' => 'order_secret_key'), 'paymos', true);
    assertSameValue(
        array('https://shop.example.test/order-confirmation?id_cart=24&id_module=10&id_order=42&key=order_secret_key'),
        $paid['redirects'],
        'a paid order goes to the confirmation page.'
    );

    audit_reset_globals();
}

/** Bug #24: an order note longer than PrestaShop's column is cut between characters, not inside one. */
function test_audit_24_long_order_note_stays_valid_utf8()
{
    audit_reset_globals();

    $adapter = new PrestaShopAdapter(new AuditStrictPrestaShopDb());
    $longUtf8 = str_repeat('Ж', 1700);
    $adapter->addOrderNote(42, $longUtf8);
    assertSameValue(1, count(Message::$saved), 'Order note saved.');
    if (function_exists('mb_strlen')) {
        assertSameValue(1600, mb_strlen(Message::$saved[0]->message, 'UTF-8'), 'UTF-8 note truncated cleanly at 1600 characters.');
        assertTrueValue(mb_check_encoding(Message::$saved[0]->message, 'UTF-8'), 'Truncated note remains valid UTF-8.');
    } else {
        assertSameValue(1600, strlen(Message::$saved[0]->message), 'Fallback substr truncates to 1600 bytes when ext-mbstring is absent.');
    }

    audit_reset_globals();
}
