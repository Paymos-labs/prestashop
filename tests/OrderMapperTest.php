<?php

declare(strict_types=1);

use Paymos\Webhook\WebhookEvent;
use PaymosPrestaShop\OrderMapper;

function test_prestashop_order_mapper_marks_paid_on_paid_event()
{
    $adapter = new FakePrestaShopAdapter();
    $event = new WebhookEvent(prestashop_invoice_event('evt_paid', 'invoice.paid', 'paid'));

    $paid = (new OrderMapper($adapter))->apply($event, prestashop_snapshot());

    assertTrueValue($paid, 'a paid event returns true.');
    assertSameValue(5, $adapter->transitions[0]['id_order_state'], 'paid event transitions to the paid state.');
}

function test_prestashop_order_mapper_records_tx_hash_on_paid()
{
    $adapter = new FakePrestaShopAdapter();
    $event = new WebhookEvent(prestashop_invoice_event('evt_paid_tx', 'invoice.paid', 'paid', array(
        'data' => array(
            'payment' => array(
                'transfers' => array(
                    array('tx_hash' => '0xabc123', 'explorer_url' => 'https://etherscan.io/tx/0xabc123', 'status' => 'confirmed'),
                ),
            ),
        ),
    )));

    $paid = (new OrderMapper($adapter))->apply($event, prestashop_snapshot());

    assertTrueValue($paid, 'a paid event with a transfer returns true.');
    assertSameValue(1, count($adapter->notes), 'the on-chain transaction must be recorded as an order note.');
    assertContainsValue('0xabc123', $adapter->notes[0]['note'], 'the note must carry the tx hash.');
    assertContainsValue('etherscan.io', $adapter->notes[0]['note'], 'the note must carry the explorer URL.');
}

function test_prestashop_order_mapper_maps_confirming_to_confirming_state()
{
    $adapter = new FakePrestaShopAdapter();
    $event = new WebhookEvent(prestashop_invoice_event('evt_conf', 'invoice.confirming', 'confirming'));

    (new OrderMapper($adapter))->apply($event, prestashop_snapshot());

    assertSameValue(2, $adapter->transitions[0]['id_order_state'], 'confirming maps to the confirming state.');
}

function test_prestashop_order_mapper_maps_expired_to_cancelled_state()
{
    $adapter = new FakePrestaShopAdapter();
    $event = new WebhookEvent(prestashop_invoice_event('evt_exp', 'invoice.expired', 'expired'));

    (new OrderMapper($adapter))->apply($event, prestashop_snapshot());

    assertSameValue(6, $adapter->transitions[0]['id_order_state'], 'expired maps to the cancelled state.');
}

function test_prestashop_order_mapper_roll_back_guard_protects_paid_order()
{
    // A late "cancelled" arrives after the order is already paid — it must be
    // ignored, not downgrade the order.
    $adapter = new FakePrestaShopAdapter();
    $adapter->paid[42] = true;
    $event = new WebhookEvent(prestashop_invoice_event('evt_late_cancel', 'invoice.cancelled', 'cancelled'));

    $paid = (new OrderMapper($adapter))->apply($event, prestashop_snapshot());

    assertFalseValue($paid, 'a late cancel on a paid order returns false.');
    assertSameValue(0, count($adapter->transitions), 'roll-back guard must block the downgrade transition.');
    assertSameValue(1, count($adapter->notes), 'the ignored out-of-order event must be audited.');
    assertContainsValue('out-of-order', $adapter->notes[0]['note'], 'the audit note must explain why it was ignored.');
}

function test_prestashop_order_mapper_ignores_underpaid_waiting()
{
    $adapter = new FakePrestaShopAdapter();
    $event = new WebhookEvent(prestashop_invoice_event('evt_uw', 'invoice.underpaid_waiting', 'underpaid_waiting'));

    (new OrderMapper($adapter))->apply($event, prestashop_snapshot());

    // underpaid_waiting -> ACTION_AWAITING_PAYMENT -> pending state (stays awaiting).
    assertSameValue(1, $adapter->transitions[0]['id_order_state'], 'underpaid_waiting keeps the order awaiting payment.');
}

function test_prestashop_order_mapper_does_nothing_for_unmapped_event()
{
    $adapter = new FakePrestaShopAdapter();
    $event = new WebhookEvent(prestashop_invoice_event('evt_unknown', 'invoice.something_new', 'totally_unknown'));

    $paid = (new OrderMapper($adapter))->apply($event, prestashop_snapshot());

    assertFalseValue($paid, 'an unmapped event never marks paid.');
    assertSameValue(0, count($adapter->transitions), 'an unmapped event causes no transition.');
}

