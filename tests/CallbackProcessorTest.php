<?php

declare(strict_types=1);

use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use PaymosPrestaShop\CallbackProcessor;
use PaymosPrestaShop\InMemoryEventStore;
use PaymosPrestaShop\InMemoryInvoiceStore;

/**
 * @param array<string, mixed> $invoiceOverrides
 */
function prestashop_reverse_verify_client(array $invoiceOverrides = array())
{
    // The server trims trailing zeros on the wire: "100.00" -> "100". The
    // reverse-verify GET therefore returns "100" while the stored snapshot is
    // "100.00" — AmountGuard must treat them as equal.
    $invoice = array_replace_recursive(array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'paid',
        'is_test' => true,
        'order' => array(
            'external_id' => 'ps_42_0',
            'amount' => '100',
            'currency' => 'USD',
        ),
    ), $invoiceOverrides);

    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode($invoice), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);

    return array($client, $transport);
}

function test_prestashop_callback_marks_order_paid_after_verified_webhook_and_reverse_lookup()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot());
    $adapter = new FakePrestaShopAdapter();
    list($client, $transport) = prestashop_reverse_verify_client();

    $body = json_encode(prestashop_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    $signature = prestashop_signed_header('whsec_sandbox', $body, 1709000000);

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle($body, $signature, prestashop_settings(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'verified webhook must return HTTP 200.');
    assertSameValue('paid', $store->findByExternalOrderId('ps_42_0')['status'], 'stored invoice status must be updated.');
    assertSameValue(1, count($transport->requests()), 'terminal webhook must reverse-verify invoice through API.');
    assertSameValue(1, count($adapter->transitions), 'paid event must transition the order once.');
    assertSameValue(5, $adapter->transitions[0]['id_order_state'], 'paid event must use the configured paid state id.');
}

function test_prestashop_callback_reverse_verify_accepts_server_trimmed_amount()
{
    // Explicit regression: snapshot "100.00", server GET returns "100".
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array('amount' => '100.00')));
    $adapter = new FakePrestaShopAdapter();
    list($client) = prestashop_reverse_verify_client(array('order' => array('amount' => '100')));

    $body = json_encode(prestashop_invoice_event('evt_trim', 'invoice.paid', 'paid'));
    $signature = prestashop_signed_header('whsec_sandbox', $body, 1709000000);

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle($body, $signature, prestashop_settings(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'trimmed server amount must still verify.');
    assertSameValue(5, $adapter->transitions[0]['id_order_state'], 'order must be marked paid despite the trimmed amount.');
}

function test_prestashop_callback_rejects_bad_signature()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot());
    $adapter = new FakePrestaShopAdapter();

    $body = json_encode(prestashop_invoice_event('evt_bad', 'invoice.paid', 'paid'));
    $signature = prestashop_signed_header('whsec_wrong', $body, 1709000000);

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () {
        throw new RuntimeException('client must not be called for a bad signature.');
    }))->handle($body, $signature, prestashop_settings(), 1709000000);

    assertSameValue(401, $result->statusCode(), 'bad signature must return HTTP 401.');
    assertSameValue(0, count($adapter->transitions), 'bad signature must not mutate the order.');
}

function test_prestashop_callback_rejects_environment_mismatch()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot());
    $adapter = new FakePrestaShopAdapter();

    // Signed with the live secret but is_test=false, while the snapshot is sandbox.
    $body = json_encode(prestashop_invoice_event('evt_live', 'invoice.paid', 'paid', array(
        'data' => array('is_test' => false),
    )));
    $signature = prestashop_signed_header('whsec_live', $body, 1709000000);

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () {
        throw new RuntimeException('client must not be called after environment mismatch.');
    }))->handle($body, $signature, prestashop_settings(), 1709000000);

    assertSameValue(400, $result->statusCode(), 'environment mismatch must fail processing.');
    assertSameValue(0, count($adapter->transitions), 'environment mismatch must not mutate the order.');
}

function test_prestashop_callback_is_idempotent_for_duplicate_events()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot());
    $adapter = new FakePrestaShopAdapter();
    $eventStore = new InMemoryEventStore();
    list($client) = prestashop_reverse_verify_client();
    $processor = new CallbackProcessor($adapter, $store, $eventStore, static function () use ($client) {
        return $client;
    });

    $body = json_encode(prestashop_invoice_event('evt_dup', 'invoice.paid', 'paid'));
    $signature = prestashop_signed_header('whsec_sandbox', $body, 1709000000);

    $first = $processor->handle($body, $signature, prestashop_settings(), 1709000000);
    $second = $processor->handle($body, $signature, prestashop_settings(), 1709000000);

    assertSameValue(200, $first->statusCode(), 'first webhook must pass.');
    assertSameValue(200, $second->statusCode(), 'duplicate webhook must return HTTP 200.');
    assertTrueValue($second->isDuplicate(), 'duplicate webhook must be flagged.');
    assertSameValue(1, count($adapter->transitions), 'duplicate webhook must not add a second transition.');
}

