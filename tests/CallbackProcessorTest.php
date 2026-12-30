<?php

declare(strict_types=1);

use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use PaymosOpenCart\CallbackProcessor;
use PaymosOpenCart\InMemoryEventStore;
use PaymosOpenCart\InMemoryInvoiceStore;

function opencart_paid_client()
{
    return new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode(opencart_invoice_event('unused', 'invoice.paid', 'paid')['data']), array()),
    )));
}

function test_opencart_unapplied_paid_same_event_recovers_after_total_correction_and_stale_confirming()
{
    $store = opencart_store_with_status('created');
    $adapter = new FakeOpenCartAdapter();
    $adapter->orders[42]['total'] = '110.00';
    $processor = new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () { return opencart_paid_client(); });
    $paid = json_encode(opencart_invoice_event('evt_recover_same', 'invoice.paid', 'paid'));
    $signature = opencart_signed_header('whsec_sandbox', $paid, 1709000000);
    assertSameValue(400, $processor->handle($paid, $signature, opencart_settings(), 1709000000)->statusCode(), 'Mismatched native total must not ACK paid.');
    assertSameValue('created', $store->findByExternalOrderId('oc_42_0')['status'], 'Unapplied payment remains reconcilable.');
    $stale = json_encode(opencart_invoice_event('evt_stale_during_review', 'invoice.confirming', 'confirming'));
    assertSameValue(200, $processor->handle($stale, opencart_signed_header('whsec_sandbox', $stale, 1709000000), opencart_settings(), 1709000000)->statusCode(), 'A stale confirming event can never close the paid retry window.');
    assertSameValue(1, count($store->findUnpaidRecent(10, 0)), 'The held payment remains in reconciliation candidates.');
    $adapter->orders[42]['total'] = '100.00';
    assertSameValue(200, $processor->handle($paid, $signature, opencart_settings(), 1709000000)->statusCode(), 'The exact same event must recover after correction.');
    assertSameValue(200, $processor->handle($paid, $signature, opencart_settings(), 1709000000)->statusCode(), 'A committed retry is idempotent.');
    assertSameValue('paid', $store->findByExternalOrderId('oc_42_0')['status'], 'Only successfully applied payment is final.');
    $paidWrites = array_filter($adapter->histories, static function ($row) { return $row['order_status_id'] === 5; });
    assertSameValue(1, count($paidWrites), 'Corrected payment must have exactly one paid native effect.');
}

function test_opencart_order_mutex_serializes_both_webhook_delivery_orders()
{
    foreach (array('confirming', 'paid') as $first) {
        $store = opencart_store_with_status('created');
        $adapter = new FakeOpenCartAdapter();
        $a = new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () { return opencart_paid_client(); });
        $b = new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () { return opencart_paid_client(); });
        $second = $first === 'paid' ? 'confirming' : 'paid';
        $bodyA = json_encode(opencart_invoice_event('evt_first', 'invoice.' . $first, $first));
        $bodyB = json_encode(opencart_invoice_event('evt_second', 'invoice.' . $second, $second));
        $adapter->beforeHistory = static function () use ($adapter, $b, $bodyB) {
            $adapter->beforeHistory = null;
            $blocked = $b->handle($bodyB, opencart_signed_header('whsec_sandbox', $bodyB, 1709000000), opencart_settings(), 1709000000);
            assertSameValue(409, $blocked->statusCode(), 'A second event cannot mutate between native guards and write.');
            assertSameValue(0, count($adapter->histories), 'Blocked delivery has no native effects.');
        };
        assertSameValue(200, $a->handle($bodyA, opencart_signed_header('whsec_sandbox', $bodyA, 1709000000), opencart_settings(), 1709000000)->statusCode(), 'The order owner completes.');
        assertSameValue(200, $b->handle($bodyB, opencart_signed_header('whsec_sandbox', $bodyB, 1709000000), opencart_settings(), 1709000000)->statusCode(), 'Busy delivery releases only its event and can retry.');
        assertSameValue('paid', $store->findByExternalOrderId('oc_42_0')['status'], 'Final snapshot survives either event order.');
        assertSameValue(5, $adapter->orders[42]['order_status_id'], 'Native order stays paid after either interleaving.');
        assertSameValue(1, count(array_filter($adapter->histories, static function ($row) { return $row['order_status_id'] === 5; })), 'One native paid transition.');
    }
}

