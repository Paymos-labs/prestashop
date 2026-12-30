<?php
/**
 * Webhook callback processor for Paymos invoice and refund events.
 *
 * @author    Paymos
 * @copyright Paymos
 * @license   https://opensource.org/licenses/MIT MIT License
 */

declare(strict_types=1);

namespace PaymosPrestaShop;

use Paymos\Client;
use Paymos\Exception\ApiException;
use Paymos\Exception\DuplicateEventException;
use Paymos\Exception\EventInProgressException;
use Paymos\Exception\RateLimitException;
use Paymos\Exception\ServerException;
use Paymos\Exception\SignatureMismatchException;
use Paymos\Exception\TimestampSkewException;
use Paymos\Exception\UnavailableException;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\InvoiceReverseVerifier;
use Paymos\Plugin\StatusMapper;
use Paymos\Webhook\EventStoreInterface;
use Paymos\Webhook\MultiEnvironmentWebhookVerifier;
use Paymos\Webhook\WebhookEvent;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Flow B — verified webhook → order update. Processing order:
 *   1. MultiEnvironmentWebhookVerifier::process — verify HMAC across all
 *      configured environment secrets, reject a multi-environment match, and
 *      dedup in one call (without requiring the *other* UI mode to be configured).
 *   2. Route withdrawal.* refund events or ignore other non-invoice events.
 *   3. Assert payload environment (strict boolean is_test ↔ matched environment).
 *   4. Resolve the order by stored external_order_id; assert non-empty matching
 *      environment/project/external_order/invoice ids.
 *   5. Reverse-verify TERMINAL and PAID_LATE events (passing environment and
 *      invoice_id to InvoiceReverseVerifier::verify).
 *   6. OrderMapper mutates the order (action map + roll-back guard + AmountGuard).
 *   7. Transactional dedup: commit() only after the order mutation succeeds;
 *      release() on failure so the server retries.
 */
final class CallbackProcessor
{
    /** @var PrestaShopAdapterInterface */
    private $prestashop;

    /** @var InvoiceStoreInterface */
    private $invoiceStore;

    /** @var EventStoreInterface */
    private $eventStore;

    /** @var callable|null */
    private $clientFactory;

    /** @var RefundAdapter|null */
    private $refundAdapter;

    /** @var callable|null */
    private $settingsResolver;

    public function __construct(
        PrestaShopAdapterInterface $prestashop,
        InvoiceStoreInterface $invoiceStore,
        EventStoreInterface $eventStore,
        ?callable $clientFactory = null,
        ?RefundAdapter $refundAdapter = null,
        ?callable $settingsResolver = null
    ) {
        $this->prestashop = $prestashop;
        $this->invoiceStore = $invoiceStore;
        $this->eventStore = $eventStore;
        $this->clientFactory = $clientFactory;
        $this->refundAdapter = $refundAdapter;
        $this->settingsResolver = $settingsResolver;
    }