function test_prestashop_callback_holds_amount_mismatch_for_manual_review()
{
    // D8-07: Order total changed to 150 after the 100 invoice was created. The paid
    // webhook must NOT mark it paid; it lands in manual review, commits dedup with
    // HTTP 200 (preventing a 400 retry storm), keeps the snapshot unfinalized, and
    // stays idempotent on repeat deliveries until the merchant corrects the order.
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array('amount' => '100.00')));
    $adapter = new FakePrestaShopAdapter();
    $adapter->orders[42] = prestashop_order(array('total' => '150.00'));
    $events = new InMemoryEventStore();
    $body = json_encode(prestashop_invoice_event('evt_mismatch', 'invoice.paid', 'paid'));
    $signature = prestashop_signed_header('whsec_sandbox', $body, 1709000000);

    $processor = new CallbackProcessor($adapter, $store, $events, static function () {
        return prestashop_reverse_verify_client()[0];
    });
    $result = $processor->handle($body, $signature, prestashop_settings(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'D8-07: amount mismatch must return HTTP 200 and commit dedup instead of 400 retry loop.');
    assertFalseValue($adapter->orderHasBeenPaid(42), 'amount mismatch must never mark the order paid.');
    assertSameValue(1, count($adapter->transitions), 'amount mismatch transitions once to manual review.');
    assertSameValue(9, $adapter->transitions[0]['id_order_state'], 'amount mismatch must move the order to manual review, not paid.');
    assertSameValue(1, count($adapter->notes), 'a mismatch note must be left for the merchant.');
    assertContainsValue('order amount changed', $adapter->notes[0]['note'], 'the note must explain the mismatch.');
    assertSameValue('created', $store->findByExternalOrderId('ps_42_0')['status'], 'Manual review must not finalize an unapplied snapshot as paid.');

    // Re-delivering the same event_id is deduplicated cleanly.
    $dup = $processor->handle($body, $signature, prestashop_settings(), 1709000000);
    assertSameValue(200, $dup->statusCode(), 'Duplicate mismatch webhook returns HTTP 200.');
    assertTrueValue($dup->isDuplicate(), 'Committed mismatch event is deduplicated.');

    // A second distinct paid event while still mismatched must not duplicate notes or state transitions.
    $body2 = json_encode(prestashop_invoice_event('evt_mismatch_2', 'invoice.paid_over', 'paid_over'));
    $sig2 = prestashop_signed_header('whsec_sandbox', $body2, 1709000000);
    $processor2 = new CallbackProcessor($adapter, $store, $events, static function () {
        return prestashop_reverse_verify_client(array('status' => 'paid_over'))[0];
    });
    $res2 = $processor2->handle($body2, $sig2, prestashop_settings(), 1709000000);
    assertSameValue(200, $res2->statusCode(), 'Repeated distinct mismatch webhook returns HTTP 200.');
    assertSameValue(1, count($adapter->transitions), 'Already-in-review order must not repeat manual_review transition.');
    assertSameValue(1, count($adapter->notes), 'Already-in-review order must not duplicate mismatch note.');
    assertSameValue('created', $store->findByExternalOrderId('ps_42_0')['status'], 'Snapshot remains unfinalized while unpaid.');

    // Once the merchant corrects the order total, recovery (new event or reconciler) completes cleanly.
    $adapter->orders[42]['total'] = '100.00';
    $body3 = json_encode(prestashop_invoice_event('evt_mismatch_recovered', 'invoice.paid', 'paid'));
    $sig3 = prestashop_signed_header('whsec_sandbox', $body3, 1709000000);
    assertSameValue(200, $processor->handle($body3, $sig3, prestashop_settings(), 1709000000)->statusCode(), 'Corrected native order recovers cleanly.');
    assertSameValue('paid', $store->findByExternalOrderId('ps_42_0')['status'], 'Recovered payment finalizes the snapshot.');
    assertSameValue(5, $adapter->orders[42]['current_state'], 'Recovery reaches the paid state.');
}