function test_opencart_checkout_and_reconciler_use_the_callback_order_mutex()
{
    $store = opencart_store_with_status('created');
    $adapter = new FakeOpenCartAdapter();
    $adapter->beforeHistory = static function () use ($store, $adapter) {
        $adapter->beforeHistory = null;
        $noNetwork = static function () { throw new RuntimeException('Busy paths must not reach the API.'); };
        try {
            (new \PaymosOpenCart\GatewayCheckout($store, $adapter, $noNetwork))->start(42, opencart_settings());
            throw new RuntimeException('Checkout must not enter the callback order lock.');
        } catch (\Paymos\Exception\EventInProgressException $expected) {}
        assertSameValue(0, (new \PaymosOpenCart\Reconciler($store, $adapter, $noNetwork))->run(opencart_settings()), 'Reconcile skips a callback-owned order without native or API effects.');
    };
    $body = json_encode(opencart_invoice_event('evt_owner', 'invoice.paid', 'paid'));
    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () { return opencart_paid_client(); }))
        ->handle($body, opencart_signed_header('whsec_sandbox', $body, 1709000000), opencart_settings(), 1709000000);
    assertSameValue(200, $result->statusCode(), 'Callback completes after competitors leave its order alone.');
    assertSameValue(1, count($adapter->histories), 'Only the callback can apply native history.');
}

function test_opencart_callback_marks_order_paid_after_verified_webhook_and_reverse_lookup()
{
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'opencart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'oc_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_123',
        'status' => 'created',
        'renew_count' => 0,
    ));
    $adapter = new FakeOpenCartAdapter();
    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array(
                'external_id' => 'oc_42_0',
                'amount' => '100.00',
                'currency' => 'USD',
            ),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $body = json_encode(opencart_invoice_event('evt_paid', 'invoice.paid', 'paid'));
    $signature = opencart_signed_header('whsec_sandbox', $body, 1709000000);

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle($body, $signature, opencart_settings(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'verified webhook must return HTTP 200.');
    assertSameValue('paid', $store->findByExternalOrderId('oc_42_0')['status'], 'stored invoice status must be updated.');
    assertSameValue(1, count($transport->requests()), 'terminal webhook must reverse-verify invoice through API.');
    assertSameValue(5, $adapter->histories[0]['order_status_id'], 'paid event must use configured paid status id.');
}

function test_opencart_callback_does_not_roll_back_paid_order_on_late_cancel()
{
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'opencart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'oc_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_123',
        'status' => 'paid',
        'renew_count' => 0,
    ));
    $adapter = new FakeOpenCartAdapter();
    // Order is already at the configured paid status id (5).
    $adapter->orders[42] = opencart_order(array('order_status_id' => 5));

    // API still reports cancelled, so reverse-verify passes and the event reaches
    // the mapper — the roll-back guard must keep the paid order paid.
    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'cancelled',
            'is_test' => true,
            'order' => array('external_id' => 'oc_42_0', 'amount' => '100.00', 'currency' => 'USD'),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $body = json_encode(opencart_invoice_event('evt_late_cancel', 'invoice.cancelled', 'cancelled'));
    $signature = opencart_signed_header('whsec_sandbox', $body, 1709000000);

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle($body, $signature, opencart_settings(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'late cancel webhook must still return 200.');
    assertSameValue(0, count($adapter->histories), 'A final paid snapshot must not write stale native history.');
}

function test_opencart_callback_holds_for_manual_review_on_amount_mismatch()
{
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'opencart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'oc_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_123',
        'status' => 'created',
        'renew_count' => 0,
    ));
    $adapter = new FakeOpenCartAdapter();
    // Order total changed to 120.00 after the invoice was created for 100.00; order is Pending (1).
    $adapter->orders[42] = opencart_order(array('total' => '120.00', 'order_status_id' => 1));

    $apiPayload = json_encode(array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'paid',
        'is_test' => true,
        'order' => array('external_id' => 'oc_42_0', 'amount' => '100.00', 'currency' => 'USD'),
    ));
    $transport = new MockTransport(array(
        new HttpResponse(200, $apiPayload, array()),
        new HttpResponse(200, $apiPayload, array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $body = json_encode(opencart_invoice_event('evt_paid_mismatch', 'invoice.paid', 'paid'));
    $signature = opencart_signed_header('whsec_sandbox', $body, 1709000000);

    $processor = new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    });
    $result = $processor->handle($body, $signature, opencart_settings(), 1709000000);
    $retry = $processor->handle($body, $signature, opencart_settings(), 1709000000);

    assertSameValue(400, $result->statusCode(), 'An unapplied payment must stay retryable after local total correction.');
    assertSameValue(400, $retry->statusCode(), 'A retry while still mismatched remains retryable.');
    assertSameValue('created', $store->findByExternalOrderId('oc_42_0')['status'], 'An observed payment is not a successfully applied final snapshot.');
    assertSameValue(1, count($adapter->histories), 'Repeated mismatch retries must deduplicate identical review notes.');
    assertSameValue(1, $adapter->histories[0]['order_status_id'], 'amount mismatch must keep the current order status (1), never move to Processing/confirming (2) or paid (5).');
    assertTrueValue($adapter->histories[0]['override'], 'manual review note must pass override=true.');
}