function test_prestashop_order_mapper_amount_mismatch_returns_false_and_is_idempotent()
{
    $adapter = new FakePrestaShopAdapter();
    $adapter->orders[42] = prestashop_order(array('total' => '150.00'));
    $event = new WebhookEvent(prestashop_invoice_event('evt_d807_mismatch', 'invoice.paid', 'paid'));

    $mapper = new OrderMapper($adapter);
    $first = $mapper->apply($event, prestashop_snapshot(array('amount' => '100.00')));
    assertFalseValue($first, 'D8-07: amount mismatch must return false instead of throwing.');
    assertSameValue(1, count($adapter->transitions), 'First mismatch transitions once to manual review.');
    assertSameValue(9, $adapter->transitions[0]['id_order_state'], 'Order moves to manual_review state.');
    assertSameValue(1, count($adapter->notes), 'First mismatch adds one note.');
    assertContainsValue('order amount changed', $adapter->notes[0]['note'], 'Mismatch note explains the discrepancy.');

    // Repeat apply while order is already in manual_review -> no duplicate note or transition.
    $second = $mapper->apply($event, prestashop_snapshot(array('amount' => '100.00')));
    assertFalseValue($second, 'D8-07: repeated mismatch still returns false.');
    assertSameValue(1, count($adapter->transitions), 'D8-07: already-in-review order must not repeat transition.');
    assertSameValue(1, count($adapter->notes), 'D8-07: already-in-review order must not duplicate mismatch note.');

    // Once merchant fixes order total, apply completes payment cleanly.
    $adapter->orders[42]['total'] = '100.00';
    $third = $mapper->apply($event, prestashop_snapshot(array('amount' => '100.00')));
    assertTrueValue($third, 'Corrected order total completes payment.');
    assertSameValue(5, $adapter->orders[42]['current_state'], 'Recovered order reaches paid state.');
}

function test_prestashop_order_mapper_terminal_non_paid_guard_blocks_all_actions_and_deduplicates_note()
{
    $terminalCases = array(
        'cancelled' => 6,
        'failed' => 8,
        'refunded' => 7,
    );
    $nonPaymentEvents = array(
        array('evt_conf', 'invoice.confirming', 'confirming'),
        array('evt_await', 'invoice.awaiting_payment', 'awaiting_payment'),
        array('evt_uw', 'invoice.underpaid_waiting', 'underpaid_waiting'),
        array('evt_cancel', 'invoice.cancelled', 'cancelled'),
        array('evt_exp', 'invoice.expired', 'expired'),
        array('evt_fail', 'invoice.underpaid', 'underpaid'),
    );

    foreach ($terminalCases as $label => $stateId) {
        $adapter = new FakePrestaShopAdapter();
        $adapter->orders[42] = prestashop_order(array('current_state' => $stateId));
        $mapper = new OrderMapper($adapter);

        foreach ($nonPaymentEvents as $spec) {
            $event = new WebhookEvent(prestashop_invoice_event($spec[0] . '_' . $label, $spec[1], $spec[2]));
            $applied = $mapper->apply($event, prestashop_snapshot());
            assertFalseValue($applied, $label . '/' . $spec[1] . ': non-payment action returns false.');
            assertSameValue(0, count($adapter->transitions), $label . '/' . $spec[1] . ': must never reopen terminal order.');
            assertSameValue($stateId, $adapter->orders[42]['current_state'], $label . '/' . $spec[1] . ': terminal state preserved.');
            assertSameValue(0, count($adapter->notes), $label . '/' . $spec[1] . ': non-payment action adds no note.');
        }

        // Subsequent paid event must NOT mark paid, must preserve terminal state, and record one private manual-review note.
        $paidEvent = new WebhookEvent(prestashop_invoice_event('evt_paid_' . $label, 'invoice.paid', 'paid'));
        assertFalseValue($mapper->apply($paidEvent, prestashop_snapshot()), $label . ': paid on terminal order returns false.');
        assertFalseValue($adapter->orderHasBeenPaid(42), $label . ': order must never be marked paid.');
        assertSameValue(0, count($adapter->transitions), $label . ': paid must not change terminal order state.');
        assertSameValue($stateId, $adapter->orders[42]['current_state'], $label . ': terminal state stays intact.');
        assertSameValue(1, count($adapter->notes), $label . ': records one manual-review note.');
        assertContainsValue('inv_123', $adapter->notes[0]['note'], $label . ': note identifies invoice.');
        assertContainsValue('manual review', $adapter->notes[0]['note'], $label . ': note flags manual review.');

        // Repeated paid and paid_over events must deduplicate the note via hasOrderNote().
        assertFalseValue($mapper->apply($paidEvent, prestashop_snapshot()), $label . ': repeat paid returns false.');
        $paidOver = new WebhookEvent(prestashop_invoice_event('evt_paid_over_' . $label, 'invoice.paid_over', 'paid_over'));
        assertFalseValue($mapper->apply($paidOver, prestashop_snapshot()), $label . ': paid_over returns false.');
        assertSameValue(0, count($adapter->transitions), $label . ': repeated payment events add no transitions.');
        assertSameValue(1, count($adapter->notes), $label . ': manual-review note is deduplicated across retries.');
    }

    // Amount mismatch on an already-cancelled order must keep cancelled state (never move to manual_review).
    $mismatchCancelled = new FakePrestaShopAdapter();
    $mismatchCancelled->orders[42] = prestashop_order(array('current_state' => 6, 'total' => '150.00'));
    assertFalseValue(
        (new OrderMapper($mismatchCancelled))->apply(new WebhookEvent(prestashop_invoice_event('evt_mm_cancel', 'invoice.paid', 'paid')), prestashop_snapshot()),
        'Cancelled order with amount mismatch returns false.'
    );
    assertSameValue(6, $mismatchCancelled->orders[42]['current_state'], 'Cancelled order stays cancelled, not moved to manual_review.');
    assertSameValue(0, count($mismatchCancelled->transitions), 'Zero transitions on cancelled order with amount mismatch.');
    assertSameValue(1, count($mismatchCancelled->notes), 'Records one manual-review note.');

    // State 0, unconfigured refunded (0), and misconfigured terminal == pending must NOT block normal pending orders.
    $zeroState = new FakePrestaShopAdapter();
    $zeroState->orders[42] = prestashop_order(array('current_state' => 0));
    assertTrueValue(
        (new OrderMapper($zeroState))->apply(new WebhookEvent(prestashop_invoice_event('evt_zero_state', 'invoice.paid', 'paid')), prestashop_snapshot()),
        'current_state=0 is excluded from terminal guard.'
    );

    $colliding = new FakePrestaShopAdapter();
    $colliding->stateIds['refunded'] = 0;
    $colliding->stateIds['cancelled'] = $colliding->stateIds['pending'];
    $colliding->orders[42] = prestashop_order(array('current_state' => $colliding->stateIds['pending']));
    assertTrueValue(
        (new OrderMapper($colliding))->apply(new WebhookEvent(prestashop_invoice_event('evt_pending_ok', 'invoice.paid', 'paid')), prestashop_snapshot()),
        'Terminal IDs equal to 0 or pending must never block pending order settlement.'
    );
}

