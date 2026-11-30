<?php
/**
 * Paymos reconcile controller — safety net for missed webhooks (HTTP entry).
 *
 * Selects orders still awaiting Paymos payment, pulls each invoice from the API
 * using that order's shop-scoped credentials, and funnels the result through
 * the same OrderMapper used by the webhook path. Throttled to 50 invoices per
 * 24h window.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class PaymosReconcileModuleFrontController extends ModuleFrontController
{
    /** @var bool */
    public $ssl = true;

    /** Server-to-server cron call: no customer auth, no maintenance gate. */
    public $auth = false;

    /** @var bool */
    public $maintenance = false;

    protected function displayMaintenancePage()
    {
        // Server-to-server reconcile cron must bypass store maintenance mode.
    }

    protected function geolocationManagement($default_country)
    {
        // Server-to-server reconcile cron must bypass country geolocation restrictions.
        return false;
    }

    public function initContent()
    {
        if (!$this->module || !$this->module->active) {
            $this->respond(404, 'Paymos module is not active.');
            return;
        }

        // Token gate: the HTTP entry must carry the module's secure token so it is
        // not publicly triggerable.
        // Tools::encrypt was an alias of hash, removed in PrestaShop 9.
        // Calling hash directly also preserves tokens issued by older shops.
        $expected = Tools::hash('paymos/reconcile');
        if (!hash_equals($expected, (string) Tools::getValue('token'))) {
            $this->respond(403, 'Forbidden');
            return;
        }

        try {
            \PaymosPrestaShop\Migrations::install(new \PaymosPrestaShop\PrestaShopDb());

            $module = $this->module;
            $count = (new \PaymosPrestaShop\Reconciler(
                new \PaymosPrestaShop\InvoiceStore(new \PaymosPrestaShop\PrestaShopDb()),
                new \PaymosPrestaShop\PrestaShopAdapter(),
                null,
                \PaymosPrestaShop\RefundAdapter::forModule($module),
                static function ($idShop) use ($module) {
                    return $module->paymosSettings((int) $idShop);
                }
            ))->run($module->paymosSettings());

            $this->respond(200, 'Paymos reconcile complete. Orders updated: ' . (int) $count . "\n");
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('[Paymos] Reconcile failed: ' . $e->getMessage(), 3, null, 'PaymosPrestaShop');
            $this->respond(500, "Paymos reconcile failed.\n");
        }
    }

    protected function respond($statusCode, $body)
    {
        http_response_code((int) $statusCode);
        header('Content-Type: text/plain; charset=utf-8');
        echo $body;
        exit;
    }
}