function test_opencart_callback_rejects_environment_mismatch()
{
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'opencart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'oc_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_123',
        'status' => 'created',
        'renew_count' => 0,
    ));
    $body = json_encode(opencart_invoice_event('evt_live', 'invoice.paid', 'paid', array(
        'data' => array('is_test' => false),
    )));
    $signature = opencart_signed_header('whsec_live', $body, 1709000000);
    $adapter = new FakeOpenCartAdapter();

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () {
        throw new RuntimeException('client must not be called after environment mismatch.');
    }))->handle($body, $signature, opencart_settings(), 1709000000);

    assertSameValue(400, $result->statusCode(), 'environment mismatch must fail processing.');
    assertSameValue(0, count($adapter->histories), 'environment mismatch must not mutate order status.');
}

function test_opencart_callback_is_idempotent_for_duplicate_events()
{
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'opencart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'oc_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_123',
        'status' => 'created',
        'renew_count' => 0,
    ));
    $adapter = new FakeOpenCartAdapter();
    $eventStore = new InMemoryEventStore();
    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array(
                'external_id' => 'oc_42_0',
                'amount' => '100.00',
                'currency' => 'USD',
            ),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $processor = new CallbackProcessor($adapter, $store, $eventStore, static function () use ($client) {
        return $client;
    });
    $body = json_encode(opencart_invoice_event('evt_dup', 'invoice.paid', 'paid'));
    $signature = opencart_signed_header('whsec_sandbox', $body, 1709000000);

    $first = $processor->handle($body, $signature, opencart_settings(), 1709000000);
    $second = $processor->handle($body, $signature, opencart_settings(), 1709000000);

    assertSameValue(200, $first->statusCode(), 'first webhook must pass.');
    assertSameValue(200, $second->statusCode(), 'duplicate webhook must return HTTP 200.');
    assertTrueValue($second->isDuplicate(), 'duplicate webhook must be flagged.');
    assertSameValue(1, count($adapter->histories), 'duplicate webhook must not add a second history row.');
}

function test_opencart_callback_completes_a_converted_order_currency_payment()
{
    // BUG-086, callback half: the amount guard must compare the snapshot with
    // the order total in the ORDER currency. Comparing 108.00 USD with the
    // base-currency 100.0000 would hold every foreign-currency order.
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'opencart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'oc_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '108.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_123',
        'status' => 'awaiting_client',
        'renew_count' => 0,
    ));
    $adapter = new FakeOpenCartAdapter();
    $adapter->orders[42] = opencart_order(array('total' => '100.0000', 'currency_code' => 'USD', 'currency_value' => '1.08000000'));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'status' => 'paid',
            'is_test' => true,
            'order' => array('external_id' => 'oc_42_0', 'amount' => '108.00', 'currency' => 'USD'),
        )), array()),
    )));
    $body = json_encode(opencart_invoice_event('evt_paid_usd', 'invoice.paid', 'paid', array(
        'data' => array('order' => array('amount' => '108.00')),
    )));

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle($body, opencart_signed_header('whsec_sandbox', $body, 1709000000), opencart_settings(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'the paid webhook must be accepted.');
    assertSameValue(5, $adapter->histories[0]['order_status_id'], 'a matching converted amount must mark the order paid, not hold it.');
}

/**
 * @param string $rowStatus
 */
function opencart_store_with_status($rowStatus)
{
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'opencart_order_id' => 42,
        'paymos_invoice_id' => 'inv_123',
        'external_order_id' => 'oc_42_0',
        'environment' => 'sandbox',
        'project_id' => 'prj_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_123',
        'status' => $rowStatus,
        'renew_count' => 0,
    ));

    return $store;
}

