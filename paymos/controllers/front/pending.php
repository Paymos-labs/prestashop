<?php
/**
 * Paymos status page for the buyer.
 *
 * Reached when checkout could not hand off to the Paymos hosted checkout (the
 * invoice could not be created), when a buyer returns while the webhook is in
 * flight, or when a blocked invoice replacement put the order under review
 * (BUG-190). This page is read-only: it NEVER calls validateOrder() and never
 * transitions the order — that is the callback's job.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class PaymosPendingModuleFrontController extends ModuleFrontController
{
    /** @var bool */
    public $ssl = true;

    public function initContent()
    {
        parent::initContent();

        $orderId = (int) Tools::getValue('id_order');
        $key = (string) Tools::getValue('key');
        $order = new Order($orderId);

        if (
            !Validate::isLoadedObject($order)
            || $order->module !== $this->module->name
            || $key === ''
            || (string) $order->secure_key === ''
            || !hash_equals((string) $order->secure_key, $key)
        ) {
            Tools::redirect('index.php?controller=history');
            return;
        }

        // If the webhook already landed and marked the order paid, send the buyer
        // straight to the normal confirmation page.
        if ($order->hasBeenPaid()) {
            $customer = new Customer((int) $order->id_customer);
            Tools::redirect($this->context->link->getPageLink(
                'order-confirmation',
                true,
                isset($order->id_lang) ? (int) $order->id_lang : null,
                array(
                    'id_cart' => (int) $order->id_cart,
                    'id_module' => (int) $this->module->id,
                    'id_order' => (int) $order->id,
                    'key' => (string) $customer->secure_key,
                )
            ));
            return;
        }

        $invoice = null;
        try {
            $invoice = (new \PaymosPrestaShop\InvoiceStore(new \PaymosPrestaShop\PrestaShopDb()))
                ->findByOrderId($orderId);
        } catch (\Throwable $e) {
            // Never let a lookup error break the status page — just omit the link.
            $invoice = null;
        }

        $manualReviewStateId = method_exists('Configuration', 'getGlobalValue')
            ? (int) Configuration::getGlobalValue('PAYMOS_OS_MANUAL_REVIEW')
            : 0;
        if ($manualReviewStateId <= 0) {
            $manualReviewStateId = (int) Configuration::get('PAYMOS_OS_MANUAL_REVIEW');
        }

        $page = \PaymosPrestaShop\PendingPage::decide(
            (int) $order->getCurrentState(),
            (int) Configuration::get('PS_OS_ERROR'),
            $manualReviewStateId,
            (string) Tools::getValue(\PaymosPrestaShop\PendingPage::REVIEW_PARAM) === '1',
            is_array($invoice) ? $invoice : null,
            (string) Tools::getValue(\PaymosPrestaShop\PendingPage::FAILED_PARAM) === '1'
        );

        $this->context->smarty->assign(array(
            'paymos_failed' => $page['view'] === \PaymosPrestaShop\PendingPage::VIEW_FAILED,
            'paymos_review' => $page['view'] === \PaymosPrestaShop\PendingPage::VIEW_REVIEW,
            'paymos_order_reference' => $order->reference,
            'paymos_history_url' => $this->context->link->getPageLink('history'),
            'paymos_resume_url' => $page['resume_url'],
        ));

        $this->setTemplate('module:paymos/views/templates/front/pending.tpl');
    }
}
