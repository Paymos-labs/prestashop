<?php
/**
 * Dedicated Back Office controller for Paymos order refunds.
 *
 * Allows employees with AdminOrders edit permission (e.g. Order Managers) to
 * initiate Paymos refunds from the Order view page without requiring
 * AdminModules configuration permission, and avoids broken PrestaShop 9
 * AdminController::$currentIndex URLs.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class AdminPaymosRefundController extends ModuleAdminController
{
    /** @var bool */
    public $bootstrap = true;

    public function init()
    {
        parent::init();

        $employee = isset($this->context->employee) ? $this->context->employee : null;
        if ($employee && method_exists($employee, 'isLoggedBack') && $employee->isLoggedBack()) {
            $this->tabAccess = Profile::getProfileAccess(
                (int) $employee->id_profile,
                (int) Tab::getIdFromClassName('AdminOrders')
            );
        }
    }

    public function viewAccess($disable = false)
    {
        if ($disable) {
            return true;
        }

        $employee = isset($this->context->employee) ? $this->context->employee : null;
        if (!$employee || !method_exists($employee, 'isLoggedBack') || !$employee->isLoggedBack()) {
            return false;
        }

        $access = Profile::getProfileAccess(
            (int) $employee->id_profile,
            (int) Tab::getIdFromClassName('AdminOrders')
        );

        return !empty($access['edit']) || !empty($access['view']);
    }

    /**
     * Validate RBAC, POST, CSRF, shop isolation, and mode-only contract, then
     * execute the refund request.
     *
     * @param callable|null $refundExecutor Optional seam for unit tests.
     * @return array<string, mixed>
     */
    public function handleRefundSubmission(?callable $refundExecutor = null)
    {
        $orderId = (int) Tools::getValue('paymos_order_id');
        try {
            if (!$this->module || !$this->module->active) {
                throw new \RuntimeException('refund_admin_forbidden');
            }

            $this->module->assertRefundPermission($orderId, 'AdminPaymosRefund');

            foreach (array('amount', 'currency', 'network', 'address', 'destination_address', 'parts') as $field) {
                if (Tools::getValue($field) !== false) {
                    throw new \RuntimeException('refund_mode_only');
                }
            }

            $mode = (string) Tools::getValue('paymos_refund_mode');
            $token = (string) Tools::getValue('paymos_refund_token');

            if ($refundExecutor !== null) {
                $intent = call_user_func($refundExecutor, $orderId, $mode, $token);
            } else {
                $intent = \PaymosPrestaShop\RefundAdapter::forModule($this->module)->request($orderId, $mode, $token);
            }

            $cashState = is_object($intent) && method_exists($intent, 'cashState') ? (string) $intent->cashState() : 'unknown';

            return array(
                'ok' => true,
                'status_code' => 200,
                'order_id' => $orderId,
                'cash_state' => $cashState,
            );
        } catch (\Throwable $exception) {
            if (class_exists('PrestaShopLogger')) {
                PrestaShopLogger::addLog('[Paymos] Refund request failed: ' . $exception->getMessage(), 3, null, 'PaymosPrestaShop');
            }

            return array(
                'ok' => false,
                'status_code' => $exception->getMessage() === 'refund_admin_forbidden' ? 403 : 400,
                'order_id' => $orderId,
                'error_code' => $exception->getMessage(),
            );
        }
    }

    public function postProcess()
    {
        if (!Tools::isSubmit('paymosRefund')) {
            if (isset($this->context->link) && method_exists($this->context->link, 'getAdminLink')) {
                Tools::redirectAdmin($this->context->link->getAdminLink('AdminOrders', true));
            }
            return;
        }

        $outcome = $this->handleRefundSubmission();
        if (!empty($outcome['status_code']) && (int) $outcome['status_code'] === 403) {
            http_response_code(403);
            $this->errors[] = $this->module
                ? $this->module->l('You do not have permission to refund this Paymos order.')
                : 'Forbidden';
            return;
        }

        $orderId = (int) $outcome['order_id'];
        $statusParam = !empty($outcome['ok']) ? 'ok' : 'error';
        $extra = array(
            'paymos_refund_status' => $statusParam,
        );
        if (!empty($outcome['cash_state'])) {
            $extra['paymos_refund_state'] = (string) $outcome['cash_state'];
        }

        $returnTo = (string) Tools::getValue('paymos_return_to');
        if ($returnTo === 'module' && $this->module && method_exists($this->module, 'canConfigure') && $this->module->canConfigure()) {
            $url = $this->context->link->getAdminLink(
                'AdminModules',
                true,
                array(),
                array_merge(array('configure' => $this->module->name, 'paymos_order_id' => $orderId), $extra)
            );
            Tools::redirectAdmin($url);
            return;
        }

        $url = $this->context->link->getAdminLink(
            'AdminOrders',
            true,
            array('orderId' => $orderId),
            array_merge(array('id_order' => $orderId, 'vieworder' => 1), $extra)
        );
        Tools::redirectAdmin($url);
    }
}
