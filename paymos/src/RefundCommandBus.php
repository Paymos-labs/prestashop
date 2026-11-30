<?php
/**
 * Symfony CommandBus decorator intercepting native refund/return commands for Paymos orders.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

declare(strict_types=1);

namespace PaymosPrestaShop;

use PrestaShop\PrestaShop\Core\CommandBus\CommandBusInterface;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\IssuePartialRefundCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\IssueReturnProductCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\IssueStandardRefundCommand;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class RefundCommandBus implements CommandBusInterface
{
    /** @var CommandBusInterface */
    private $inner;

    public function __construct(CommandBusInterface $inner)
    {
        $this->inner = $inner;
    }

    public function handle($command)
    {
        $isReturn = $command instanceof IssueReturnProductCommand;
        $isRefund = $isReturn
            || $command instanceof IssueStandardRefundCommand
            || $command instanceof IssuePartialRefundCommand;

        if ($isRefund && !RefundNativePlatform::ownsCommand($command)) {
            $rawOrderId = $command->getOrderId();
            $orderId = is_object($rawOrderId) && method_exists($rawOrderId, 'getValue')
                ? (int) $rawOrderId->getValue()
                : (int) $rawOrderId;
            $order = new \Order($orderId);
            if ($order->module === 'paymos') {
                $module = \Module::getInstanceByName('paymos');
                if (!$module || !$module->active) {
                    throw new RefundBlockedException('This order was paid through Paymos. Enable the Paymos module to refund it.');
                }
                if ($isReturn) {
                    throw new RefundBlockedException('This order was paid through Paymos. Use the Paymos refunds panel on this order to issue a full on-chain refund instead of native product returns.');
                }
                try {
                    $module->paymosNativeRefund($orderId, $command);
                } catch (RefundBlockedException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    throw new RefundBlockedException($this->humanizeRefundError($e->getMessage()), 0, $e);
                }
                // Native controllers must not report a synchronous financial success.
                throw new RefundBlockedException('Full refund requested through Paymos. PrestaShop creates the credit slip once the refund completes. Track its status in the Paymos refunds panel on this order.');
            }
        }
        return $this->inner->handle($command);
    }

    private function humanizeRefundError(string $code): string
    {
        switch ($code) {
            case 'refund_partial_or_changed_draft':
                return 'Paymos only supports full refunds from PrestaShop (no partial refunds, vouchers, discounts, or gift wrapping). For other refunds, use the Paymos Dashboard.';
            case 'refund_reconnect_required':
                return 'Paymos refunds require reconnecting the module in Paymos settings.';
            case 'refund_admin_forbidden':
                return 'You do not have permission to refund this Paymos order in the current shop context.';
            case 'refund_payment_unresolved_or_refunded':
            case 'refund_unbound_requires_review':
                return 'A Paymos refund for this order is already in progress, completed, or awaiting review. Check the Paymos refunds panel on this order.';
            case 'refund_native_payment_not_full':
                return 'This Paymos order is not eligible for a native full refund in PrestaShop. Issue the refund from the Paymos Dashboard.';
            default:
                return 'The Paymos refund request could not be started. Check the Paymos refunds panel on this order before trying again.';
        }
    }
}
