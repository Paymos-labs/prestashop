<?php
/**
 * Paymos checkout → invoice controller.
 *
 * Creates the PrestaShop order in the "Awaiting Paymos payment" state (so a
 * stable id_order exists to key the invoice on), mints a Paymos invoice via the
 * SDK, stores the snapshot, then redirects the buyer to the Paymos hosted
 * checkout. Nothing is marked paid here — only the verified webhook transitions
 * the order.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class PaymosValidationModuleFrontController extends ModuleFrontController
{
    /** @var bool */
    public $ssl = true;

    public function postProcess()
    {
        $cart = $this->context->cart;

        if (
            !is_object($cart)
            || (int) $cart->id <= 0
            || $cart->id_customer == 0
            || $cart->id_address_delivery == 0
            || $cart->id_address_invoice == 0
            || !$this->module->active
        ) {
            Tools::redirect('index.php?controller=order&step=1');
            return;
        }

        if (!$this->paymentIsAvailable()) {
            Tools::redirect('index.php?controller=order&step=1');
            return;
        }

        if (method_exists($this->module, 'hasValidActiveCredentials') && !$this->module->hasValidActiveCredentials()) {
            PrestaShopLogger::addLog('[Paymos] Refused checkout because active mode credentials are missing or invalid.', 3, null, 'PaymosPrestaShop');
            Tools::redirect('index.php?controller=order&step=1');
            return;
        }

        if (method_exists($this->module, 'isSplitCart') && $this->module->isSplitCart($cart)) {
            PrestaShopLogger::addLog('[Paymos] Refused split multi-package cart ' . (int) $cart->id . '.', 2, null, 'PaymosPrestaShop');
            Tools::redirect('index.php?controller=order&step=1');
            return;
        }

        $customer = new Customer((int) $cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            Tools::redirect('index.php?controller=order&step=1');
            return;
        }

        $adapter = new \PaymosPrestaShop\PrestaShopAdapter();
        $currency = $this->context->currency;

        try {
            $creation = $adapter->withCartLock((int) $cart->id, function () use ($cart, $customer, $currency) {
                // Reuse the customer's existing Paymos order and run the same protected
                // recovery/renewal path; never create a second native order for the cart.
                if ($cart->orderExists()) {
                    $existingId = (int) Order::getIdByCartId((int) $cart->id);
                    $existingOrder = new Order($existingId);
                    if (!Validate::isLoadedObject($existingOrder)
                        || $existingOrder->module !== $this->module->name
                        || (int) $existingOrder->id_customer !== (int) $customer->id
                        || (string) $customer->secure_key === ''
                        || !hash_equals((string) $existingOrder->secure_key, (string) $customer->secure_key)) {
                        return array('outcome' => 'history', 'order_id' => 0);
                    }
                    if ($existingOrder->hasBeenPaid()) {
                        return array('outcome' => 'paid', 'order_id' => $existingId);
                    }
                    return array('outcome' => 'ok', 'order_id' => $existingId);
                }

                $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
                if ($total <= 0.0) {
                    PrestaShopLogger::addLog('[Paymos] Refused zero or negative cart total for cart ' . (int) $cart->id . '.', 2, null, 'PaymosPrestaShop');
                    return array('outcome' => 'order_step_1', 'order_id' => 0);
                }

                $pendingStateId = method_exists($this->module, 'pendingOrderStateId')
                    ? (int) $this->module->pendingOrderStateId()
                    : (int) Configuration::get('PAYMOS_OS_PENDING');
                if ($pendingStateId <= 0) {
                    PrestaShopLogger::addLog('[Paymos] PAYMOS_OS_PENDING is not configured.', 3, null, 'PaymosPrestaShop');
                    return array('outcome' => 'order_step_1', 'order_id' => 0);
                }

                // Create the order up front in the awaiting state. Paid amount is set from
                // the verified webhook later, never from the cart at this point.
                $this->module->validateOrder(
                    (int) $cart->id,
                    $pendingStateId,
                    $total,
                    $this->module->displayName,
                    null,
                    array(),
                    (int) $currency->id,
                    false,
                    $customer->secure_key
                );

                $createdOrderId = (int) $this->module->currentOrder;
                if ($createdOrderId <= 0) {
                    return array('outcome' => 'creation_failed', 'order_id' => 0);
                }

                // Guard against multi-carrier split orders created despite pre-check:
                // never invoice only the last sub-order of a split reference.
                $createdOrder = new Order($createdOrderId);
                if (Validate::isLoadedObject($createdOrder) && method_exists('Order', 'getByReference')) {
                    $byReference = Order::getByReference($createdOrder->reference);
                    $refCount = is_object($byReference) && method_exists($byReference, 'count')
                        ? (int) $byReference->count()
                        : (is_array($byReference) ? count($byReference) : 1);
                    if ($refCount !== 1) {
                        PrestaShopLogger::addLog(
                            '[Paymos] Split multi-order reference detected (' . $createdOrder->reference . ', count=' . $refCount . '). Refusing partial invoicing.',
                            3,
                            null,
                            'PaymosPrestaShop'
                        );
                        return array('outcome' => 'split_order', 'order_id' => $createdOrderId);
                    }
                }

                return array('outcome' => 'ok', 'order_id' => $createdOrderId);
            });
        } catch (\Paymos\Exception\EventInProgressException $e) {
            PrestaShopLogger::addLog('[Paymos] Concurrent checkout lock busy for cart ' . (int) $cart->id . '.', 2, null, 'PaymosPrestaShop');
            Tools::redirect('index.php?controller=order&step=1');
            return;
        }

        $outcome = isset($creation['outcome']) ? (string) $creation['outcome'] : 'creation_failed';
        $orderId = isset($creation['order_id']) ? (int) $creation['order_id'] : 0;

        if ($outcome === 'history') {
            Tools::redirect('index.php?controller=history');
            return;
        }
        if ($outcome === 'paid') {
            $this->redirectToPending($orderId, $cart, $customer);
            return;
        }
        if ($outcome === 'order_step_1') {
            Tools::redirect('index.php?controller=order&step=1');
            return;
        }
        if ($outcome === 'creation_failed' || $orderId <= 0) {
            $this->failOrderCreation();
            return;
        }
        if ($outcome === 'split_order') {
            $this->failStrandedOrder($orderId, $cart, $customer);
            return;
        }

        try {
            \PaymosPrestaShop\Migrations::install(new \PaymosPrestaShop\PrestaShopDb());

            $result = (new \PaymosPrestaShop\GatewayCheckout(
                new \PaymosPrestaShop\InvoiceStore(new \PaymosPrestaShop\PrestaShopDb()),
                $adapter
            ))->start($orderId, $this->module->paymosSettings());
        } catch (\Paymos\Plugin\InvoiceReplacementBlockedException $e) {
            // The order's previous Paymos invoice is still payable (or could not
            // be proven closed), so no second invoice was cut and the order is
            // already in the manual-review state. Failing it here would hide a
            // payment that may still arrive on the old invoice.
            PrestaShopLogger::addLog('[Paymos] ' . $e->result()->summary(), 2, null, 'PaymosPrestaShop');
            // Say so explicitly: the manual-review state alone is also what a
            // post-payment amount mismatch leaves behind (BUG-190).
            $this->redirectToPending($orderId, $cart, $customer, true);

            return;
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('[Paymos] Checkout failed: ' . $e->getMessage(), 3, null, 'PaymosPrestaShop');
            $this->failStrandedOrder($orderId, $cart, $customer);

            return;
        }

        if (empty($result['payment_url'])) {
            PrestaShopLogger::addLog('[Paymos] Checkout produced no payment URL for order ' . (int) $orderId . '.', 3, null, 'PaymosPrestaShop');
            $this->failStrandedOrder($orderId, $cart, $customer);

            return;
        }

        Tools::redirect($result['payment_url']);
    }

    /**
     * Invoice creation failed AFTER the order was already created in the awaiting
     * state. Keep the order pending (never overwrite an authoritative payment
     * state) and pass the explicit failed flag so pending.php renders VIEW_FAILED
     * instead of falsely claiming the payment is confirming on-chain.
     */
    private function failStrandedOrder($orderId, $cart, $customer)
    {
        $this->redirectToPending($orderId, $cart, $customer, false, \PaymosPrestaShop\PendingPage::VIEW_FAILED);
    }

    /**
     * @param bool   $replacementBlocked The invoice replacement was blocked: the
     *                                   page asks the buyer to contact the store
     *                                   and offers no payment link.
     * @param string $viewHint           Optional explicit view hint (e.g. PendingPage::VIEW_FAILED).
     */
    private function redirectToPending($orderId, $cart, $customer, $replacementBlocked = false, $viewHint = '')
    {
        $params = array(
            'id_order' => (int) $orderId,
            'id_cart' => (int) $cart->id,
            'key' => $customer->secure_key,
        );
        if ($replacementBlocked) {
            $params[\PaymosPrestaShop\PendingPage::REVIEW_PARAM] = '1';
        } elseif ($viewHint === \PaymosPrestaShop\PendingPage::VIEW_FAILED) {
            $params[\PaymosPrestaShop\PendingPage::FAILED_PARAM] = '1';
        }

        Tools::redirect($this->context->link->getModuleLink(
            $this->module->name,
            'pending',
            $params,
            true
        ));
    }

    private function paymentIsAvailable()
    {
        foreach (Module::getPaymentModules() as $module) {
            if ($module['name'] === $this->module->name) {
                return true;
            }
        }

        return false;
    }

    private function failOrderCreation()
    {
        PrestaShopLogger::addLog('[Paymos] validateOrder did not produce an order id.', 3, null, 'PaymosPrestaShop');
        Tools::redirect('index.php?controller=order&step=1');
    }
}
