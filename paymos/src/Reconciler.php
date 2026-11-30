<?php
/**
 * Scheduled reconciler for Paymos unpaid invoices and pending refunds.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

declare(strict_types=1);

namespace PaymosPrestaShop;

use Paymos\Client;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\StatusMapper;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Safety net for a webhook the server retried into a downed shop. Selects orders
 * still awaiting Paymos payment past a grace window, pulls each invoice from the
 * API using that order's shop-scoped credentials, and funnels the result through
 * the SAME OrderMapper (via CallbackProcessor::applyTrustedInvoice) so the
 * roll-back guard and AmountGuard still apply. Throttled (50 rows / 24h window)
 * and skips terminal orders.
 */
final class Reconciler
{
    /** @var InvoiceStoreInterface */
    private $store;

    /** @var PrestaShopAdapterInterface */
    private $prestashop;

    /** @var callable|null */
    private $clientFactory;

    /** @var RefundAdapter|null */
    private $refundAdapter;

    /** @var callable|null */
    private $settingsResolver;

    public function __construct(
        InvoiceStoreInterface $store,
        PrestaShopAdapterInterface $prestashop,
        ?callable $clientFactory = null,
        ?RefundAdapter $refundAdapter = null,
        ?callable $settingsResolver = null
    ) {
        $this->store = $store;
        $this->prestashop = $prestashop;
        $this->clientFactory = $clientFactory;
        $this->refundAdapter = $refundAdapter;
        $this->settingsResolver = $settingsResolver;
    }

    /**
     * @param array<string, string> $settings
     */
    public function run(array $settings, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $count = 0;

        foreach ($this->store->findUnpaidRecent(50, $now - 86400) as $row) {
            try {
                $rowSettings = $this->settingsForRow($row, $settings);
                if (InvoiceCreation::isPending($row)) {
                    $recover = function () use ($row, $rowSettings): array {
                        $fresh = $this->store->findByExternalOrderId((string) $row['external_order_id']);
                        if (!is_array($fresh)) {
                            throw new \RuntimeException('Paymos creation intent disappeared.');
                        }
                        return InvoiceCreation::recover(
                            $fresh,
                            $this->store,
                            $this->client((string) $fresh['environment'], $rowSettings),
                            function (): void {
                                if (method_exists($this->prestashop, 'assertOrderLockOwned')) {
                                    $this->prestashop->assertOrderLockOwned();
                                }
                            }
                        );
                    };
                    $row = method_exists($this->prestashop, 'withOrderLock')
                        ? $this->prestashop->withOrderLock((int) $row['id_order'], $recover)
                        : $recover();
                }

                $invoice = $this->client((string) $row['environment'], $rowSettings)
                    ->invoices()->get((string) $row['paymos_invoice_id']);

                if (!$this->snapshotMatches($row, $invoice)) {
                    $this->prestashop->log('Paymos reconcile skipped invoice snapshot mismatch.', array(
                        'invoice' => $invoice,
                        'row' => $row,
                    ));
                    continue;
                }

                // Invoices still in awaiting_client / created are valid and not
                // mismatched — simply skip them cleanly until state advances.
                $status = $this->field($invoice, array('status'));
                if (StatusMapper::invoiceAction('', $status) === StatusMapper::ACTION_IGNORE) {
                    continue;
                }

                $applied = (new CallbackProcessor($this->prestashop, $this->store, new InMemoryEventStore(), $this->clientFactory))
                    ->applyTrustedInvoice($invoice, $row, $now);
                if ($applied) {
                    $count++;
                }
            } catch (\Throwable $e) {
                $this->prestashop->log('Paymos reconcile failed.', array(
                    'error' => $e->getMessage(),
                    'row' => $row,
                ));
            }
        }

        return $count + ($this->refundAdapter === null ? 0 : $this->refundAdapter->run());
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $fallbackSettings
     * @return array<string, string>
     */
    private function settingsForRow(array $row, array $fallbackSettings)
    {
        if ($this->settingsResolver === null) {
            return $fallbackSettings;
        }

        $orderId = isset($row['id_order']) ? (int) $row['id_order'] : 0;
        if ($orderId <= 0) {
            return $fallbackSettings;
        }

        $order = $this->prestashop->getOrder($orderId);
        $idShop = isset($order['id_shop']) ? (int) $order['id_shop'] : 0;
        if ($idShop <= 0) {
            return $fallbackSettings;
        }

        $resolved = call_user_func($this->settingsResolver, $idShop);

        return is_array($resolved) ? $resolved : $fallbackSettings;
    }

    /**
     * Fail-closed verification that the API invoice strictly matches the stored
     * snapshot on invoice_id, project_id, external_order_id, amount, currency,
     * and strict boolean is_test environment.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $invoice
     */
    private function snapshotMatches(array $row, array $invoice): bool
    {
        $environment = isset($row['environment']) && is_string($row['environment']) ? trim($row['environment']) : '';
        if (!in_array($environment, array('sandbox', 'live'), true)) {
            return false;
        }
        if (!array_key_exists('is_test', $invoice) || !is_bool($invoice['is_test'])) {
            return false;
        }
        if ($invoice['is_test'] !== ($environment === 'sandbox')) {
            return false;
        }

        return $this->matches($row['paymos_invoice_id'] ?? '', $this->field($invoice, array('invoice_id')))
            && $this->matches($row['project_id'] ?? '', $this->field($invoice, array('project_id')))
            && $this->matches($row['external_order_id'] ?? '', $this->field($invoice, array('order', 'external_id')))
            && $this->amountMatches($row['amount'] ?? '', $this->field($invoice, array('order', 'amount')))
            && $this->matches(strtoupper((string) ($row['currency'] ?? '')), strtoupper($this->field($invoice, array('order', 'currency'))));
    }

    private function matches($expected, $actual): bool
    {
        $expected = trim((string) $expected);
        $actual = trim((string) $actual);

        return $expected !== '' && $actual !== '' && $expected === $actual;
    }

    /**
     * Fail-closed decimal-safe positive amount comparison. The server trims
     * trailing zeros on the wire ("100.00" -> "100").
     */
    private function amountMatches($expected, $actual): bool
    {
        $expectedNorm = AmountGuard::normalizeDecimal((string) $expected);
        $actualNorm = AmountGuard::normalizeDecimal((string) $actual);
        if ($expectedNorm === null || $expectedNorm === '0' || $expectedNorm[0] === '-') {
            return false;
        }
        if ($actualNorm === null || $actualNorm === '0' || $actualNorm[0] === '-') {
            return false;
        }

        return $expectedNorm === $actualNorm;
    }

    /**
     * @param array<string, string> $settings
     */
    private function client($environment, array $settings)
    {
        if ($this->clientFactory !== null) {
            return call_user_func($this->clientFactory, $environment, $settings);
        }

        return new Client(Config::fromSettingsForEnvironment($settings, $environment)->clientConfigForEnvironment($environment));
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string>   $path
     */
    private function field(array $payload, array $path): string
    {
        $current = $payload;
        foreach ($path as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return '';
            }
            $current = $current[$segment];
        }

        return is_scalar($current) ? (string) $current : '';
    }
}