function test_opencart_callback_ignores_a_stale_event_after_a_failed_invoice()
{
    // BUG-135: the invoice ended underpaid, the order is Failed (10). A delayed
    // underpaid_waiting must not move it back to Pending.
    $store = opencart_store_with_status('underpaid');
    $adapter = new FakeOpenCartAdapter();
    $adapter->orders[42] = opencart_order(array('order_status_id' => 10));
    $body = json_encode(opencart_invoice_event('evt_stale', 'invoice.underpaid_waiting', 'underpaid_waiting'));

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore()))
        ->handle($body, opencart_signed_header('whsec_sandbox', $body, 1709000000), opencart_settings(), 1709000000);

    assertSameValue(200, $result->statusCode(), 'a stale event is acknowledged, not retried.');
    assertSameValue(0, count($adapter->histories), 'a stale event after a final status must not change the order.');
    assertSameValue('underpaid', $store->findByExternalOrderId('oc_42_0')['status'], 'the final status must stay recorded.');
}

function test_opencart_callback_ignores_a_stale_confirming_after_the_merchant_moved_a_paid_order_on()
{
    // The invoice is paid and the merchant has moved the order past the paid
    // status (Shipped, 3). The paid-status guard no longer recognises it; the
    // recorded final invoice status must.
    $store = opencart_store_with_status('paid');
    $adapter = new FakeOpenCartAdapter();
    $adapter->orders[42] = opencart_order(array('order_status_id' => 3));
    $body = json_encode(opencart_invoice_event('evt_stale_confirming', 'invoice.confirming', 'confirming'));

    (new CallbackProcessor($adapter, $store, new InMemoryEventStore()))
        ->handle($body, opencart_signed_header('whsec_sandbox', $body, 1709000000), opencart_settings(), 1709000000);

    assertSameValue(0, count($adapter->histories), 'a stale confirming must not pull a shipped order back to Processing.');
    assertSameValue('paid', $store->findByExternalOrderId('oc_42_0')['status'], 'the final status must stay recorded.');
}

function test_opencart_callback_answers_409_while_the_event_is_still_being_processed()
{
    // BUG-103: another delivery of this event holds the lock (a slow reverse
    // verification). A 200 "duplicate" would mark the event delivered — and
    // OpenCart has no reconciler cron to pick it up if that delivery fails.
    $store = opencart_store_with_status('awaiting_client');
    $adapter = new FakeOpenCartAdapter();
    $events = new InMemoryEventStore();
    assertTrueValue($events->remember('evt_inflight', 604800), 'the first delivery holds the lock.');

    $body = json_encode(opencart_invoice_event('evt_inflight', 'invoice.paid', 'paid'));
    $result = (new CallbackProcessor($adapter, $store, $events))
        ->handle($body, opencart_signed_header('whsec_sandbox', $body, 1709000000), opencart_settings(), 1709000000);

    assertSameValue(409, $result->statusCode(), 'an event still in flight must be answered non-2xx so the server retries.');
    assertFalseValue($result->isDuplicate(), 'an event in flight is not a duplicate.');
    assertFalseValue($events->remember('evt_inflight', 604800), 'the retry must not release the lock the first delivery still holds.');
    assertSameValue(0, count($adapter->histories), 'nothing may be applied while the event is in flight.');
}

