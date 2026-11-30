<?php

declare(strict_types=1);

use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Webhook\InMemoryEventStore;
use PaymosOpenCart\CallbackProcessor;
use PaymosOpenCart\InMemoryInvoiceStore;

// invoice-late-payment: a paid_late event on an invoice whose row holds a FINAL status (expired)
// reverse-verifies against Merchant API, re-asserts the order's CURRENT status with the late fact
// as the comment — an OpenCart note with override=true, not a transition — and a sequential
// duplicate (distinct event id) stays silent.

function opencart_late_store()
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
        'status' => 'expired',
        'renew_count' => 0,
    ));

    return $store;
}

function opencart_paid_late_body($eventId)
{
    return json_encode(opencart_invoice_event($eventId, 'invoice.paid_late', 'expired', array(
        'data' => array('paid_late_at' => 1777978800),
    )));
}

function opencart_paid_late_client(array $overrides = array())
{
    $invoice = array_replace_recursive(array(
        'invoice_id' => 'inv_123',
        'project_id' => 'prj_123',
        'status' => 'expired',
        'is_test' => true,
        'paid_late_at' => 1777978800,
        'order' => array(
            'external_id' => 'oc_42_0',
            'amount' => '100.00',
            'currency' => 'USD',
        ),
    ), $overrides);
    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode($invoice), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);

    return array($client, $transport);
}

function test_opencart_paid_late_notes_with_current_status_and_changes_nothing()
{
    $store = opencart_late_store();
    $adapter = new FakeOpenCartAdapter();
    $adapter->orders[42] = array('order_id' => 42, 'order_status_id' => 7, 'total' => '100.00', 'currency' => 'USD');
    $body = opencart_paid_late_body('evt_late_1');
    $signature = opencart_signed_header('whsec_sandbox', $body, 1709000000);
    list($client, $transport) = opencart_paid_late_client();

    $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
        return $client;
    }))->handle(
        $body,
        $signature,
        opencart_settings(),
        1709000000
    );

    assertSameValue(1, count($transport->requests()), 'paid_late must reverse-verify the invoice via Merchant API.');
    assertSameValue(1, count($adapter->histories), 'paid_late must add exactly one order-history entry.');
    assertSameValue(7, $adapter->histories[0]['order_status_id'], 'the history entry keeps the CURRENT status — not a transition.');
    assertFalseValue($adapter->histories[0]['notify'], 'the note never notifies the customer.');
    assertTrueValue($adapter->histories[0]['override'], 'the internal note passes override=true.');
    assertTrueValue(
        strpos($adapter->histories[0]['comment'], 'finished paying for this order after the invoice closed') !== false,
        'the comment names the late fact.'
    );
    assertSameValue('evt_late_1', $store->findByExternalOrderId('oc_42_0')['paid_late_noted'], 'marker records the event id.');
    assertSameValue('expired', $store->findByExternalOrderId('oc_42_0')['status'], 'row status stays final.');
    assertTrueValue($result->statusCode() === 200 || $result->statusCode() === 204, 'the note outcome acknowledges.');
}

function test_opencart_paid_late_sequential_duplicate_is_silent()
{
    $store = opencart_late_store();
    $adapter = new FakeOpenCartAdapter();
    $adapter->orders[42] = array('order_id' => 42, 'order_status_id' => 7, 'total' => '100.00', 'currency' => 'USD');
    $eventStore = new InMemoryEventStore();
    list($client, $transport) = opencart_paid_late_client();
    $processor = new CallbackProcessor($adapter, $store, $eventStore, static function () use ($client) {
        return $client;
    });

    foreach (array('evt_late_1', 'evt_late_2') as $eventId) {
        $body = opencart_paid_late_body($eventId);
        $processor->handle(
            $body,
            opencart_signed_header('whsec_sandbox', $body, 1709000000),
            opencart_settings(),
            1709000000
        );
    }

    assertSameValue(1, count($transport->requests()), 'duplicate paid_late after marker does not re-call Merchant API.');
    assertSameValue(1, count($adapter->histories), 'a sequential duplicate must not note twice.');
}

function test_opencart_paid_late_rejects_unverified_or_mismatched_reverse_lookup()
{
    foreach (array(
        'open_status' => array('status' => 'awaiting_client'),
        'wrong_environment' => array('is_test' => false),
        'wrong_invoice_id' => array('invoice_id' => 'inv_other'),
    ) as $label => $overrides) {
        $store = opencart_late_store();
        $adapter = new FakeOpenCartAdapter();
        $adapter->orders[42] = array('order_id' => 42, 'order_status_id' => 7, 'total' => '100.00', 'currency' => 'USD');
        $body = opencart_paid_late_body('evt_late_bad_' . $label);
        $signature = opencart_signed_header('whsec_sandbox', $body, 1709000000);
        list($client, $transport) = opencart_paid_late_client($overrides);

        $result = (new CallbackProcessor($adapter, $store, new InMemoryEventStore(), static function () use ($client) {
            return $client;
        }))->handle($body, $signature, opencart_settings(), 1709000000);

        assertSameValue(1, count($transport->requests()), $label . ': reverse lookup must run.');
        assertSameValue(400, $result->statusCode(), $label . ': failed reverse verification must return 400.');
        assertSameValue(0, count($adapter->histories), $label . ': unverified paid_late must never write a note.');
        assertTrueValue(empty($store->findByExternalOrderId('oc_42_0')['paid_late_noted']), $label . ': marker stays unset.');
    }
}
