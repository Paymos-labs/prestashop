<?php

declare(strict_types=1);

use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Webhook\InMemoryEventStore;
use PaymosPrestaShop\CallbackProcessor;
use PaymosPrestaShop\InMemoryInvoiceStore;

// invoice-late-payment: a paid_late event on an invoice whose snapshot holds a FINAL status
// (expired) is reverse-verified against the API, produces exactly ONE native order note — never
// a state, stock or payment action — and a sequential duplicate (distinct event id) stays silent.

function prestashop_paid_late_body($eventId)
{
    return json_encode(prestashop_invoice_event($eventId, 'invoice.paid_late', 'expired', array(
        'data' => array('paid_late_at' => 1777978800),
    )));
}

function prestashop_late_store()
{
    $store = new InMemoryInvoiceStore();
    $store->save(prestashop_snapshot(array('status' => 'expired')));
    return $store;
}

function prestashop_paid_late_client(int $responses = 2, array $overrides = array())
{
    $invoice = array_replace_recursive(array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'expired',
        'is_test' => true,
        'order' => array(
            'external_id' => 'ps_42_0',
            'amount' => '100',
            'currency' => 'USD',
        ),
    ), $overrides);

    $queue = array();
    for ($i = 0; $i < $responses; $i++) {
        $queue[] = new HttpResponse(200, json_encode($invoice), array());
    }
    $transport = new MockTransport($queue);
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);

    return array($client, $transport);
}

function test_prestashop_paid_late_notes_once_and_changes_nothing()
{
    $store = prestashop_late_store();
    $adapter = new FakePrestaShopAdapter();
    list($client, $transport) = prestashop_paid_late_client(1);

    $body = prestashop_paid_late_body('evt_late_1');
    $signature = prestashop_signed_header('whsec_sandbox', $body, 1709000000);

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle(
        $body,
        $signature,
        prestashop_settings(),
        1709000000
    );

    assertSameValue(1, count($transport->requests()), 'paid_late must reverse-verify the invoice via API.');
    assertSameValue(1, count($adapter->notes), 'paid_late must add exactly one order note.');
    assertSameValue(42, $adapter->notes[0]['id_order'], 'the note belongs to the snapshot order.');
    assertTrueValue(strpos($adapter->notes[0]['note'], 'finished paying for this order after the invoice closed') !== false, 'the note names the late fact.');
    assertSameValue('evt_late_1', $store->findByExternalOrderId('ps_42_0')['paid_late_noted'], 'marker records the event id.');
    assertSameValue('expired', $store->findByExternalOrderId('ps_42_0')['status'], 'row status stays final.');
    assertTrueValue($result->statusCode() === 200 || $result->statusCode() === 204, 'the note outcome acknowledges.');
}

function test_prestashop_paid_late_sequential_duplicate_is_silent()
{
    $store = prestashop_late_store();
    $adapter = new FakePrestaShopAdapter();
    $eventStore = new InMemoryEventStore();
    list($client) = prestashop_paid_late_client(2);
    $processor = new CallbackProcessor($adapter, $store, $eventStore, static function () use ($client) {
        return $client;
    });

    foreach (array('evt_late_1', 'evt_late_2') as $eventId) {
        $body = prestashop_paid_late_body($eventId);
        $processor->handle(
            $body,
            prestashop_signed_header('whsec_sandbox', $body, 1709000000),
            prestashop_settings(),
            1709000000
        );
    }

    assertSameValue(1, count($adapter->notes), 'a sequential duplicate paid_late must not add a second note.');
}