function test_opencart_callback_blocks_sandbox_settlement_when_active_mode_is_live()
{
    $store = opencart_store_with_status('created');
    $adapter = new FakeOpenCartAdapter();
    $adapter->orders[42] = opencart_order(array('order_status_id' => 1));
    $events = new InMemoryEventStore();
    $processor = new CallbackProcessor($adapter, $store, $events, static function () {
        throw new RuntimeException('Cross-env mismatch must block before reverse verification.');
    });

    $liveSettings = opencart_settings(array('payment_paymos_mode' => 'live'));
    $body = json_encode(opencart_invoice_event('evt_sbx_in_live', 'invoice.paid', 'paid'));
    $sig = opencart_signed_header('whsec_sandbox', $body, 1709000000);

    $first = $processor->handle($body, $sig, $liveSettings, 1709000000);
    assertSameValue(200, $first->statusCode(), 'Sandbox paid while active mode is live must return non-5xx 200.');
    assertContainsValue('environment_mismatch', $first->body(), 'Response body must identify environment_mismatch.');
    assertSameValue('created', $store->findByExternalOrderId('oc_42_0')['status'], 'Snapshot must remain non-paid.');
    $paidWrites = array_filter($adapter->histories, static function ($row) { return $row['order_status_id'] === 5; });
    assertSameValue(0, count($paidWrites), 'Sandbox paid in live mode must NEVER transition order to paid (5).');
    assertSameValue(1, count($adapter->histories), 'Manual-review note must be written once.');
    assertSameValue(1, $adapter->histories[0]['order_status_id'], 'Review note must preserve current order status (1).');
    assertTrueValue($adapter->histories[0]['override'], 'Review note must pass override=true.');
    assertContainsValue('sandbox', $adapter->histories[0]['comment'], 'Review note must identify attempt environment.');
    assertContainsValue('live', $adapter->histories[0]['comment'], 'Review note must identify active environment.');

    // Duplicate redelivery is deduplicated cleanly; a second distinct paid_over event does not duplicate the review note.
    $retry = $processor->handle($body, $sig, $liveSettings, 1709000000);
    assertSameValue(200, $retry->statusCode(), 'Retry of committed mismatch event must return 200.');
    assertTrueValue($retry->isDuplicate(), 'Retry must be flagged duplicate.');

    $paidOver = json_encode(opencart_invoice_event('evt_sbx_over_in_live', 'invoice.paid_over', 'paid_over'));
    $overRes = $processor->handle($paidOver, opencart_signed_header('whsec_sandbox', $paidOver, 1709000000), $liveSettings, 1709000000);
    assertSameValue(200, $overRes->statusCode(), 'Second paid_over mismatch must return 200.');
    assertSameValue(1, count($adapter->histories), 'Identical environment mismatch review note must be idempotent.');

    // Non-settlement sandbox event while mode=live must not touch order history or snapshot.
    $confirming = json_encode(opencart_invoice_event('evt_sbx_conf_in_live', 'invoice.confirming', 'confirming'));
    $confRes = $processor->handle($confirming, opencart_signed_header('whsec_sandbox', $confirming, 1709000000), $liveSettings, 1709000000);
    assertSameValue(200, $confRes->statusCode(), 'Non-settlement mismatch must return 200.');
    assertSameValue(1, count($adapter->histories), 'Non-settlement mismatch must not add order history.');
    assertSameValue('created', $store->findByExternalOrderId('oc_42_0')['status'], 'Non-settlement mismatch must not update snapshot.');
}

function test_opencart_callback_holds_live_settlement_when_active_mode_is_sandbox()
{
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'opencart_order_id' => 42,
        'paymos_invoice_id' => 'inv_live_42',
        'external_order_id' => 'oc_42_0',
        'environment' => 'live',
        'project_id' => 'prj_live_123',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_live_42',
        'status' => 'created',
        'renew_count' => 0,
    ));
    $adapter = new FakeOpenCartAdapter();
    $adapter->orders[42] = opencart_order(array('order_status_id' => 1));

    $body = json_encode(opencart_invoice_event('evt_live_in_sbx', 'invoice.paid', 'paid', array(
        'data' => array(
            'invoice_id' => 'inv_live_42',
            'project_id' => 'prj_live_123',
            'is_test' => false,
        ),
    )));
    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore()))->handle(
        $body,
        opencart_signed_header('whsec_live', $body, 1709000000),
        opencart_settings(array('payment_paymos_mode' => 'sandbox')),
        1709000000
    );

    assertSameValue(200, $result->statusCode(), 'Live payment during sandbox mode must return non-5xx 200.');
    assertContainsValue('environment_mismatch', $result->body(), 'Response must indicate environment_mismatch.');
    assertSameValue('created', $store->findByExternalOrderId('oc_42_0')['status'], 'Live snapshot must stay open, not overwritten to paid or failed.');
    assertSameValue(1, count($adapter->histories), 'Live-in-sandbox must record one manual-review note.');
    assertSameValue(1, $adapter->histories[0]['order_status_id'], 'Live-in-sandbox must not transition to paid (5) or failed (10).');
    assertContainsValue('inv_live_42', $adapter->histories[0]['comment'], 'Review note must name live Paymos invoice.');
}

function test_opencart_callback_rejects_missing_null_and_non_boolean_is_test()
{
    $cases = array(
        'missing' => '__MISSING__',
        'null' => null,
        'string_true' => 'true',
        'string_false' => 'false',
        'int_one' => 1,
        'int_zero' => 0,
    );

    foreach ($cases as $label => $badValue) {
        $store = opencart_store_with_status('created');
        $adapter = new FakeOpenCartAdapter();
        $event = opencart_invoice_event('evt_istest_' . $label, 'invoice.paid', 'paid');
        if ($badValue === '__MISSING__') {
            unset($event['data']['is_test']);
        } else {
            $event['data']['is_test'] = $badValue;
        }
        $body = json_encode($event);

        $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () {
            throw new RuntimeException('Strict is_test must fail before API call.');
        }))->handle($body, opencart_signed_header('whsec_sandbox', $body, 1709000000), opencart_settings(), 1709000000);

        assertSameValue(400, $result->statusCode(), $label . ': invalid/missing is_test must fail closed with 400.');
        assertSameValue(0, count($adapter->histories), $label . ': invalid/missing is_test must not mutate order history.');
        assertSameValue('created', $store->findByExternalOrderId('oc_42_0')['status'], $label . ': snapshot must remain unchanged.');
    }
}