function test_prestashop_adapter_refunded_state_never_falls_back_to_pending_and_has_order_note_reads_db()
{
    $prevValues = Configuration::$values;
    $prevGlobal = Configuration::$globalValues;
    try {
        Configuration::$values = array('PAYMOS_OS_PENDING' => 31);
        Configuration::$globalValues = array('PAYMOS_OS_PENDING' => 31);

        $executeSDb = new class {
            public $rows = array();
            public $lastCache = true;
            public $lastSql = '';
            public function executeS($sql, $array = true, $useCache = true)
            {
                $this->lastSql = (string) $sql;
                $this->lastCache = (bool) $useCache;
                return $this->rows;
            }
            public function escape($value, $htmlOk = false)
            {
                return addslashes((string) $value);
            }
        };

        $adapter = new \PaymosPrestaShop\PrestaShopAdapter($executeSDb);
        assertSameValue(0, $adapter->orderStateId('refunded'), 'R8-A4-07: unconfigured PS_OS_REFUND returns 0, never PAYMOS_OS_PENDING.');
        Configuration::$values['PS_OS_REFUND'] = 7;
        assertSameValue(7, $adapter->orderStateId('refunded'), 'Configured PS_OS_REFUND resolves to its state id.');

        assertFalseValue($adapter->hasOrderNote(42, '[paymos-terminal-order-review:inv_123]'), 'No note before insert.');
        assertFalseValue($executeSDb->lastCache, 'hasOrderNote bypasses PrestaShop query cache.');
        assertContainsValue('`private` = 1', $executeSDb->lastSql, 'hasOrderNote checks private order messages.');

        $executeSDb->rows = array(
            array('message' => 'Paymos: payment arrived [paymos-terminal-order-review:inv_123]'),
        );
        assertTrueValue($adapter->hasOrderNote(42, '[paymos-terminal-order-review:inv_123]'), 'Matching private note is found.');
        assertFalseValue($adapter->hasOrderNote(42, '[paymos-terminal-order-review:inv_other]'), 'Different invoice marker does not match.');
        assertFalseValue($adapter->hasOrderNote(0, '[paymos-terminal-order-review:inv_123]'), 'Non-positive orderId returns false.');
        assertFalseValue($adapter->hasOrderNote(42, ''), 'Empty needle returns false.');

        // Fallback path when DB double only implements getValue().
        $valueDb = new class {
            public $found = '0';
            public $lastSql = '';
            public function getValue($sql, $useCache = true)
            {
                $this->lastSql = (string) $sql;
                return $this->found;
            }
            public function escape($value, $htmlOk = false)
            {
                return addslashes((string) $value);
            }
        };
        $fallbackAdapter = new \PaymosPrestaShop\PrestaShopAdapter($valueDb);
        assertFalseValue($fallbackAdapter->hasOrderNote(42, 'inv_123'), 'getValue fallback returns false when absent.');
        $valueDb->found = '1';
        assertTrueValue($fallbackAdapter->hasOrderNote(42, 'inv_123'), 'getValue fallback returns true when present.');
    } finally {
        Configuration::$values = $prevValues;
        Configuration::$globalValues = $prevGlobal;
    }
}