function test_prestashop_callback_ignores_non_invoice_events()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot());
    $adapter = new FakePrestaShopAdapter();

    $body = json_encode(array(
        'event_id' => 'evt_wd',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1709000000,
        'data' => array('status' => 'completed'),
    ));
    $signature = prestashop_signed_header('whsec_sandbox', $body, 1709000000);

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () {
        throw new RuntimeException('non-invoice events must not reverse-verify.');
    }))->handle($body, $signature, prestashop_settings(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'non-invoice events are acknowledged with 200.');
    assertSameValue(0, count($adapter->transitions), 'non-invoice events must not mutate any order.');
}

function test_prestashop_callback_ignores_a_stale_event_after_a_final_status()
{
    // BUG-135: the invoice already ended underpaid (order in the failed state).
    // A delayed underpaid_waiting must not move the order back to pending, nor
    // overwrite the recorded final status.
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array('status' => 'underpaid')));
    $adapter = new FakePrestaShopAdapter();

    $body = json_encode(prestashop_invoice_event('evt_stale', 'invoice.underpaid_waiting', 'underpaid_waiting'));
    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore()))
        ->handle($body, prestashop_signed_header('whsec_sandbox', $body, 1709000000), prestashop_settings(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'a stale event is acknowledged, not retried.');
    assertSameValue(0, count($adapter->transitions), 'a stale event after a final status must not move the order.');
    assertSameValue('underpaid', $store->findByExternalOrderId('ps_42_0')['status'], 'the final status must stay recorded.');
}

function test_prestashop_callback_answers_409_while_the_event_is_still_being_processed()
{
    // BUG-103: another delivery of this event holds the lock and has not
    // finished. A 200 "duplicate" would mark it delivered — lost if that
    // delivery then fails. Answer 409 and leave the lock alone.
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot());
    $adapter = new FakePrestaShopAdapter();
    $events = new InMemoryEventStore();
    assertTrueValue($events->remember('evt_inflight', 604800), 'the first delivery holds the lock.');

    $body = json_encode(prestashop_invoice_event('evt_inflight', 'invoice.paid', 'paid'));
    $result = (new CallbackProcessor($adapter, $store, $events))
        ->handle($body, prestashop_signed_header('whsec_sandbox', $body, 1709000000), prestashop_settings(), 1709000000);

    assertSameValue(409, $result->statusCode(), 'an event still in flight must be answered non-2xx so the server retries.');
    assertFalseValue($events->remember('evt_inflight', 604800), 'the retry must not release the lock the first delivery still holds.');
    assertSameValue(0, count($adapter->transitions), 'nothing may be applied while the event is in flight.');
}

function test_prestashop_callback_blocks_sandbox_paid_when_shop_switched_to_live()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array('environment' => 'sandbox')));
    $adapter = new FakePrestaShopAdapter();
    $events = new InMemoryEventStore();
    $liveSettings = prestashop_settings(array('PAYMOS_MODE' => 'live'));

    $processor = new CallbackProcessor($adapter, $store, $events, static function () {
        throw new RuntimeException('reverse-verify client must not settle sandbox payment while shop is live.');
    });

    $body1 = json_encode(prestashop_invoice_event('evt_sbx_in_live_1', 'invoice.paid', 'paid'));
    $res1 = $processor->handle($body1, prestashop_signed_header('whsec_sandbox', $body1, 1709000000), $liveSettings, 1709000000);

    assertSameValue(200, $res1->statusCode(), 'environment mismatch must return non-5xx HTTP 200 to prevent retry storm.');
    assertFalseValue($adapter->orderHasBeenPaid(42), 'sandbox invoice must never mark a live-mode order paid.');
    assertSameValue(1, count($adapter->transitions), 'unpaid order transitions once to manual review.');
    assertSameValue(9, $adapter->transitions[0]['id_order_state'], 'paid sandbox mismatch must route order to manual review.');
    assertSameValue(1, count($adapter->notes), 'mismatch must add one manual-review note.');
    assertContainsValue('sandbox', $adapter->notes[0]['note'], 'note names sandbox attempt environment.');
    assertContainsValue('live', $adapter->notes[0]['note'], 'note names live active environment.');
    assertSameValue('created', $store->findByExternalOrderId('ps_42_0')['status'], 'snapshot status must not become paid.');

    // A second delivery with a distinct event id must not duplicate the review transition or note.
    $body2 = json_encode(prestashop_invoice_event('evt_sbx_in_live_2', 'invoice.paid_over', 'paid_over'));
    $res2 = $processor->handle($body2, prestashop_signed_header('whsec_sandbox', $body2, 1709000000), $liveSettings, 1709000000);
    assertSameValue(200, $res2->statusCode(), 'repeated mismatch remains HTTP 200.');
    assertSameValue(1, count($adapter->transitions), 'already-reviewed order must not add duplicate transitions.');
    assertSameValue(1, count($adapter->notes), 'already-reviewed order must not duplicate mismatch note.');

    // Non-paid sandbox event (cancelled) while shop is live must not mutate order state.
    $storeNonPaid = new InMemoryInvoiceStore();
    $storeNonPaid->save(prestashop_snapshot(array('environment' => 'sandbox')));
    $adapterNonPaid = new FakePrestaShopAdapter();
    $cancelBody = json_encode(prestashop_invoice_event('evt_sbx_cancel_live', 'invoice.cancelled', 'cancelled'));
    $cancelRes = (new CallbackProcessor($adapterNonPaid, $storeNonPaid, new InMemoryEventStore()))
        ->handle($cancelBody, prestashop_signed_header('whsec_sandbox', $cancelBody, 1709000000), $liveSettings, 1709000000);
    assertSameValue(200, $cancelRes->statusCode(), 'non-paid cross-env event acknowledges cleanly.');
    assertSameValue(0, count($adapterNonPaid->transitions), 'non-paid cross-env event must not mutate order state.');
}

