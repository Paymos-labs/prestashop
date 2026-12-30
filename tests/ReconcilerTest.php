<?php

declare(strict_types=1);

use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use PaymosPrestaShop\InMemoryInvoiceStore;
use PaymosPrestaShop\Reconciler;

function test_prestashop_reconciler_applies_paid_invoice_when_webhook_was_missed()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array('created_at' => date('Y-m-d H:i:s', 1708990000))));
    $adapter = new FakePrestaShopAdapter();
    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array(
                'external_id' => 'ps_42_0',
                'amount' => '100',
                'currency' => 'USD',
            ),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);

    $count = (new Reconciler($store, $adapter, static function () use ($client) {
        return $client;
    }))->run(prestashop_settings(), 1709000000);

    assertSameValue(1, $count, 'reconciler must count newly completed orders.');
    assertSameValue('paid', $store->findByOrderId(42)['status'], 'reconciler must update stored invoice status.');
    assertSameValue(5, $adapter->transitions[0]['id_order_state'], 'reconciler must apply the paid state to the order.');
}

function test_prestashop_reconciler_skips_snapshot_mismatch()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array('created_at' => date('Y-m-d H:i:s', 1708990000))));
    $adapter = new FakePrestaShopAdapter();
    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'other_project',
            'status' => 'paid',
            'is_test' => true,
            'order' => array(
                'external_id' => 'ps_42_0',
                'amount' => '100',
                'currency' => 'USD',
            ),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);

    $count = (new Reconciler($store, $adapter, static function () use ($client) {
        return $client;
    }))->run(prestashop_settings(), 1709000000);

    assertSameValue(0, $count, 'snapshot mismatch must not be counted.');
    assertSameValue(0, count($adapter->transitions), 'snapshot mismatch must not mutate the order.');
}

function test_prestashop_reconciler_blocks_sandbox_order_when_shop_is_live()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array(
        'environment' => 'sandbox',
        'created_at' => date('Y-m-d H:i:s', 1708990000),
    )));
    $adapter = new FakePrestaShopAdapter();
    $invoicePayload = json_encode(array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'paid',
        'is_test' => true,
        'order' => array(
            'external_id' => 'ps_42_0',
            'amount' => '100',
            'currency' => 'USD',
        ),
    ));
    $transport = new MockTransport(array(
        new HttpResponse(200, $invoicePayload, array()),
        new HttpResponse(200, $invoicePayload, array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);

    $reconciler = new Reconciler($store, $adapter, static function () use ($client) {
        return $client;
    });
    $liveSettings = prestashop_settings(array('PAYMOS_MODE' => 'live'));

    $count1 = $reconciler->run($liveSettings, 1709000000);
    assertSameValue(0, $count1, 'sandbox invoice must not be counted as settled while shop is live.');
    assertFalseValue($adapter->orderHasBeenPaid(42), 'reconciler must never mark order paid from sandbox invoice in live mode.');
    assertSameValue(1, count($adapter->transitions), 'order moves to manual review once.');
    assertSameValue(9, $adapter->transitions[0]['id_order_state'], 'paid sandbox invoice routes to manual review.');
    assertSameValue(1, count($adapter->notes), 'mismatch note recorded once.');
    assertContainsValue('sandbox', $adapter->notes[0]['note'], 'note identifies sandbox attempt.');
    assertContainsValue('live', $adapter->notes[0]['note'], 'note identifies live active mode.');
    assertSameValue('created', $store->findByOrderId(42)['status'], 'stored snapshot stays unsettled.');

    // Second reconcile run stays idempotent (no duplicate review note or transition).
    $count2 = $reconciler->run($liveSettings, 1709000060);
    assertSameValue(0, $count2, 'second reconcile run keeps count at 0.');
    assertSameValue(1, count($adapter->transitions), 'second reconcile run does not repeat manual_review transition.');
    assertSameValue(1, count($adapter->notes), 'second reconcile run does not duplicate mismatch note.');
}

function test_prestashop_reconciler_holds_live_order_when_shop_is_sandbox()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array(
        'environment' => 'live',
        'project_id' => 'prj_live_123',
        'paymos_invoice_id' => 'inv_live_1',
        'created_at' => date('Y-m-d H:i:s', 1708990000),
    )));
    $adapter = new FakePrestaShopAdapter();
    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_live_1',
            'project_id' => 'prj_live_123',
            'status' => 'paid',
            'is_test' => false,
            'order' => array(
                'external_id' => 'ps_42_0',
                'amount' => '100',
                'currency' => 'USD',
            ),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_live_123', 'sk_live_123', 'https://api.paymos.test'), $transport);

    $count = (new Reconciler($store, $adapter, static function () use ($client) {
        return $client;
    }))->run(prestashop_settings(array('PAYMOS_MODE' => 'sandbox')), 1709000000);

    assertSameValue(0, $count, 'live invoice must not auto-settle while shop is switched to sandbox.');
    assertFalseValue($adapter->orderHasBeenPaid(42), 'order must not become paid.');
    assertSameValue(9, $adapter->orders[42]['current_state'], 'order held in manual review.');
    assertSameValue(1, count($adapter->notes), 'manual-review note recorded.');
}