function test_opencart_callback_accepts_dashboard_refund_with_200_dedup_and_idempotent_audit_note()
{
    $f = opencart_refund_fixture();
    $events = new InMemoryEventStore();
    $processor = new CallbackProcessor($f['native'], $f['invoices'], $events, $f['factory'], $f['adapter']);

    $payload = array(
        'event_id' => 'evt_oc_dash_refund_1',
        'event_type' => 'withdrawal.completed',
        'version' => 1,
        'occurred_at' => 1709000000,
        'data' => array(
            'type' => 'refund',
            'withdrawal_id' => 'wd_dash_oc_1',
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'is_test' => true,
            'status' => 'completed',
            'external_order_id' => 'dashboard_ext_1',
        ),
    );
    $body = json_encode($payload);
    $sig = opencart_signed_header('whsec_sandbox', $body, 1709000000);

    $first = $processor->handle($body, $sig, $f['settings'], 1709000000);
    assertSameValue(200, $first->statusCode(), 'Dashboard refund webhook must return HTTP 200 OK instead of 400.');
    assertFalseValue($first->isDuplicate(), 'First delivery is not a duplicate.');
    assertSameValue(1, count($f['native']->calls), 'Dashboard refund must record one audit history note on order 42.');
    assertSameValue(5, $f['native']->calls[0][1], 'Dashboard refund must preserve order status without money/stock movement.');
    assertContainsValue('[paymos-dashboard-refund:wd_dash_oc_1]', $f['native']->calls[0][2], 'Audit note must include Dashboard refund marker.');
    assertSameValue(0, count($f['server']->requests), 'Dashboard refund must perform zero API requests.');
    assertSameValue(0, count($f['db']->tables['paymos_refund_intent']), 'Dashboard refund must create zero local refund intents.');

    $second = $processor->handle($body, $sig, $f['settings'], 1709000000);
    assertSameValue(200, $second->statusCode(), 'Redelivery must return HTTP 200 OK.');
    assertTrueValue($second->isDuplicate(), 'Committed Dashboard refund must deduplicate on redelivery.');
    assertSameValue(1, count($f['native']->calls), 'Redelivery must not duplicate audit history note.');

    // A second distinct event for the same withdrawal_id also succeeds with 200 and no duplicate order note.
    $payload['event_id'] = 'evt_oc_dash_refund_2';
    $payload['event_type'] = 'withdrawal.processing';
    $body2 = json_encode($payload);
    $third = $processor->handle($body2, opencart_signed_header('whsec_sandbox', $body2, 1709000000), $f['settings'], 1709000000);
    assertSameValue(200, $third->statusCode(), 'Distinct event for same Dashboard withdrawal returns 200 OK.');
    assertSameValue(1, count($f['native']->calls), 'Audit note must be idempotent per withdrawal_id across event types.');

    // Mismatched is_test or malformed ID fails closed with 400 and does NOT commit dedup.
    $badEnv = $payload;
    $badEnv['event_id'] = 'evt_oc_dash_bad_env';
    $badEnv['data']['is_test'] = false;
    $badEnvBody = json_encode($badEnv);
    $badEnvSig = opencart_signed_header('whsec_sandbox', $badEnvBody, 1709000000);
    assertSameValue(400, $processor->handle($badEnvBody, $badEnvSig, $f['settings'], 1709000000)->statusCode(), 'Mismatched is_test must return 400.');
    assertSameValue(400, $processor->handle($badEnvBody, $badEnvSig, $f['settings'], 1709000000)->statusCode(), 'Rejected mismatch must not commit dedup.');

    $badId = $payload;
    $badId['event_id'] = 'evt_oc_dash_bad_id';
    $badId['data']['withdrawal_id'] = 'bad id/1';
    $badIdBody = json_encode($badId);
    assertSameValue(400, $processor->handle($badIdBody, opencart_signed_header('whsec_sandbox', $badIdBody, 1709000000), $f['settings'], 1709000000)->statusCode(), 'Malformed withdrawal_id must return 400.');
}