function test_prestashop_callback_holds_live_paid_when_shop_switched_to_sandbox()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array(
        'environment' => 'live',
        'project_id' => 'prj_live_123',
        'paymos_invoice_id' => 'inv_live_1',
    )));
    $adapter = new FakePrestaShopAdapter();
    $sandboxSettings = prestashop_settings(array('PAYMOS_MODE' => 'sandbox'));

    $body = json_encode(prestashop_invoice_event('evt_live_in_sbx', 'invoice.paid', 'paid', array(
        'data' => array(
            'invoice_id' => 'inv_live_1',
            'project_id' => 'prj_live_123',
            'is_test' => false,
        ),
    )));
    $res = (new CallbackProcessor($adapter, $store, new InMemoryEventStore()))
        ->handle($body, prestashop_signed_header('whsec_live', $body, 1709000000), $sandboxSettings, 1709000000);

    assertSameValue(200, $res->statusCode(), 'live-in-sandbox hold returns HTTP 200.');
    assertFalseValue($adapter->orderHasBeenPaid(42), 'live payment must not auto-complete while shop is in sandbox.');
    assertSameValue(1, count($adapter->transitions), 'live-in-sandbox holds order in manual review.');
    assertSameValue(9, $adapter->transitions[0]['id_order_state'], 'order enters manual review state.');
    assertSameValue(1, count($adapter->notes), 'manual-review note explains mismatch.');
    assertContainsValue('live', $adapter->notes[0]['note'], 'note names live attempt.');
    assertContainsValue('sandbox', $adapter->notes[0]['note'], 'note names sandbox active mode.');
    assertSameValue('created', $store->findByExternalOrderId('ps_42_0')['status'], 'snapshot remains unsettled.');
}

