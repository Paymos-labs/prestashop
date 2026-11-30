<?php
/**
 * Checkout flow: PrestaShop order -> Paymos hosted checkout invoice.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

declare(strict_types=1);

namespace PaymosPrestaShop;

use Paymos\Client;
use Paymos\Exception\NotFoundException;
use Paymos\Plugin\InvoicePresentation;
use Paymos\Plugin\InvoiceRenewal;
use Paymos\Plugin\InvoiceReplacement;
use Paymos\Plugin\InvoiceReplacementBlockedException;
use Paymos\Plugin\StatusMapper;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Flow A — checkout → Paymos invoice. Called from the `validation` front
 * controller AFTER PrestaShop has already created the order (so there is a stable
 * id_order to key on). Builds the Merchant API payload, creates the invoice via
 * the SDK, stores a snapshot, and returns the hosted-checkout payment_url to
 * redirect to.
 */
final class GatewayCheckout
{
    /** ISO-4217 currencies with zero fractional digits. */
    private const ZERO_DECIMAL_CURRENCIES = array(
        'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW',
        'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    );

    /** ISO-4217 currencies with three fractional digits. */
    private const THREE_DECIMAL_CURRENCIES = array(
        'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND',
    );

    /** @var InvoiceStoreInterface */
    private $store;

    /** @var PrestaShopAdapterInterface */
    private $prestashop;

    /** @var callable|null */
    private $clientFactory;

    public function __construct(InvoiceStoreInterface $store, PrestaShopAdapterInterface $prestashop, ?callable $clientFactory = null)
    {
        $this->store = $store;
        $this->prestashop = $prestashop;
        $this->clientFactory = $clientFactory;
    }

    /**
     * Build the Paymos create-invoice payload. Carries ONLY the fields
     * CreateInvoiceRequest accepts — no webhook_url / success_url / cancel_url /
     * metadata / lifetime.
     *
     * @param array<int, mixed>|null $products
     * @param int|null               $precision Currency decimal precision; derived from ISO code when omitted.
     * @return array<string, mixed>
     */
    public function buildInvoicePayload($projectId, $amount, $currency, $externalOrderId, $clientId = '', ?array $products = null, $precision = null)
    {
        $currencyUpper = strtoupper((string) $currency);
        $resolvedPrecision = $precision !== null
            ? max(0, (int) $precision)
            : self::currencyPrecision($currencyUpper);

        $payload = array(
            'project_id' => (string) $projectId,
            'amount' => (string) $amount,
            'currency' => $currencyUpper,
            'external_order_id' => (string) $externalOrderId,
        );

        $clientId = trim((string) $clientId);
        if ($clientId !== '' && $clientId !== '0') {
            $payload['client_id'] = $clientId;
        }

        if ($products !== null) {
            $normalized = $this->normalizeProducts($products, $resolvedPrecision);
            if ($normalized !== null) {
                $payload['products'] = $normalized;
            }
        }

        return $payload;
    }

    /**
     * @param string $currency
     */
    public static function currencyPrecision($currency): int
    {
        $code = strtoupper(trim((string) $currency));
        if (in_array($code, self::ZERO_DECIMAL_CURRENCIES, true)) {
            return 0;
        }
        if (in_array($code, self::THREE_DECIMAL_CURRENCIES, true)) {
            return 3;
        }

        return 2;
    }

    /**
     * @param array<int, mixed> $items
     * @return array<int, array<string, mixed>>|null
     */
    private function normalizeProducts(array $items, int $precision = 2): ?array
    {
        if (count($items) === 0) {
            return null;
        }

        $candidates = array();
        foreach ($items as $item) {
            if (!is_array($item)) {
                return null;
            }
            if (isset($item['type']) && is_string($item['type'])
                && in_array(strtolower(trim($item['type'])), array('shipping', 'discount', 'tax', 'fee', 'coupon', 'surcharge', 'note'), true)) {
                continue;
            }

            $title = array_key_exists('title', $item)
                ? $item['title']
                : (array_key_exists('product_name', $item)
                    ? $item['product_name']
                    : (array_key_exists('name', $item) ? $item['name'] : null));
            $quantity = array_key_exists('quantity', $item)
                ? $item['quantity']
                : (array_key_exists('product_quantity', $item) ? $item['product_quantity'] : null);

            if (array_key_exists('unit_amount', $item)) {
                $rawUnitAmount = $item['unit_amount'];
            } elseif (array_key_exists('unit_price_tax_incl', $item)) {
                $rawUnitAmount = $item['unit_price_tax_incl'];
            } elseif (array_key_exists('unit_price_tax_excl', $item)) {
                $rawUnitAmount = $item['unit_price_tax_excl'];
            } elseif (array_key_exists('product_price', $item)) {
                $rawUnitAmount = $item['product_price'];
            } else {
                $rawUnitAmount = null;
            }

            $candidates[] = array(
                'title' => is_string($title) ? $title : null,
                'description' => isset($item['description']) && is_string($item['description']) ? $item['description'] : null,
                'quantity' => $quantity,
                'unit_amount' => PrestaShopAdapter::formatUnitAmount($rawUnitAmount, $precision),
            );
        }

        return InvoicePresentation::normalizeProducts($candidates);
    }

    /**
     * @param array<string, string> $settings
     * @return array<string, string>
     */
    public function start($orderId, array $settings)
    {
        if (method_exists($this->prestashop, 'withOrderLock')) {
            return $this->prestashop->withOrderLock($orderId, function () use ($orderId, $settings) {
                return $this->startOwned($orderId, $settings);
            });
        }
        return $this->startOwned($orderId, $settings);
    }

    private function startOwned($orderId, array $settings)
    {
        $config = Config::fromSettings($settings);
        $order = $this->prestashop->getOrder($orderId);
        if (count($order) === 0) {
            throw new \RuntimeException('PrestaShop order was not found.');
        }
        if ($this->prestashop->orderHasBeenPaid($orderId)) {
            throw new \RuntimeException('PrestaShop order is already paid.');
        }

        $amount = $this->amount($this->field($order, 'total'));
        $currency = strtoupper($this->field($order, 'currency'));
        $precision = isset($order['currency_precision']) && is_numeric($order['currency_precision'])
            ? max(0, (int) $order['currency_precision'])
            : self::currencyPrecision($currency);
        $cartId = (int) $this->field($order, 'id_cart');
        $existing = $this->store->findByOrderId($orderId);
        if (is_array($existing) && InvoiceCreation::isPending($existing)) {
            $existing = InvoiceCreation::recover($existing, $this->store,
                $this->client($config, (string) $existing['environment']), function (): void {
                    if (method_exists($this->prestashop, 'assertOrderLockOwned')) { $this->prestashop->assertOrderLockOwned(); }
                });
        }

        if (is_array($existing) && $this->snapshotMatches($existing, $amount, $currency, $config)
            && $this->keepsExistingInvoice($existing, $config)) {
            return array(
                'invoice_id' => (string) $existing['paymos_invoice_id'],
                'payment_url' => (string) $existing['payment_url'],
                'reused' => '1',
            );
        }

        if (is_array($existing)) {
            $this->closeBeforeReplacing($orderId, $existing, $config);
        }

        $renewCount = is_array($existing) && isset($existing['renew_count']) ? ((int) $existing['renew_count'] + 1) : 0;
        $externalOrderId = 'ps_' . (int) $orderId . '_' . $renewCount;
        $orderProducts = isset($order['products']) && is_array($order['products']) ? $order['products'] : null;
        $payload = $this->buildInvoicePayload(
            $config->projectId(),
            $amount,
            $currency,
            $externalOrderId,
            $this->clientId($order),
            $orderProducts,
            $precision
        );
        $intent = InvoiceCreation::pending(array(
            'id_order' => (int) $orderId,
            'id_cart' => $cartId,
            'external_order_id' => $externalOrderId,
            'environment' => $config->environment(),
            'project_id' => $config->projectId(),
            'amount' => $amount,
            'currency' => $currency,
            'renew_count' => $renewCount,
        ), $payload);
        $this->store->save($intent);
        $created = InvoiceCreation::recover($intent, $this->store, $this->client($config), function (): void {
            if (method_exists($this->prestashop, 'assertOrderLockOwned')) { $this->prestashop->assertOrderLockOwned(); }
        }, $payload);

        return array(
            'invoice_id' => (string) $created['paymos_invoice_id'],
            'payment_url' => (string) $created['payment_url'],
            'reused' => '0',
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function snapshotMatches(array $row, $amount, $currency, Config $config)
    {
        return \Paymos\Plugin\AmountGuard::normalizeDecimal((string) $row['amount']) === $amount
            && strtoupper((string) $row['currency']) === strtoupper((string) $currency)
            && (string) $row['project_id'] === $config->projectId()
            && (string) $row['environment'] === $config->environment()
            && trim((string) $row['payment_url']) !== '';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function keepsExistingInvoice(array $row, Config $config)
    {
        if (InvoiceRenewal::isRequired($row)) {
            return false;
        }
        if (StatusMapper::isFinalStatus(isset($row['status']) ? (string) $row['status'] : '')) {
            return true;
        }

        try {
            $invoice = $this->client($config)->invoices()->get((string) $row['paymos_invoice_id']);
            if (method_exists($this->prestashop, 'assertOrderLockOwned')) {
                $this->prestashop->assertOrderLockOwned();
            }
        } catch (NotFoundException $e) {
            return false;
        } catch (\Exception $e) {
            return true;
        }

        if (!InvoiceRenewal::isRequired($invoice)) {
            return true;
        }

        $status = $this->responseField($invoice, array('status'));
        if ($status !== '') {
            $this->store->updateStatus((string) $row['paymos_invoice_id'], $status);
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function closeBeforeReplacing($orderId, array $row, Config $config)
    {
        $environment = (string) $row['environment'];
        $recorded = isset($row['status']) ? (string) $row['status'] : '';
        $result = (new InvoiceReplacement(function () use ($config, $environment) {
            return $this->client($config, $environment);
        }))->close((string) $row['paymos_invoice_id'], $recorded);

        if (method_exists($this->prestashop, 'assertOrderLockOwned')) {
            $this->prestashop->assertOrderLockOwned();
        }

        if ($result->isClosed()) {
            if ($result->status() !== '' && $result->status() !== $recorded) {
                $this->store->updateStatus((string) $row['paymos_invoice_id'], $result->status());
            }

            return;
        }

        $this->prestashop->setOrderState((int) $orderId, $this->prestashop->orderStateId('manual_review'));
        $this->prestashop->addOrderNote((int) $orderId, 'Paymos payment needs manual review. ' . $result->summary());

        throw new InvoiceReplacementBlockedException($result);
    }

    /**
     * @param string|null $environment The environment the invoice lives in; the selected mode by default.
     */
    private function client(Config $config, $environment = null)
    {
        if ($this->clientFactory !== null) {
            return call_user_func($this->clientFactory, $config, $environment);
        }

        return new Client($environment === null
            ? $config->clientConfig()
            : $config->clientConfigForEnvironment($environment));
    }

    private function amount($amount)
    {
        $normalized = \Paymos\Plugin\AmountGuard::normalizeDecimal((string) $amount);
        if ($normalized === null || $normalized === '0' || $normalized[0] === '-') {
            throw new \RuntimeException('PrestaShop order amount must be a positive decimal.');
        }
        return $normalized;
    }

    /**
     * @param array<string, mixed> $order
     */
    private function clientId(array $order)
    {
        $customerId = $this->field($order, 'id_customer');

        return $customerId !== '' && $customerId !== '0' ? $customerId : '';
    }

    /**
     * @param array<string, mixed> $source
     */
    private function field(array $source, $key)
    {
        return isset($source[$key]) && is_scalar($source[$key]) ? trim((string) $source[$key]) : '';
    }

    /**
     * @param array<string, mixed> $source
     * @param array<int, string> $path
     */
    private function responseField(array $source, array $path)
    {
        $current = $source;
        foreach ($path as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return '';
            }
            $current = $current[$segment];
        }

        return is_scalar($current) ? (string) $current : '';
    }
}