function test_opencart_callback_terminal_order_guard_blocks_all_actions_and_deduplicates_paid_note()
{
    foreach (array('cancelled' => 7, 'failed' => 10) as $label => $terminalStatusId) {
        $store = opencart_store_with_status('created');
        $adapter = new FakeOpenCartAdapter();
        $adapter->orders[42] = opencart_order(array('order_status_id' => $terminalStatusId));
        $events = new InMemoryEventStore();

        // 1. Non-terminal mid-flight events: confirming, awaiting_payment, underpaid_waiting.
        $noApiProcessor = new CallbackProcessor($adapter, $store, $events, static function () {
            throw new RuntimeException('Mid-flight events must not call Paymos API.');
        });
        foreach (array(
            array('evt_oc_term_conf_' . $label, 'invoice.confirming', 'confirming'),
            array('evt_oc_term_await_' . $label, 'invoice.awaiting_payment', 'awaiting_payment'),
            array('evt_oc_term_uw_' . $label, 'invoice.underpaid_waiting', 'underpaid_waiting'),
        ) as $spec) {
            $body = json_encode(opencart_invoice_event($spec[0], $spec[1], $spec[2]));
            $res = $noApiProcessor->handle($body, opencart_signed_header('whsec_sandbox', $body, 1709000000), opencart_settings(), 1709000000);
            assertSameValue(200, $res->statusCode(), $label . '/' . $spec[1] . ': returns HTTP 200.');
            assertSameValue(0, count($adapter->histories), $label . '/' . $spec[1] . ': skips addOrderHistory().');
            assertSameValue($terminalStatusId, $adapter->orders[42]['order_status_id'], $label . '/' . $spec[1] . ': preserves terminal status.');
            assertSameValue('created', $store->findByExternalOrderId('oc_42_0')['status'], $label . '/' . $spec[1] . ': snapshot remains open.');
        }

        // 2. Cross-terminal cancel and fail actions also skip addOrderHistory().
        foreach (array(
            array('evt_oc_term_cancel_' . $label, 'invoice.cancelled', 'cancelled'),
            array('evt_oc_term_fail_' . $label, 'invoice.underpaid', 'underpaid'),
        ) as $spec) {
            $termClient = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
                new HttpResponse(200, json_encode(opencart_invoice_event('unused', $spec[1], $spec[2])['data']), array()),
            )));
            $termProcessor = new CallbackProcessor($adapter, $store, $events, static function () use ($termClient) {
                return $termClient;
            });
            $body = json_encode(opencart_invoice_event($spec[0], $spec[1], $spec[2]));
            $res = $termProcessor->handle($body, opencart_signed_header('whsec_sandbox', $body, 1709000000), opencart_settings(), 1709000000);
            assertSameValue(200, $res->statusCode(), $label . '/' . $spec[1] . ': returns HTTP 200.');
            assertSameValue(0, count($adapter->histories), $label . '/' . $spec[1] . ': skips addOrderHistory().');
            assertSameValue($terminalStatusId, $adapter->orders[42]['order_status_id'], $label . '/' . $spec[1] . ': preserves terminal status.');
        }

        // 3. paid after confirming must NOT reopen to paid (5), records one internal audit note (override=true),
        //    preserves $terminalStatusId, skips invoiceStore->updateStatus(), and returns HTTP 200.
        $paidProcessor = new CallbackProcessor($adapter, $store, $events, static function () {
            return opencart_paid_client();
        });
        $paidBody = json_encode(opencart_invoice_event('evt_oc_term_paid_' . $label, 'invoice.paid', 'paid'));
        $paidSig = opencart_signed_header('whsec_sandbox', $paidBody, 1709000000);
        $paidRes = $paidProcessor->handle($paidBody, $paidSig, opencart_settings(), 1709000000);

        assertSameValue(200, $paidRes->statusCode(), $label . ': paid on terminal order returns HTTP 200 without throwing.');
        assertSameValue($terminalStatusId, $adapter->orders[42]['order_status_id'], $label . ': order stays in terminal status (never paid 5).');
        assertSameValue('created', $store->findByExternalOrderId('oc_42_0')['status'], $label . ': snapshot skips updateStatus() and stays non-paid.');
        assertSameValue(1, count($adapter->histories), $label . ': writes exactly one internal audit note.');
        assertSameValue($terminalStatusId, $adapter->histories[0]['order_status_id'], $label . ': audit note preserves current terminal status.');
        assertFalseValue($adapter->histories[0]['notify'], $label . ': audit note does not email customer.');
        assertTrueValue($adapter->histories[0]['override'], $label . ': audit note passes override=true.');
        assertContainsValue('inv_123', $adapter->histories[0]['comment'], $label . ': audit note names invoice.');
        assertContainsValue('manual review', $adapter->histories[0]['comment'], $label . ': audit note flags manual review.');

        // 4. Redelivery of the same event_id deduplicates cleanly.
        $paidDup = $paidProcessor->handle($paidBody, $paidSig, opencart_settings(), 1709000000);
        assertSameValue(200, $paidDup->statusCode(), $label . ': redelivery returns HTTP 200.');
        assertTrueValue($paidDup->isDuplicate(), $label . ': dedup was committed.');
        assertSameValue(1, count($adapter->histories), $label . ': redelivery adds no duplicate note.');

        // 5. Distinct paid_over event deduplicates via hasOrderHistoryNote().
        $paidOverProcessor = new CallbackProcessor($adapter, $store, $events, static function () {
            return new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
                new HttpResponse(200, json_encode(opencart_invoice_event('unused', 'invoice.paid_over', 'paid_over')['data']), array()),
            )));
        });
        $paidOverBody = json_encode(opencart_invoice_event('evt_oc_term_paid_over_' . $label, 'invoice.paid_over', 'paid_over'));
        $paidOverRes = $paidOverProcessor->handle($paidOverBody, opencart_signed_header('whsec_sandbox', $paidOverBody, 1709000000), opencart_settings(), 1709000000);
        assertSameValue(200, $paidOverRes->statusCode(), $label . ': distinct paid_over returns HTTP 200.');
        assertSameValue(1, count($adapter->histories), $label . ': hasOrderHistoryNote() deduplicates audit note.');
        assertSameValue($terminalStatusId, $adapter->orders[42]['order_status_id'], $label . ': terminal status stays intact.');
        assertSameValue('created', $store->findByExternalOrderId('oc_42_0')['status'], $label . ': snapshot stays non-paid.');
    }

    // Edge cases: status 0, pending (1), and misconfigured cancelled == pending must NOT block normal settlement.
    foreach (array(
        'status_zero' => array('order_status_id' => 0, 'settings' => array()),
        'status_pending' => array('order_status_id' => 1, 'settings' => array()),
        'cancelled_equals_pending' => array('order_status_id' => 1, 'settings' => array('payment_paymos_cancelled_status_id' => '1')),
    ) as $caseLabel => $cfg) {
        $store = opencart_store_with_status('created');
        $adapter = new FakeOpenCartAdapter();
        $adapter->orders[42] = opencart_order(array('order_status_id' => $cfg['order_status_id']));
        $processor = new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () {
            return opencart_paid_client();
        });
        $body = json_encode(opencart_invoice_event('evt_oc_edge_' . $caseLabel, 'invoice.paid', 'paid'));
        $res = $processor->handle($body, opencart_signed_header('whsec_sandbox', $body, 1709000000), opencart_settings($cfg['settings']), 1709000000);
        assertSameValue(200, $res->statusCode(), $caseLabel . ': normal paid succeeds with HTTP 200.');
        assertSameValue(5, $adapter->orders[42]['order_status_id'], $caseLabel . ': order transitions to paid (5).');
        assertSameValue('paid', $store->findByExternalOrderId('oc_42_0')['status'], $caseLabel . ': snapshot updates to paid.');
    }

    // Cancelled order with modified total still returns HTTP 200 (not 400 retry storm) and preserves cancelled status.
    $mmStore = opencart_store_with_status('created');
    $mmAdapter = new FakeOpenCartAdapter();
    $mmAdapter->orders[42] = opencart_order(array('order_status_id' => 7, 'total' => '150.00'));
    $mmBody = json_encode(opencart_invoice_event('evt_oc_cancel_mm', 'invoice.paid', 'paid'));
    $mmRes = (new CallbackProcessor($mmAdapter, $mmStore, new InMemoryEventStore(), static function () {
        return opencart_paid_client();
    }))->handle($mmBody, opencart_signed_header('whsec_sandbox', $mmBody, 1709000000), opencart_settings(), 1709000000);
    assertSameValue(200, $mmRes->statusCode(), 'Cancelled order with modified total returns HTTP 200 without retry storm.');
    assertSameValue(7, $mmAdapter->orders[42]['order_status_id'], 'Cancelled order stays cancelled (7).');
    assertSameValue(1, count($mmAdapter->histories), 'Records one internal audit note.');
}