function test_prestashop_callback_multishop_resolves_mode_from_order_shop()
{
    $shopASettings = prestashop_settings(array('PAYMOS_MODE' => 'live'));
    $shopBSettings = prestashop_settings(array('PAYMOS_MODE' => 'sandbox'));

    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array(
        'id_order' => 101,
        'external_order_id' => 'ps_101_0',
        'paymos_invoice_id' => 'inv_shop_a',
        'environment' => 'sandbox',
    )));
    $store->save(prestashop_snapshot(array(
        'id_order' => 202,
        'external_order_id' => 'ps_202_0',
        'paymos_invoice_id' => 'inv_shop_b',
        'environment' => 'sandbox',
    )));

    $adapter = new FakePrestaShopAdapter();
    $adapter->orders[101] = prestashop_order(array('id_order' => 101, 'id_shop' => 1));
    $adapter->orders[202] = prestashop_order(array('id_order' => 202, 'id_shop' => 2));

    $resolvedShops = array();
    $settingsResolver = static function ($idShop) use ($shopASettings, $shopBSettings, &$resolvedShops) {
        $resolvedShops[] = (int) $idShop;

        return ((int) $idShop === 1) ? $shopASettings : $shopBSettings;
    };

    list($clientB) = prestashop_reverse_verify_client(array(
        'invoice_id' => 'inv_shop_b',
        'order' => array('external_id' => 'ps_202_0', 'amount' => '100', 'currency' => 'USD'),
    ));
    $processor = new CallbackProcessor(
        $adapter,
        $store,
        new InMemoryEventStore(),
        static function () use ($clientB) {
            return $clientB;
        },
        null,
        $settingsResolver
    );

    // Webhook arrives at Shop B's URL (ambient PAYMOS_MODE=sandbox) for Shop A's order (id_shop=1, PAYMOS_MODE=live).
    $bodyA = json_encode(prestashop_invoice_event('evt_shop_a', 'invoice.paid', 'paid', array(
        'data' => array(
            'invoice_id' => 'inv_shop_a',
            'order' => array('external_id' => 'ps_101_0'),
        ),
    )));
    $resA = $processor->handle($bodyA, prestashop_signed_header('whsec_sandbox', $bodyA, 1709000000), $shopBSettings, 1709000000);

    assertSameValue(200, $resA->statusCode(), 'Shop A mismatch returns HTTP 200.');
    assertSameValue(array(1), $resolvedShops, 'CallbackProcessor resolved settings from Shop A (order.id_shop).');
    assertFalseValue($adapter->orderHasBeenPaid(101), 'Shop A order must NOT be marked paid via Shop B ambient sandbox context.');
    assertSameValue(9, $adapter->orders[101]['current_state'], 'Shop A order moved to manual review.');

    // Meanwhile, Shop B's own order (id_shop=2, PAYMOS_MODE=sandbox) still settles normally in sandbox.
    $bodyB = json_encode(prestashop_invoice_event('evt_shop_b', 'invoice.paid', 'paid', array(
        'data' => array(
            'invoice_id' => 'inv_shop_b',
            'order' => array('external_id' => 'ps_202_0'),
        ),
    )));
    $resB = $processor->handle($bodyB, prestashop_signed_header('whsec_sandbox', $bodyB, 1709000000), $shopBSettings, 1709000000);
    assertSameValue(200, $resB->statusCode(), 'Shop B matching sandbox order succeeds.');
    assertTrueValue($adapter->orderHasBeenPaid(202), 'Shop B order settles in sandbox.');

    $callbackSource = (string) file_get_contents(PAYMOS_PRESTASHOP_MODULE_DIR . 'controllers/front/callback.php');
    assertContainsValue('paymosSettings((int) $idShop)', $callbackSource, 'callback.php wires order-shop settings resolver into CallbackProcessor.');
}

function test_prestashop_callback_rejects_null_and_missing_is_test()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot());

    $payloadNull = prestashop_invoice_event('evt_null_test', 'invoice.paid', 'paid', array('data' => array('is_test' => null)));
    $payloadMissing = prestashop_invoice_event('evt_missing_test', 'invoice.paid', 'paid');
    unset($payloadMissing['data']['is_test']);

    foreach (array('null' => $payloadNull, 'missing' => $payloadMissing) as $label => $payload) {
        $adapter = new FakePrestaShopAdapter();
        $body = json_encode($payload);
        $res = (new CallbackProcessor($adapter, $store, new InMemoryEventStore()))
            ->handle($body, prestashop_signed_header('whsec_sandbox', $body, 1709000000), prestashop_settings(), 1709000000);
        assertSameValue(400, $res->statusCode(), 'is_test ' . $label . ' must fail closed with HTTP 400.');
        assertSameValue(0, count($adapter->transitions), 'is_test ' . $label . ' must not mutate order.');
    }
}