    /**
     * Resolve the X-Webhook-Signature header from standard PHP SAPI variables,
     * Apache/CGI REDIRECT_ variables, or getallheaders() (case-insensitive).
     *
     * @param array<string, mixed>      $server
     * @param array<string, mixed>|null $headers
     */
    public static function extractSignatureHeader(array $server, ?array $headers = null): string
    {
        foreach (array('HTTP_X_WEBHOOK_SIGNATURE', 'REDIRECT_HTTP_X_WEBHOOK_SIGNATURE') as $key) {
            if (isset($server[$key]) && is_scalar($server[$key]) && trim((string) $server[$key]) !== '') {
                return trim((string) $server[$key]);
            }
        }

        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                if (strtolower((string) $name) === 'x-webhook-signature' && is_scalar($value) && trim((string) $value) !== '') {
                    return trim((string) $value);
                }
            }
        }

        return '';
    }

    /**
     * @param array<string, string> $settings
     */
    public function handle($rawBody, $signatureHeader, array $settings, $now = null)
    {
        $reserved = false;
        try {
            $secrets = Config::webhookSecretsFromSettings($settings);
            $verified = (new MultiEnvironmentWebhookVerifier($secrets, $this->eventStore))
                ->process($signatureHeader, $rawBody, $now);
            $reserved = true;
            $environment = $verified->environment();
            $event = $verified->event();

            $data = $event->toArray()['data'] ?? array();
            if (strpos(strtolower($event->type()), 'withdrawal.') === 0 && !empty($data['invoice_id'])) {
                if ($this->refundAdapter === null) {
                    throw new \RuntimeException('refund_adapter_missing');
                }
                $this->refundAdapter->callback($data, $environment);
                $this->commitEvent();
                return new CallbackResult(200, 'OK');
            }

            if (!$event->isInvoiceEvent()) {
                $this->commitEvent();

                return new CallbackResult(200, 'OK');
            }

            $this->assertPayloadEnvironment($event, $environment);
            $this->applyVerifiedEvent($event, $environment, $settings, true);
            $this->commitEvent();

            return new CallbackResult(200, 'OK');
        } catch (DuplicateEventException $e) {
            $this->prestashop->log('Paymos duplicate webhook ignored.', array('duplicate' => true));

            return new CallbackResult(200, 'OK', true);
        } catch (EventInProgressException $e) {
            if ($reserved) {
                $this->releaseEvent();
            }
            $this->prestashop->log('Paymos webhook is still being processed by another delivery.', array('in_progress' => true));

            return new CallbackResult(409, 'In progress');
        } catch (SignatureMismatchException $e) {
            return new CallbackResult(401, 'Bad signature');
        } catch (TimestampSkewException $e) {
            return new CallbackResult(401, 'Bad timestamp');
        } catch (\InvalidArgumentException $e) {
            if ($reserved) {
                $this->releaseEvent();
            }
            $this->prestashop->log('Paymos PrestaShop configuration error.', array('error' => $e->getMessage()));

            return new CallbackResult(500, 'Configuration error');
        } catch (UnavailableException $e) {
            if ($reserved) {
                $this->releaseEvent();
            }
            $this->prestashop->log('Paymos webhook upstream unavailable.', array('error' => $e->getMessage()));

            return new CallbackResult(503, 'Service unavailable');
        } catch (RateLimitException $e) {
            if ($reserved) {
                $this->releaseEvent();
            }
            $this->prestashop->log('Paymos webhook upstream rate limited.', array('error' => $e->getMessage()));

            return new CallbackResult(503, 'Service unavailable');
        } catch (ServerException $e) {
            if ($reserved) {
                $this->releaseEvent();
            }
            $this->prestashop->log('Paymos webhook upstream server error.', array('error' => $e->getMessage()));

            return new CallbackResult(503, 'Service unavailable');
        } catch (ApiException $e) {
            if ($reserved) {
                $this->releaseEvent();
            }
            $this->prestashop->log('Paymos webhook API error.', array('error' => $e->getMessage(), 'status' => $e->statusCode()));
            if ($e->statusCode() >= 500 || $e->statusCode() === 429 || $e->statusCode() === 0) {
                return new CallbackResult(503, 'Service unavailable');
            }

            return new CallbackResult(400, 'Processing failed');
        } catch (\Throwable $e) {
            if ($reserved) {
                $this->releaseEvent();
            }
            $this->prestashop->log('Paymos webhook processing failed.', array('error' => $e->getMessage()));

            return $this->resultForThrowable($e);
        }
    }

    /**
     * Apply a fully-trusted invoice (reconcile path). The invoice was fetched
     * from the API directly, so it is wrapped in a synthetic event and applied
     * WITHOUT a second reverse-verify (it would just re-fetch the same object).
     *
     * @param array<string, mixed>  $invoice
     * @param array<string, mixed>  $row
     * @param mixed                 $now
     * @param array<string, string> $settings
     * @return bool
     */
    public function applyTrustedInvoice(array $invoice, array $row, $now, array $settings = array())
    {
        $invoiceId = $this->field($invoice, array('invoice_id'));
        $status = $this->field($invoice, array('status'));
        $event = new WebhookEvent(array(
            'event_id' => 'reconcile_' . $invoiceId . '_' . $status,
            'event_type' => $this->eventTypeForStatus($status),
            'occurred_at' => (int) $now,
            'data' => $invoice,
        ));

        return $this->applyEventToOrder($event, (string) $row['environment'], $row, false, $settings);
    }

    private function resultForThrowable(\Throwable $e): CallbackResult
    {
        $message = $e->getMessage();

        if ($message === 'refund_payment_busy') {
            return new CallbackResult(409, 'In progress');
        }

        if ($e instanceof \PDOException || (class_exists('\\PrestaShopDatabaseException') && $e instanceof \PrestaShopDatabaseException)) {
            return new CallbackResult(500, 'Database error');
        }

        if (stripos($message, 'Paymos HTTP error:') === 0
            || stripos($message, 'Unable to initialize cURL') === 0) {
            return new CallbackResult(503, 'Service unavailable');
        }

        $transientPrefixes = array(
            'refund_database_',
            'refund_payment_lock_lost',
            'Paymos PrestaShop order lock was lost',
            'Paymos event commit',
            'Paymos invoice snapshot insert failed',
            'Paymos invoice snapshot update failed',
            'Paymos invoice snapshot status update failed',
            'PrestaShop order history could not be saved',
            'PrestaShop order state was not persisted',
            'PrestaShop order note could not be saved',
        );
        foreach ($transientPrefixes as $prefix) {
            if (strpos($message, $prefix) === 0) {
                return new CallbackResult(500, 'Internal error');
            }
        }

        return new CallbackResult(400, 'Processing failed');
    }

    /**
     * @param array<string, string> $settings
     */
    private function applyVerifiedEvent(WebhookEvent $event, $environment, array $settings, $reverseVerify)
    {
        $externalOrderId = $event->externalOrderId();
        if ($externalOrderId === '') {
            throw new \RuntimeException('Paymos webhook payload is missing external order id.');
        }

        $row = $this->invoiceStore->findByExternalOrderId($externalOrderId);
        if (!is_array($row)) {
            throw new \RuntimeException('Paymos PrestaShop invoice snapshot was not found.');
        }

        $this->applyEventToOrder($event, $environment, $row, $reverseVerify, $settings);
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $settings
     */
    private function applyEventToOrder(WebhookEvent $event, $environment, array $row, $reverseVerify, array $settings = array())
    {
        if (method_exists($this->prestashop, 'withOrderLock')) {
            return $this->prestashop->withOrderLock((int) $row['id_order'], function () use ($event, $environment, $row, $reverseVerify, $settings) {
                $fresh = $this->invoiceStore->findByExternalOrderId($event->externalOrderId());
                if (!is_array($fresh)) {
                    throw new \RuntimeException('Paymos invoice snapshot was not found after locking.');
                }
                return $this->applyOwnedEvent($event, $environment, $fresh, $reverseVerify, $settings);
            });
        }
        return $this->applyOwnedEvent($event, $environment, $row, $reverseVerify, $settings);
    }

    private function applyOwnedEvent(WebhookEvent $event, $environment, array $row, $reverseVerify, array $settings)
    {
        $orderSettings = $this->settingsForRow($row, $settings);
        $activeMode = $this->resolveActiveMode($row, $orderSettings);

        if (InvoiceCreation::isPending($row)) {
            // A crash after the API accepted create leaves a recoverable intent.
            // Resolve it through the API, never bind an invoice from the webhook alone.
            if ((string) $row['environment'] !== (string) $environment || (string) $row['project_id'] !== $event->projectId()) {
                throw new \RuntimeException('Paymos event does not match the creation intent.');
            }
            if (!EnvironmentGuard::isSettlementAllowed($environment, $activeMode)) {
                return $this->handleEnvironmentMismatch($event, $row, $environment, $activeMode);
            }
            $row = InvoiceCreation::recover($row, $this->invoiceStore, $this->client($environment, $orderSettings), function (): void {
                if (method_exists($this->prestashop, 'assertOrderLockOwned')) {
                    $this->prestashop->assertOrderLockOwned();
                }
            });
        }
        $this->assertRowMatchesEvent($row, $event, $environment);

        if (!EnvironmentGuard::isSettlementAllowed($environment, $activeMode)) {
            return $this->handleEnvironmentMismatch($event, $row, $environment, $activeMode);
        }

        if ($reverseVerify && $this->requiresReverseVerify($event)) {
            $result = (new InvoiceReverseVerifier($this->client($environment, $orderSettings)))->verify($event, array(
                'invoice_id' => (string) $row['paymos_invoice_id'],
                'project_id' => (string) $row['project_id'],
                'external_order_id' => (string) $row['external_order_id'],
                'amount' => (string) $row['amount'],
                'currency' => (string) $row['currency'],
                'environment' => (string) $environment,
            ));

            if (!$result->isVerified()) {
                throw new \RuntimeException('Paymos reverse verification failed: ' . $result->reason());
            }
        }

        // invoice-late-payment: money crossed the invoice's total AFTER it closed. The order keeps
        // its decision — one native order note plus a per-invoice marker in the row store, decided
        // BEFORE the stale-after-final guard below (a late event arrives after a terminal status by
        // definition). No state, stock or payment action; the marker makes duplicates silent.
        if (StatusMapper::invoiceAction($event->type(), $event->status()) === StatusMapper::ACTION_NOTE_PAID_LATE) {
            if (!empty($row['paid_late_noted'])) {
                $this->prestashop->log('Paymos paid-late note already recorded.', array(
                    'invoice' => $event->invoiceId(),
                ));
                return false;
            }

            $this->prestashop->addOrderNote(
                (int) $row['id_order'],
                'Paymos: the customer finished paying for this order after the invoice closed. Check stock, then fulfil the order manually or refund the payment. Invoice: ' . $event->invoiceId()
            );
            $row['paid_late_noted'] = $event->id() !== '' ? $event->id() : '1';
            $this->invoiceStore->save($row);
            return false;
        }

        if (StatusMapper::isFinalStatus(isset($row['status']) ? (string) $row['status'] : '')) {
            $this->prestashop->log('Paymos ignored an invoice status that arrived after a final one.', array(
                'invoice' => $event->invoiceId(),
                'final_status' => (string) $row['status'],
                'event_type' => $event->type(),
            ));
            return false;
        }

        if (method_exists($this->prestashop, 'assertOrderLockOwned')) {
            $this->prestashop->assertOrderLockOwned();
        }
        $applied = (new OrderMapper($this->prestashop))->apply($event, $row);
        $action = StatusMapper::invoiceAction($event->type(), $event->status());
        $shouldUpdateStatus = $applied
            || $action !== StatusMapper::ACTION_PAYMENT_COMPLETE
            || $this->prestashop->orderHasBeenPaid((int) $row['id_order']);
        if ($shouldUpdateStatus) {
            $this->invoiceStore->updateStatus($event->invoiceId(), $event->status());
        }

        return $applied;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertRowMatchesEvent(array $row, WebhookEvent $event, $environment)
    {
        $rowEnv = trim((string) ($row['environment'] ?? ''));
        $rowProject = trim((string) ($row['project_id'] ?? ''));
        $rowExternal = trim((string) ($row['external_order_id'] ?? ''));
        $rowInvoice = trim((string) ($row['paymos_invoice_id'] ?? ''));

        $evtProject = trim((string) $event->projectId());
        $evtExternal = trim((string) $event->externalOrderId());
        $evtInvoice = trim((string) $event->invoiceId());

        if ($rowEnv === '' || $rowEnv !== (string) $environment) {
            throw new \RuntimeException('Paymos event environment does not match PrestaShop invoice snapshot.');
        }
        if ($rowProject === '' || $evtProject === '' || $rowProject !== $evtProject) {
            throw new \RuntimeException('Paymos event project does not match PrestaShop invoice snapshot.');
        }
        if ($rowExternal === '' || $evtExternal === '' || $rowExternal !== $evtExternal) {
            throw new \RuntimeException('Paymos event external order does not match PrestaShop invoice snapshot.');
        }
        if ($rowInvoice === '' || $evtInvoice === '' || $rowInvoice !== $evtInvoice) {
            throw new \RuntimeException('Paymos event invoice id does not match PrestaShop invoice snapshot.');
        }
    }

    private function assertPayloadEnvironment(WebhookEvent $event, $environment)
    {
        $payload = $event->toArray();
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : array();
        if (!array_key_exists('is_test', $data) || !EnvironmentGuard::matchesIsTest($data['is_test'], $environment)) {
            throw new \RuntimeException('Paymos webhook payload is missing or mismatched boolean is_test flag.');
        }
    }

    /**
     * Resolve settings for the owning shop of the matched order (order.id_shop)
     * rather than the ambient HTTP request shop context.
     *
     * @param array<string, mixed>  $row
     * @param array<string, string> $fallbackSettings
     * @return array<string, string>
     */
    private function settingsForRow(array $row, array $fallbackSettings): array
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
        if ($idShop <= 0 && method_exists($this->prestashop, 'orderShopId')) {
            $idShop = (int) $this->prestashop->orderShopId($orderId);
        }
        if ($idShop <= 0) {
            return $fallbackSettings;
        }

        $resolved = call_user_func($this->settingsResolver, $idShop);

        return is_array($resolved) ? $resolved : $fallbackSettings;
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $settings
     */
    private function resolveActiveMode(array $row, array $settings): string
    {
        if (array_key_exists('PAYMOS_MODE', $settings)) {
            return EnvironmentGuard::normalize($settings['PAYMOS_MODE']);
        }

        if (method_exists($this->prestashop, 'shopMode')) {
            $orderId = isset($row['id_order']) ? (int) $row['id_order'] : 0;
            $order = $orderId > 0 ? $this->prestashop->getOrder($orderId) : array();
            $idShop = isset($order['id_shop']) ? (int) $order['id_shop'] : 0;

            return EnvironmentGuard::normalize($this->prestashop->shopMode($idShop > 0 ? $idShop : null));
        }

        return '';
    }

    /**
     * Fail closed on active-environment mismatch: never call PS_OS_PAYMENT;
     * move unpaid orders to manual review with an idempotent mismatch note on
     * paid/paid_over events and acknowledge non-5xx so the server does not retry.
     *
     * @param array<string, mixed> $row
     */
    private function handleEnvironmentMismatch(WebhookEvent $event, array $row, $environment, string $activeMode): bool
    {
        $action = StatusMapper::invoiceAction($event->type(), $event->status());
        $orderId = (int) $row['id_order'];
        $invoiceId = $event->invoiceId() !== '' ? $event->invoiceId() : (string) ($row['paymos_invoice_id'] ?? '');

        $this->prestashop->log('Paymos blocked settlement due to environment mismatch.', array(
            'reason' => 'environment_mismatch',
            'id_order' => $orderId,
            'invoice_id' => $invoiceId,
            'attempt_environment' => EnvironmentGuard::normalize($environment),
            'active_environment' => $activeMode !== '' ? $activeMode : 'disconnected',
            'action' => $action,
        ));

        if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE && !$this->prestashop->orderHasBeenPaid($orderId)) {
            $order = $this->prestashop->getOrder($orderId);
            if (count($order) === 0) {
                return false;
            }

            if ($this->isInTerminalNonPaidState($order)) {
                $marker = '[paymos-env-mismatch-terminal:' . $invoiceId . ']';
                $note = EnvironmentGuard::mismatchNote($invoiceId, $environment, $activeMode)
                    . ' Order remains in terminal non-paid state #' . (int) $order['current_state']
                    . '. ' . $marker;
                if (!$this->prestashop->hasOrderNote($orderId, $marker)) {
                    if (method_exists($this->prestashop, 'assertOrderLockOwned')) {
                        $this->prestashop->assertOrderLockOwned();
                    }
                    $this->prestashop->addOrderNote($orderId, $note);
                }

                return false;
            }

            $reviewStateId = $this->prestashop->orderStateId('manual_review');
            $alreadyInReview = isset($order['current_state']) && (int) $order['current_state'] === (int) $reviewStateId;

            if (!$alreadyInReview) {
                if (method_exists($this->prestashop, 'assertOrderLockOwned')) {
                    $this->prestashop->assertOrderLockOwned();
                }
                $this->prestashop->setOrderState($orderId, $reviewStateId);
                $this->prestashop->addOrderNote(
                    $orderId,
                    EnvironmentGuard::mismatchNote($invoiceId, $environment, $activeMode)
                );
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $order
     */
    private function isInTerminalNonPaidState(array $order): bool
    {
        $currentState = isset($order['current_state']) ? (int) $order['current_state'] : 0;
        if ($currentState <= 0) {
            return false;
        }

        $pendingStateId = (int) $this->prestashop->orderStateId('pending');
        if ($currentState === $pendingStateId) {
            return false;
        }

        foreach (array('cancelled', 'failed', 'refunded') as $key) {
            $stateId = (int) $this->prestashop->orderStateId($key);
            if ($stateId > 0 && $stateId !== $pendingStateId && $currentState === $stateId) {
                return true;
            }
        }

        return false;
    }

    private function requiresReverseVerify(WebhookEvent $event)
    {
        $action = StatusMapper::invoiceAction($event->type(), $event->status());

        return in_array($action, array(
            StatusMapper::ACTION_PAYMENT_COMPLETE,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
            StatusMapper::ACTION_NOTE_PAID_LATE,
        ), true);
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

    private function eventTypeForStatus($status)
    {
        switch (StatusMapper::invoiceAction('', $status)) {
            case StatusMapper::ACTION_CONFIRMING:
                return 'invoice.confirming';
            case StatusMapper::ACTION_AWAITING_PAYMENT:
                return 'invoice.underpaid_waiting';
            case StatusMapper::ACTION_PAYMENT_COMPLETE:
                return ((string) $status === 'paid_over') ? 'invoice.paid_over' : 'invoice.paid';
            case StatusMapper::ACTION_FAIL_ORDER:
                return 'invoice.underpaid';
            case StatusMapper::ACTION_CANCEL_ORDER:
                return ((string) $status === 'expired') ? 'invoice.expired' : 'invoice.cancelled';
        }

        return '';
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string>   $path
     */
    private function field(array $payload, array $path)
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

    private function commitEvent()
    {
        if (method_exists($this->eventStore, 'commit')) {
            if ($this->eventStore->commit() === false) {
                throw new \RuntimeException('Paymos event commit was not confirmed.');
            }
        }
    }

    private function releaseEvent()
    {
        if (method_exists($this->eventStore, 'release')) {
            $this->eventStore->release();
        }
    }
}
