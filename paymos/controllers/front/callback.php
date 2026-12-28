<?php
/**
 * Paymos webhook callback controller.
 *
 * Reads the raw body + X-Webhook-Signature header, hands them to the SDK-backed
 * CallbackProcessor, and emits the resulting status with http_response_code().
 *
 * NEVER emit a raw "HTTP/1.1 …" status line — it is invalid under HTTP/2 and the
 * front controller / web server may discard it, returning 200 with junk. The
 * Paymos webhook worker would then treat a failed callback as delivered and
 * never retry.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class PaymosCallbackModuleFrontController extends ModuleFrontController
{
    /** @var bool */
    public $ssl = true;

    /** Webhook is server-to-server: no CSRF token, no maintenance gate, no auth. */
    public $auth = false;

    /** @var bool */
    public $maintenance = false;

    protected function displayMaintenancePage()
    {
        // Server-to-server webhook must bypass store maintenance mode.
    }

    protected function geolocationManagement($default_country)
    {
        // Server-to-server webhook must bypass country geolocation restrictions.
        return false;
    }

    public function initContent()
    {
        if (!$this->module || !$this->module->active) {
            $this->respond(503, 'Module is not active');
            return;
        }

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            $this->respond(405, 'Method Not Allowed', array('Allow: POST'));
            return;
        }

        $rawBody = file_get_contents('php://input');
        $signature = $this->signatureHeader();

        try {
            \PaymosPrestaShop\Migrations::install(new \PaymosPrestaShop\PrestaShopDb());

            $module = $this->module;
            $result = (new \PaymosPrestaShop\CallbackProcessor(
                new \PaymosPrestaShop\PrestaShopAdapter(),
                new \PaymosPrestaShop\InvoiceStore(new \PaymosPrestaShop\PrestaShopDb()),
                new \PaymosPrestaShop\EventStore(new \PaymosPrestaShop\PrestaShopDb()),
                null,
                \PaymosPrestaShop\RefundAdapter::forModule($module),
                static function ($idShop) use ($module) {
                    return $module->paymosSettings((int) $idShop);
                }
            ))->handle($rawBody === false ? '' : $rawBody, $signature, $module->paymosSettings());

            $this->respond($result->statusCode(), $result->body());
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('[Paymos] Callback fatal: ' . $e->getMessage(), 3, null, 'PaymosPrestaShop');
            $this->respond(500, 'Internal error');
        }
    }

    private function signatureHeader()
    {
        $headers = function_exists('getallheaders') ? getallheaders() : null;

        return \PaymosPrestaShop\CallbackProcessor::extractSignatureHeader(
            $_SERVER,
            is_array($headers) ? $headers : null
        );
    }

    /**
     * @param int               $statusCode
     * @param string            $body
     * @param array<int,string> $headers
     */
    protected function respond($statusCode, $body, array $headers = array())
    {
        http_response_code((int) $statusCode);
        foreach ($headers as $headerLine) {
            header($headerLine);
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo $body;
        exit;
    }
}