function test_prestashop_callback_ignores_foreign_refund_with_200_and_commits_dedup()
{
    $db = new PrestaShopRefundTestDb();
    $refundStore = new PaymosPrestaShop\RefundIntentStore($db);
    $native = new PaymosPrestaShop\RefundNativePlatform($refundStore);
    $apiCalls = 0;
    $refundAdapter = new PaymosPrestaShop\RefundAdapter(
        $refundStore,
        $native,
        static function () {
            return array('project_id' => 'prj_123', 'capabilities' => array('invoice_refunds_v1'), 'refund_contract_version' => 1);
        },
        static function () use (&$apiCalls) {
            $apiCalls++;
            throw new RuntimeException('Foreign refund must never call Paymos API.');
        }
    );

    $events = new InMemoryEventStore();
    $adapter = new FakePrestaShopAdapter();
    $processor = new CallbackProcessor($adapter, new InMemoryInvoiceStore(), $events, null, $refundAdapter);

    $body = json_encode(array(
        'event_id' => 'evt_foreign_refund_ps_1',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1709000000,
        'data' => array(
            'withdrawal_id' => 'wdr_foreign_ps_1',
            'invoice_id' => 'inv_other_store_999',
            'project_id' => 'prj_123',
            'mode' => 'full',
            'external_order_id' => 'woo_999_0',
            'status' => 'completed',
            'is_test' => true,
        ),
    ));
    $sig = prestashop_signed_header('whsec_sandbox', $body, 1709000000);

    $first = $processor->handle($body, $sig, prestashop_settings(), 1709000000);
    assertSameValue(200, $first->statusCode(), 'R8-A4-04: foreign refund webhook returns HTTP 200.');
    assertFalseValue($first->isDuplicate(), 'First foreign refund delivery is not a duplicate.');
    assertSameValue(0, $apiCalls, 'Foreign refund performs zero outbound API calls.');
    assertSameValue(array(), $db->tables['unbound'] ?? array(), 'Foreign refund records no unbound row.');

    $second = $processor->handle($body, $sig, prestashop_settings(), 1709000000);
    assertSameValue(200, $second->statusCode(), 'Redelivered foreign refund returns HTTP 200.');
    assertTrueValue($second->isDuplicate(), 'Foreign refund commits dedup to stop retries.');
    assertSameValue(0, $apiCalls, 'Redelivered foreign refund performs zero outbound API calls.');

    // Duplicate local mapping still fails closed with HTTP 400 and does NOT commit dedup.
    $db->tables['invoice'] = array(
        array('id_order' => 42, 'project_id' => 'prj_123', 'environment' => 'sandbox', 'paymos_invoice_id' => 'inv_ambig_ps'),
        array('id_order' => 43, 'project_id' => 'prj_123', 'environment' => 'sandbox', 'paymos_invoice_id' => 'inv_ambig_ps'),
    );
    $dupBody = json_encode(array(
        'event_id' => 'evt_ambig_refund_ps_1',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1709000000,
        'data' => array(
            'withdrawal_id' => 'wdr_ambig_ps_1',
            'invoice_id' => 'inv_ambig_ps',
            'project_id' => 'prj_123',
            'mode' => 'full',
            'external_order_id' => 'ambig_ext_1',
            'status' => 'completed',
            'is_test' => true,
        ),
    ));
    $dupSig = prestashop_signed_header('whsec_sandbox', $dupBody, 1709000000);
    $ambigFirst = $processor->handle($dupBody, $dupSig, prestashop_settings(), 1709000000);
    $ambigSecond = $processor->handle($dupBody, $dupSig, prestashop_settings(), 1709000000);
    assertSameValue(400, $ambigFirst->statusCode(), 'Ambiguous local mapping returns HTTP 400.');
    assertSameValue(400, $ambigSecond->statusCode(), 'Rejected ambiguous mapping does not commit dedup.');
    assertSameValue(0, $apiCalls, 'Ambiguous local mapping performs zero API calls.');
}