function test_prestashop_reconciler_enforces_order_shop_mode_in_multishop()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array(
        'id_order' => 101,
        'external_order_id' => 'ps_101_0',
        'paymos_invoice_id' => 'inv_s1',
        'environment' => 'sandbox',
        'created_at' => date('Y-m-d H:i:s', 1708990000),
    )));
    $adapter = new FakePrestaShopAdapter();
    $adapter->orders[101] = prestashop_order(array('id_order' => 101, 'id_shop' => 1));

    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_s1',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array(
                'external_id' => 'ps_101_0',
                'amount' => '100',
                'currency' => 'USD',
            ),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);

    $reconciler = new Reconciler(
        $store,
        $adapter,
        static function () use ($client) {
            return $client;
        },
        null,
        static function ($idShop) {
            return prestashop_settings(array('PAYMOS_MODE' => ((int) $idShop === 1) ? 'live' : 'sandbox'));
        }
    );

    // Ambient settings are sandbox, but Shop 1 (owning order 101) is live.
    $count = $reconciler->run(prestashop_settings(array('PAYMOS_MODE' => 'sandbox')), 1709000000);
    assertSameValue(0, $count, 'reconciler must block Shop 1 sandbox invoice when Shop 1 is live.');
    assertFalseValue($adapter->orderHasBeenPaid(101), 'Shop 1 order must not become paid.');
    assertSameValue(9, $adapter->orders[101]['current_state'], 'Shop 1 order moved to manual review.');
}

function test_prestashop_reconciler_amount_mismatch_is_idempotent_and_recovers_after_total_fix()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array(
        'amount' => '100.00',
        'created_at' => date('Y-m-d H:i:s', 1708990000),
    )));
    $adapter = new FakePrestaShopAdapter();
    $adapter->orders[42] = prestashop_order(array('total' => '150.00'));

    $invoicePayload = json_encode(array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'paid',
        'is_test' => true,
        'order' => array(
            'external_id' => 'ps_42_0',
            'amount' => '100',
            'currency' => 'USD',
        ),
    ));
    $transport = new MockTransport(array(
        new HttpResponse(200, $invoicePayload, array()),
        new HttpResponse(200, $invoicePayload, array()),
        new HttpResponse(200, $invoicePayload, array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $reconciler = new Reconciler($store, $adapter, static function () use ($client) {
        return $client;
    });

    // Tick 1: enters manual review once, snapshot remains unfinalized ('created').
    assertSameValue(0, $reconciler->run(prestashop_settings(), 1709000000), 'Mismatched order is not counted as settled.');
    assertSameValue(1, count($adapter->transitions), 'First tick transitions once to manual review.');
    assertSameValue(9, $adapter->orders[42]['current_state'], 'Order enters manual review.');
    assertSameValue(1, count($adapter->notes), 'First tick adds one mismatch note.');
    assertSameValue('created', $store->findByOrderId(42)['status'], 'Snapshot must stay unfinalized while unpaid.');

    // Tick 2: still mismatched -> idempotent (no duplicate note or transition).
    assertSameValue(0, $reconciler->run(prestashop_settings(), 1709000600), 'Second tick keeps count at 0.');
    assertSameValue(1, count($adapter->transitions), 'D8-07: Second tick does not repeat manual_review transition.');
    assertSameValue(1, count($adapter->notes), 'D8-07: Second tick does not duplicate mismatch note.');
    assertSameValue('created', $store->findByOrderId(42)['status'], 'Snapshot stays unfinalized.');

    // Tick 3: after merchant restores order total, reconciler settles the order cleanly.
    $adapter->orders[42]['total'] = '100.00';
    assertSameValue(1, $reconciler->run(prestashop_settings(), 1709001200), 'Third tick settles order once total matches.');
    assertTrueValue($adapter->orderHasBeenPaid(42), 'Order is now paid.');
    assertSameValue('paid', $store->findByOrderId(42)['status'], 'Snapshot finalizes to paid.');
}