function test_prestashop_callback_terminal_order_guard_blocks_confirming_then_paid_end_to_end()
{
    foreach (array('cancelled' => 6, 'failed' => 8, 'refunded' => 7) as $label => $terminalStateId) {
        $store = new InMemoryInvoiceStore();
        $store->save(prestashop_snapshot(array('status' => 'created')));
        $adapter = new FakePrestaShopAdapter();
        $adapter->orders[42] = prestashop_order(array('current_state' => $terminalStateId));
        $events = new InMemoryEventStore();

        $processor = new CallbackProcessor($adapter, $store, $events, static function () {
            return prestashop_reverse_verify_client()[0];
        });

        // 1. confirming arrives while order is terminal -> must NOT reopen to confirming (2).
        $confBody = json_encode(prestashop_invoice_event('evt_term_conf_' . $label, 'invoice.confirming', 'confirming'));
        $confRes = $processor->handle($confBody, prestashop_signed_header('whsec_sandbox', $confBody, 1709000000), prestashop_settings(), 1709000000);
        assertSameValue(200, $confRes->statusCode(), $label . ': confirming returns HTTP 200.');
        assertSameValue(0, count($adapter->transitions), $label . ': confirming must not transition terminal order.');
        assertSameValue($terminalStateId, $adapter->orders[42]['current_state'], $label . ': order remains in terminal state after confirming.');
        assertSameValue(0, count($adapter->notes), $label . ': confirming writes no note.');

        // 2. paid arrives next -> must NOT mark paid, preserves terminal state, records 1 note, commits dedup with HTTP 200.
        $paidBody = json_encode(prestashop_invoice_event('evt_term_paid_' . $label, 'invoice.paid', 'paid'));
        $paidSig = prestashop_signed_header('whsec_sandbox', $paidBody, 1709000000);
        $paidRes = $processor->handle($paidBody, $paidSig, prestashop_settings(), 1709000000);
        assertSameValue(200, $paidRes->statusCode(), $label . ': paid on terminal order returns HTTP 200.');
        assertFalseValue($adapter->orderHasBeenPaid(42), $label . ': paid must never mark terminal order paid.');
        assertSameValue(0, count($adapter->transitions), $label . ': paid must not change terminal state.');
        assertSameValue($terminalStateId, $adapter->orders[42]['current_state'], $label . ': terminal state preserved after paid.');
        assertSameValue(1, count($adapter->notes), $label . ': exactly one private manual-review note written.');
        assertContainsValue('inv_123', $adapter->notes[0]['note'], $label . ': note mentions invoice.');
        assertTrueValue($store->findByExternalOrderId('ps_42_0')['status'] !== 'paid', $label . ': snapshot must not finalize as paid.');

        // 3. Same event_id redelivery is deduplicated.
        $paidDup = $processor->handle($paidBody, $paidSig, prestashop_settings(), 1709000000);
        assertSameValue(200, $paidDup->statusCode(), $label . ': redelivered paid returns HTTP 200.');
        assertTrueValue($paidDup->isDuplicate(), $label . ': dedup committed for blocked terminal paid event.');
        assertSameValue(1, count($adapter->notes), $label . ': redelivery does not duplicate note.');

        // 4. Distinct paid_over event for same invoice does not duplicate the manual-review note.
        $processorPaidOver = new CallbackProcessor($adapter, $store, $events, static function () {
            return prestashop_reverse_verify_client(array('status' => 'paid_over'))[0];
        });
        $overBody = json_encode(prestashop_invoice_event('evt_term_paid_over_' . $label, 'invoice.paid_over', 'paid_over'));
        $overRes = $processorPaidOver->handle($overBody, prestashop_signed_header('whsec_sandbox', $overBody, 1709000000), prestashop_settings(), 1709000000);
        assertSameValue(200, $overRes->statusCode(), $label . ': distinct paid_over returns HTTP 200.');
        assertSameValue(0, count($adapter->transitions), $label . ': distinct paid_over adds no transition.');
        assertSameValue(1, count($adapter->notes), $label . ': distinct paid_over deduplicates manual-review note.');
    }
}

function test_prestashop_callback_env_mismatch_preserves_terminal_non_paid_states_with_idempotent_note()
{
    foreach (array('cancelled' => 6, 'failed' => 8, 'refunded' => 7) as $label => $terminalStateId) {
        // Direction 1: sandbox webhook arriving while shop is in live mode
        $store = new InMemoryInvoiceStore();
        $store->save(prestashop_snapshot(array('environment' => 'sandbox', 'status' => 'created')));
        $adapter = new FakePrestaShopAdapter();
        $adapter->orders[42] = prestashop_order(array('current_state' => $terminalStateId));
        $events = new InMemoryEventStore();
        $liveSettings = prestashop_settings(array('PAYMOS_MODE' => 'live'));

        $processor = new CallbackProcessor($adapter, $store, $events, static function () {
            throw new RuntimeException('reverse-verify client must not run on environment mismatch.');
        });

        $paidBody = json_encode(prestashop_invoice_event('evt_r9_env_term_paid_' . $label, 'invoice.paid', 'paid'));
        $paidSig = prestashop_signed_header('whsec_sandbox', $paidBody, 1709000000);
        $paidRes = $processor->handle($paidBody, $paidSig, $liveSettings, 1709000000);

        assertSameValue(200, $paidRes->statusCode(), $label . ': env mismatch on terminal order returns HTTP 200.');
        assertFalseValue($adapter->orderHasBeenPaid(42), $label . ': env mismatch must never mark terminal order paid.');
        assertSameValue(0, count($adapter->transitions), $label . ': R9-A6-09 env mismatch must NEVER call setOrderState() on terminal order.');
        assertSameValue($terminalStateId, $adapter->orders[42]['current_state'], $label . ': terminal state must be preserved (never moved to manual_review).');
        assertSameValue(1, count($adapter->notes), $label . ': exactly one private mismatch note recorded.');
        assertContainsValue('inv_123', $adapter->notes[0]['note'], $label . ': note mentions invoice id.');
        assertContainsValue('sandbox', $adapter->notes[0]['note'], $label . ': note mentions attempt environment.');
        assertContainsValue('live', $adapter->notes[0]['note'], $label . ': note mentions active environment.');
        assertSameValue('created', $store->findByExternalOrderId('ps_42_0')['status'], $label . ': snapshot remains unsettled.');

        // Same event_id redelivery is deduplicated cleanly
        $dupRes = $processor->handle($paidBody, $paidSig, $liveSettings, 1709000000);
        assertSameValue(200, $dupRes->statusCode(), $label . ': redelivered env mismatch returns HTTP 200.');
        assertTrueValue($dupRes->isDuplicate(), $label . ': env mismatch event commits dedup.');
        assertSameValue(0, count($adapter->transitions), $label . ': redelivery performs no transition.');
        assertSameValue(1, count($adapter->notes), $label . ': redelivery writes no duplicate note.');

        // Distinct paid_over event for same invoice must remain idempotent via hasOrderNote()
        $overBody = json_encode(prestashop_invoice_event('evt_r9_env_term_over_' . $label, 'invoice.paid_over', 'paid_over'));
        $overSig = prestashop_signed_header('whsec_sandbox', $overBody, 1709000000);
        $overRes = $processor->handle($overBody, $overSig, $liveSettings, 1709000000);
        assertSameValue(200, $overRes->statusCode(), $label . ': distinct paid_over env mismatch returns HTTP 200.');
        assertSameValue(0, count($adapter->transitions), $label . ': distinct paid_over performs no transition.');
        assertSameValue($terminalStateId, $adapter->orders[42]['current_state'], $label . ': terminal state remains intact after paid_over.');
        assertSameValue(1, count($adapter->notes), $label . ': distinct paid_over does not duplicate mismatch note.');

        // Direction 2: live webhook arriving while shop is in sandbox mode
        $storeLive = new InMemoryInvoiceStore();
        $storeLive->save(prestashop_snapshot(array(
            'environment' => 'live',
            'project_id' => 'prj_live_123',
            'paymos_invoice_id' => 'inv_live_term_' . $label,
            'status' => 'created',
        )));
        $adapterLive = new FakePrestaShopAdapter();
        $adapterLive->orders[42] = prestashop_order(array('current_state' => $terminalStateId));
        $sandboxSettings = prestashop_settings(array('PAYMOS_MODE' => 'sandbox'));

        $liveBody = json_encode(prestashop_invoice_event('evt_r9_live_in_sbx_term_' . $label, 'invoice.paid', 'paid', array(
            'data' => array(
                'invoice_id' => 'inv_live_term_' . $label,
                'project_id' => 'prj_live_123',
                'is_test' => false,
            ),
        )));
        $liveRes = (new CallbackProcessor($adapterLive, $storeLive, new InMemoryEventStore()))
            ->handle($liveBody, prestashop_signed_header('whsec_live', $liveBody, 1709000000), $sandboxSettings, 1709000000);

        assertSameValue(200, $liveRes->statusCode(), $label . ': live-in-sandbox env mismatch on terminal order returns HTTP 200.');
        assertSameValue(0, count($adapterLive->transitions), $label . ': live-in-sandbox must never call setOrderState() on terminal order.');
        assertSameValue($terminalStateId, $adapterLive->orders[42]['current_state'], $label . ': live-in-sandbox preserves terminal state.');
        assertSameValue(1, count($adapterLive->notes), $label . ': live-in-sandbox writes one private mismatch note.');
    }

    // Non-terminal states (0 and pending=1) still route to manual_review (9) on env mismatch
    foreach (array('zero' => 0, 'pending' => 1) as $label => $nonTerminalStateId) {
        $store = new InMemoryInvoiceStore();
        $store->save(prestashop_snapshot(array('environment' => 'sandbox', 'status' => 'created')));
        $adapter = new FakePrestaShopAdapter();
        $adapter->orders[42] = prestashop_order(array('current_state' => $nonTerminalStateId));
        $liveSettings = prestashop_settings(array('PAYMOS_MODE' => 'live'));

        $body = json_encode(prestashop_invoice_event('evt_r9_env_nonterm_' . $label, 'invoice.paid', 'paid'));
        $res = (new CallbackProcessor($adapter, $store, new InMemoryEventStore()))
            ->handle($body, prestashop_signed_header('whsec_sandbox', $body, 1709000000), $liveSettings, 1709000000);

        assertSameValue(200, $res->statusCode(), $label . ': non-terminal env mismatch returns HTTP 200.');
        assertSameValue(1, count($adapter->transitions), $label . ': non-terminal order transitions to manual_review.');
        assertSameValue(9, $adapter->orders[42]['current_state'], $label . ': non-terminal order moves to manual_review state.');
        assertSameValue(1, count($adapter->notes), $label . ': non-terminal order gets one mismatch note.');
    }
}
