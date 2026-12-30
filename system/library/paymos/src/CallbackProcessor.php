<?php

declare(strict_types=1);

namespace PaymosOpenCart;

use Paymos\Client;
use Paymos\Exception\ApiException;
use Paymos\Exception\DuplicateEventException;
use Paymos\Exception\EventInProgressException;
use Paymos\Exception\SignatureMismatchException;
use Paymos\Exception\TimestampSkewException;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\InvoiceReverseVerifier;
use Paymos\Plugin\StatusMapper;
use Paymos\Webhook\EventStoreInterface;
use Paymos\Webhook\MultiEnvironmentWebhookVerifier;
use Paymos\Webhook\WebhookEvent;

final class CallbackProcessor
{
    /** @var OpenCartAdapterInterface */
    private $opencart;

    /** @var InvoiceStoreInterface */
    private $invoiceStore;

    /** @var EventStoreInterface */
    private $eventStore;

    /** @var callable|null */
    private $clientFactory;

    /** @var RefundAdapter|callable|null */
    private $refundAdapter;

    /**
     * @param RefundAdapter|callable|null $refundAdapter
     */
    public function __construct(
        OpenCartAdapterInterface $opencart,
        InvoiceStoreInterface $invoiceStore,
        EventStoreInterface $eventStore,
        ?callable $clientFactory = null,
        $refundAdapter = null
    ) {
        if ($refundAdapter !== null && !($refundAdapter instanceof RefundAdapter) && !is_callable($refundAdapter)) {
            throw new \InvalidArgumentException('Refund adapter must be a RefundAdapter, callable factory, or null.');
        }
        $this->opencart = $opencart;
        $this->invoiceStore = $invoiceStore;
        $this->eventStore = $eventStore;
        $this->clientFactory = $clientFactory;
        $this->refundAdapter = $refundAdapter;
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function handle($rawBody, $signatureHeader, array $settings, $now = null)
    {
        $reserved = false;
        try {
            $config = Config::fromSettings($settings);
            $verified = (new MultiEnvironmentWebhookVerifier($config->webhookSecrets(), $this->eventStore))
                ->process($signatureHeader, $rawBody, $now);
            $reserved = true;
            $environment = $verified->environment();
            $event = $verified->event();

            if (!$event->isInvoiceEvent()) {
                $data = $event->toArray()['data'] ?? array();
                if (strpos(strtolower($event->type()), 'withdrawal.') === 0 && is_array($data)
                    && (($data['type'] ?? '') === 'refund' || $event->invoiceId() !== '')) {
                    $refundAdapter = $this->resolveRefundAdapter();
                    if ($refundAdapter === null) {
                        throw new \RuntimeException('refund_adapter_unavailable');
                    }
                    $refundAdapter->callback($event, $environment);
                }
                $this->commitEvent();
                return new CallbackResult(200, 'OK');
            }

            $this->assertPayloadEnvironment($event, $environment);
            $mismatchOutcome = null;
            $this->applyVerifiedEvent($event, $environment, $settings, true, $mismatchOutcome);
            $this->commitEvent();

            if ($mismatchOutcome === 'manual_review') {
                return new CallbackResult(200, 'Manual review: environment_mismatch');
            }
            if ($mismatchOutcome === 'ignored') {
                return new CallbackResult(200, 'Ignored: environment_mismatch');
            }

            return new CallbackResult(200, 'OK');
        } catch (DuplicateEventException $e) {
            $this->opencart->log('Paymos duplicate webhook ignored.', array('duplicate' => true));
            return new CallbackResult(200, 'OK', true);
        } catch (EventInProgressException $e) {
            if ($reserved) { $this->releaseEvent(); }
            // Another delivery of this event holds the lock and has not finished.
            // Not a duplicate: a 2xx would mark it delivered even if that delivery
            // then fails. 409 makes the server retry; the lock is not ours to drop.
            $this->opencart->log('Paymos webhook is still being processed by another delivery.', array('in_progress' => true));
            return new CallbackResult(409, 'In progress');
        } catch (SignatureMismatchException $e) {
            return new CallbackResult(401, 'Bad signature');
        } catch (TimestampSkewException $e) {
            return new CallbackResult(401, 'Bad timestamp');
        } catch (EventStorageException $e) {
            // The reservation itself could not be written: not a concurrent
            // delivery (409) and not a payload problem (400). Nothing was reserved.
            $previous = $e->getPrevious();
            $this->opencart->log('Paymos webhook event could not be stored.', array(
                'error' => $previous !== null ? $previous->getMessage() : $e->getMessage(),
            ));
            return new CallbackResult(500, 'Storage error');
        } catch (\InvalidArgumentException $e) {
            if ($reserved) { $this->releaseEvent(); }
            $this->opencart->log('Paymos OpenCart configuration error.', array('error' => $e->getMessage()));
            return new CallbackResult(500, 'Configuration error');
        } catch (ApiException $e) {
            if ($reserved) { $this->releaseEvent(); }
            $this->opencart->log('Paymos API error during webhook processing.', array(
                'status' => $e->statusCode(),
                'error' => $e->getMessage(),
            ));
            if ($e->statusCode() === 429 || $e->statusCode() >= 500) {
                return new CallbackResult(503, 'Upstream unavailable');
            }
            return new CallbackResult(500, 'Upstream error');
        } catch (WebhookPayloadException $e) {
            if ($reserved) { $this->releaseEvent(); }
            $this->opencart->log('Paymos webhook processing failed.', array('error' => $e->getMessage()));
            return new CallbackResult(400, 'Processing failed');
        } catch (\RuntimeException $e) {
            if ($reserved) { $this->releaseEvent(); }
            $this->opencart->log('Paymos webhook processing failed.', array('error' => $e->getMessage()));
            return $this->classifyRuntimeException($e);
        } catch (\Throwable $e) {
            if ($reserved) { $this->releaseEvent(); }
            $this->opencart->log('Paymos webhook processing failed.', array('error' => $e->getMessage()));
            return new CallbackResult(500, 'Processing failed');
        }
    }

    private function resolveRefundAdapter(): ?RefundAdapter
    {
        if ($this->refundAdapter instanceof RefundAdapter) {
            return $this->refundAdapter;
        }
        if (is_callable($this->refundAdapter)) {
            $resolved = call_user_func($this->refundAdapter);
            if (!($resolved instanceof RefundAdapter)) {
                throw new \RuntimeException('refund_adapter_unavailable');
            }
            $this->refundAdapter = $resolved;
            return $resolved;
        }
        return null;
    }

    private function classifyRuntimeException(\RuntimeException $e): CallbackResult
    {
        if ($e instanceof \PDOException) {
            return new CallbackResult(500, 'Storage error');
        }

        $message = $e->getMessage();
        if ($message === 'refund_payment_busy') {
            return new CallbackResult(409, 'In progress');
        }

        if (strpos($message, 'Paymos HTTP error:') === 0) {
            return new CallbackResult(503, 'Upstream unavailable');
        }

        if (strpos($message, 'Webhook ') === 0
            || in_array($message, array(
                'refund_callback_scope_conflict',
                'refund_mapping_conflict',
                'refund_invoice_snapshot_conflict',
            ), true)) {
            return new CallbackResult(400, 'Processing failed');
        }

        return new CallbackResult(500, 'Processing failed');
    }

    /**
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $row
     * @param array<string, mixed> $settings
     */
    public function applyTrustedInvoice(array $invoice, array $row, array $settings, $now)
    {
        // Reconciler holds the shared order lock across GET and this native apply.
        $this->invoiceStore->assertLocked($row['opencart_order_id']);
        $invoiceId = $this->field($invoice, array('invoice_id'));
        $status = $this->field($invoice, array('status'));
        $event = new WebhookEvent(array(
            'event_id' => 'reconcile_' . $invoiceId . '_' . $status,
            'event_type' => $this->eventTypeForStatus($status),
            'occurred_at' => (int) $now,
            'data' => $invoice,
        ));

        $environment = isset($row['environment']) && is_scalar($row['environment']) ? (string) $row['environment'] : '';
        $this->assertPayloadEnvironment($event, $environment);

        return $this->applyLockedEventToOpenCart($event, $environment, $row, $settings, false);
    }

    /**
     * @param array<string, mixed> $settings
     * @param string|null $mismatchOutcome
     */
    private function applyVerifiedEvent(WebhookEvent $event, $environment, array $settings, $reverseVerify, &$mismatchOutcome = null)
    {
        $externalOrderId = $event->externalOrderId();
        if ($externalOrderId === '') {
            throw new WebhookPayloadException('Paymos webhook payload is missing external order id.');
        }

        $row = $this->invoiceStore->findByExternalOrderId($externalOrderId);
        if (!is_array($row)) {
            throw new WebhookPayloadException('Paymos OpenCart invoice snapshot was not found.');
        }

        return $this->applyEventToOpenCart($event, $environment, $row, $settings, $reverseVerify, $mismatchOutcome);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $settings
     * @param string|null $mismatchOutcome
     */
    private function applyEventToOpenCart(WebhookEvent $event, $environment, array $row, array $settings, $reverseVerify, &$mismatchOutcome = null)
    {
        return $this->invoiceStore->synchronized($row['opencart_order_id'], function () use ($event, $environment, $row, $settings, $reverseVerify, &$mismatchOutcome) {
            $fresh = $this->invoiceStore->findByExternalOrderId($event->externalOrderId());
            if (!is_array($fresh) || (int) $fresh['opencart_order_id'] !== (int) $row['opencart_order_id']) {
                throw new WebhookPayloadException('Paymos invoice snapshot changed while acquiring its lock.');
            }
            return $this->applyLockedEventToOpenCart($event, $environment, $fresh, $settings, $reverseVerify, $mismatchOutcome);
        });
    }

    private function applyLockedEventToOpenCart(WebhookEvent $event, $environment, array $row, array $settings, $reverseVerify, &$mismatchOutcome = null)
    {
        $config = Config::fromSettings($settings);
        $this->assertRowMatchesEvent($row, $event, $environment);

        $action = StatusMapper::invoiceAction($event->type(), $event->status());
        $activeEnvironment = $config->environment();
        if (!EnvironmentGuard::isSettlementAllowed($environment, $activeEnvironment)) {
            $note = EnvironmentGuard::mismatchNote($event->invoiceId(), $environment, $activeEnvironment);
            $isSettlement = ($action === StatusMapper::ACTION_PAYMENT_COMPLETE);
            $mismatchOutcome = $isSettlement ? 'manual_review' : 'ignored';

            $this->opencart->log(
                $isSettlement
                    ? 'Paymos blocked settlement due to environment mismatch.'
                    : 'Paymos ignored event due to environment mismatch.',
                array(
                    'reason' => 'environment_mismatch',
                    'invoice' => $event->invoiceId(),
                    'order_id' => (int) $row['opencart_order_id'],
                    'attempt_environment' => EnvironmentGuard::normalize($environment),
                    'active_environment' => EnvironmentGuard::normalize($activeEnvironment),
                    'event_type' => $event->type(),
                    'note' => $note,
                )
            );

            if ($isSettlement) {
                $order = $this->opencart->getOrder((int) $row['opencart_order_id']);
                if (count($order) > 0) {
                    $currentStatusId = (int) $this->scalar($order, 'order_status_id', $config->statusId('pending'));
                    if ($currentStatusId <= 0) {
                        $currentStatusId = $config->statusId('pending');
                    }
                    if (!$this->opencart->hasOrderHistoryNote((int) $row['opencart_order_id'], $note)) {
                        $this->opencart->addOrderHistory(
                            (int) $row['opencart_order_id'],
                            $currentStatusId,
                            $note,
                            false,
                            true
                        );
                    }
                }
            }

            return false;
        }
        if ($action !== StatusMapper::ACTION_NOTE_PAID_LATE
            && StatusMapper::isFinalStatus(isset($row['status']) ? (string) $row['status'] : '')) {
            return false;
        }
        if ($action === StatusMapper::ACTION_NOTE_PAID_LATE && !empty($row['paid_late_noted'])) {
            $this->opencart->log('Paymos paid-late note already recorded.', array(
                'invoice' => $event->invoiceId(),
            ));
            return false;
        }

        if ($reverseVerify && $this->requiresReverseVerify($event)) {
            $result = (new InvoiceReverseVerifier($this->client($environment, $settings)))->verify($event, array(
                'invoice_id' => (string) $row['paymos_invoice_id'],
                'project_id' => (string) $row['project_id'],
                'external_order_id' => (string) $row['external_order_id'],
                'amount' => (string) $row['amount'],
                'currency' => (string) $row['currency'],
                'environment' => (string) $environment,
            ));

            if (!$result->isVerified()) {
                throw new WebhookPayloadException('Paymos reverse verification failed: ' . $result->reason());
            }
        }

        $this->invoiceStore->assertLocked($row['opencart_order_id']);

        if ($action === StatusMapper::ACTION_IGNORE) {
            return false;
        }

        $order = $this->opencart->getOrder((int) $row['opencart_order_id']);
        if (count($order) === 0) {
            throw new WebhookPayloadException('OpenCart order for Paymos invoice snapshot was not found.');
        }

        // Roll-back guard: an out-of-order/redelivered webhook (a stale confirming,
        // a late cancelled/expired/underpaid after the order is already paid) must
        // never downgrade a paid order. Reverse-verify covers forgery, not delivery
        // order — this is the second line for that.
        $rowIsFinal = StatusMapper::isFinalStatus(isset($row['status']) ? (string) $row['status'] : '');
        if ($this->wouldRollBackPaidOrder($config, $order, $action)) {
            if (!$rowIsFinal) {
                $this->invoiceStore->updateStatus($event->invoiceId(), $event->status());
            }
            $this->opencart->addOrderHistory(
                (int) $row['opencart_order_id'],
                (int) $this->scalar($order, 'order_status_id', $config->statusId('paid')),
                'Paymos ignored a stale invoice status after payment completed. Invoice: ' . $event->invoiceId(),
                false,
                true
            );
            return false;
        }

        // Nothing leaves a final status on the server (Invoice.IsTerminal), so an
        // event that arrives after one is an out-of-order redelivery. The paid
        // guard above only knows the configured paid status: a Failed order, or a
        // paid one the merchant already moved on to Shipped/Complete, was pulled
        // back by a stale underpaid_waiting or confirming. The recorded invoice
        // status is what decides; it stays final.

        // invoice-late-payment: money crossed the invoice's total AFTER it closed. The order keeps
        // its decision — one order-history entry with the CURRENT status (a note, not a transition)
        // and a per-invoice marker in the row store, before the stale-after-final guard above (a
        // late event arrives after a terminal status by definition). addOrderHistory with the same
        // status id and notify=false, override=true is OpenCart's native internal note.
        if ($action === StatusMapper::ACTION_NOTE_PAID_LATE) {
            $this->opencart->addOrderHistory(
                (int) $row['opencart_order_id'],
                (int) $this->scalar($order, 'order_status_id', $config->statusId('paid')),
                'Paymos: the customer finished paying for this order after the invoice closed. Check stock, then fulfil the order manually or refund the payment. Invoice: '
                    . $event->invoiceId(),
                false,
                true
            );
            $row['paid_late_noted'] = $event->id() !== '' ? $event->id() : '1';
            $this->invoiceStore->save($row);
            return false;
        }

        if ($rowIsFinal) {
            $this->opencart->log('Paymos ignored an invoice status that arrived after a final one.', array(
                'invoice' => $event->invoiceId(),
                'final_status' => (string) $row['status'],
                'event_type' => $event->type(),
            ));
            return false;
        }

        // Terminal non-paid order status guard (R8-A4-08): placed strictly
        // after ACTION_NOTE_PAID_LATE and $rowIsFinal so late-payment notes on
        // expired/cancelled orders remain unaffected. Cancelled or failed
        // OpenCart orders must never be reopened by confirming/awaiting/cancel/
        // fail/paid webhooks.
        if ($this->isTerminalNonPaidOrderStatus($config, $order)) {
            $currentStatusId = (int) $this->scalar($order, 'order_status_id', '0');
            if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
                $note = 'Paymos: payment arrived for an order already in a terminal non-paid status (status #'
                    . $currentStatusId . '). Automatic reopen to paid was blocked; manual review required. Invoice: '
                    . $event->invoiceId();
                if (!$this->opencart->hasOrderHistoryNote((int) $row['opencart_order_id'], $note)) {
                    $this->opencart->addOrderHistory(
                        (int) $row['opencart_order_id'],
                        $currentStatusId,
                        $note,
                        false,
                        true
                    );
                }
                $this->opencart->log('Paymos blocked automatic paid transition for a terminal non-paid order.', array(
                    'order_id' => (int) $row['opencart_order_id'],
                    'invoice' => $event->invoiceId(),
                    'order_status_id' => $currentStatusId,
                    'event_type' => $event->type(),
                ));
                return false;
            }

            $this->opencart->log('Paymos ignored non-payment event for an order already in a terminal non-paid status.', array(
                'order_id' => (int) $row['opencart_order_id'],
                'invoice' => $event->invoiceId(),
                'order_status_id' => $currentStatusId,
                'event_type' => $event->type(),
            ));
            return false;
        }


        if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
            // The order total in the ORDER currency — the same conversion the
            // invoice was cut with (OrderAmount), never the base-currency `total`.
            $currentAmount = $this->opencart->orderAmount($order);
            $currentCurrency = strtoupper($this->scalar($order, 'currency_code', $row['currency']));
            if (!AmountGuard::isSafeToComplete(
                $row['amount'],
                $row['currency'],
                $currentAmount,
                $currentCurrency,
                $event->orderAmount(),
                $event->orderCurrency()
            )) {
                // Observation is not application. Keep the order's CURRENT status
                // (never move to Processing/confirming, which deducts stock), keep
                // the nonfinal snapshot retryable, and deduplicate review notes.
                $currentStatusId = (int) $this->scalar($order, 'order_status_id', $config->statusId('pending'));
                if ($currentStatusId <= 0) {
                    $currentStatusId = $config->statusId('pending');
                }
                $note = 'Paymos payment needs manual review. Invoice: ' . $event->invoiceId() . '. '
                    . AmountGuard::mismatchSummary(
                        $row['amount'],
                        $row['currency'],
                        $currentAmount,
                        $currentCurrency,
                        $event->orderAmount(),
                        $event->orderCurrency()
                    );
                if (!$this->opencart->hasOrderHistoryNote((int) $row['opencart_order_id'], $note)) {
                    $this->opencart->addOrderHistory(
                        (int) $row['opencart_order_id'],
                        $currentStatusId,
                        $note,
                        false,
                        true
                    );
                }
                throw new WebhookPayloadException('Paymos payment needs manual review before it can be applied.');
            }

            // A previous native write may have succeeded before the snapshot write
            // failed. Do not repeat stock/email/history effects on recovery.
            if ((int) $this->scalar($order, 'order_status_id', '0') === (int) $config->statusId('paid')) {
                $this->invoiceStore->updateStatus($event->invoiceId(), $event->status());
                return false;
            }
        }

        $statusId = $this->statusIdForAction($config, $action);
        $this->opencart->addOrderHistory(
            (int) $row['opencart_order_id'],
            $statusId,
            $this->commentForAction($action, $event),
            false
        );

        // Persist the snapshot status only after the order mutation succeeds, so a
        // failed addOrderHistory leaves the event for retry without the snapshot and
        // order state diverging.
        $this->invoiceStore->updateStatus($event->invoiceId(), $event->status());

        return $action === StatusMapper::ACTION_PAYMENT_COMPLETE;
    }

    /**
     * @param array<string, mixed> $order
     */
    private function wouldRollBackPaidOrder(Config $config, array $order, $action)
    {
        $paidStatusId = (int) $config->statusId('paid');
        $currentStatusId = (int) $this->scalar($order, 'order_status_id', '0');
        if ($paidStatusId === 0 || $currentStatusId !== $paidStatusId) {
            return false;
        }

        return in_array($action, array(
            StatusMapper::ACTION_CONFIRMING,
            StatusMapper::ACTION_AWAITING_PAYMENT,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
        ), true);
    }

    /**
     * @param array<string, mixed> $order
     */
    private function isTerminalNonPaidOrderStatus(Config $config, array $order): bool
    {
        $currentStatusId = (int) $this->scalar($order, 'order_status_id', '0');
        if ($currentStatusId <= 0) {
            return false;
        }

        $pendingStatusId = (int) $config->statusId('pending');
        if ($currentStatusId === $pendingStatusId) {
            return false;
        }

        foreach (array('cancelled', 'failed') as $key) {
            $statusId = (int) $config->statusId($key);
            if ($statusId > 0 && $statusId !== $pendingStatusId && $currentStatusId === $statusId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertRowMatchesEvent(array $row, WebhookEvent $event, $environment)
    {
        if ((string) $row['environment'] !== (string) $environment) {
            throw new WebhookPayloadException('Paymos event environment does not match OpenCart invoice snapshot.');
        }
        if ((string) $row['project_id'] !== '' && $event->projectId() !== '' && (string) $row['project_id'] !== $event->projectId()) {
            throw new WebhookPayloadException('Paymos event project does not match OpenCart invoice snapshot.');
        }
        if ((string) $row['external_order_id'] !== '' && $event->externalOrderId() !== '' && (string) $row['external_order_id'] !== $event->externalOrderId()) {
            throw new WebhookPayloadException('Paymos event external order does not match OpenCart invoice snapshot.');
        }
        if ((string) $row['paymos_invoice_id'] !== '' && $event->invoiceId() !== '' && (string) $row['paymos_invoice_id'] !== $event->invoiceId()) {
            throw new WebhookPayloadException('Paymos event invoice id does not match OpenCart invoice snapshot.');
        }
    }

    private function assertPayloadEnvironment(WebhookEvent $event, $environment)
    {
        $payload = $event->toArray();
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : array();
        $isTest = array_key_exists('is_test', $data) ? $data['is_test'] : null;
        if (!EnvironmentGuard::matchesIsTest($isTest, $environment)) {
            throw new WebhookPayloadException('Paymos webhook payload is_test does not match verified environment.');
        }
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
     * @param array<string, mixed> $settings
     */
    private function client($environment, array $settings)
    {
        if ($this->clientFactory !== null) {
            return call_user_func($this->clientFactory, $environment);
        }

        return new Client(Config::fromSettings($settings)->clientConfigForEnvironment($environment));
    }

    private function statusIdForAction(Config $config, $action)
    {
        switch ($action) {
            case StatusMapper::ACTION_CONFIRMING:
                return $config->statusId('confirming');
            case StatusMapper::ACTION_PAYMENT_COMPLETE:
                return $config->statusId('paid');
            case StatusMapper::ACTION_FAIL_ORDER:
                return $config->statusId('failed');
            case StatusMapper::ACTION_CANCEL_ORDER:
                return $config->statusId('cancelled');
            case StatusMapper::ACTION_AWAITING_PAYMENT:
            default:
                return $config->statusId('pending');
        }
    }

    private function commentForAction($action, WebhookEvent $event)
    {
        $invoice = $event->invoiceId();
        switch ($action) {
            case StatusMapper::ACTION_CONFIRMING:
                return 'Paymos payment is confirming. Invoice: ' . $invoice;
            case StatusMapper::ACTION_PAYMENT_COMPLETE:
                $transfer = $this->selectedTransfer($event);
                $comment = 'Paymos payment completed. Invoice: ' . $invoice;
                if ($transfer['tx_hash'] !== '') {
                    $comment .= '. Transaction: ' . $transfer['tx_hash'];
                }
                if ($transfer['explorer_url'] !== '') {
                    $comment .= ' (' . $transfer['explorer_url'] . ')';
                }
                return $comment;
            case StatusMapper::ACTION_FAIL_ORDER:
                return 'Paymos payment failed or remained underpaid. Invoice: ' . $invoice;
            case StatusMapper::ACTION_CANCEL_ORDER:
                return 'Paymos invoice expired or was cancelled. Invoice: ' . $invoice;
            default:
                return 'Awaiting Paymos payment. Invoice: ' . $invoice;
        }
    }

    /**
     * Latest confirmed on-chain transfer (tx_hash + explorer_url) from
     * data.payment.transfers[]; empty strings when the payload carries none
     * (sandbox / simulated payment).
     *
     * @return array{tx_hash: string, explorer_url: string}
     */
    private function selectedTransfer(WebhookEvent $event)
    {
        $payload = $event->toArray();
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : array();
        $transfers = null;
        if (isset($data['payment']['transfers']) && is_array($data['payment']['transfers'])) {
            $transfers = $data['payment']['transfers'];
        } elseif (isset($data['transfers']) && is_array($data['transfers'])) {
            $transfers = $data['transfers'];
        }

        $confirmed = null;
        $latest = null;
        if ($transfers !== null) {
            foreach ($transfers as $transfer) {
                if (!is_array($transfer) || !isset($transfer['tx_hash']) || !is_string($transfer['tx_hash']) || $transfer['tx_hash'] === '') {
                    continue;
                }
                $latest = $transfer;
                $status = isset($transfer['status']) && is_string($transfer['status']) ? strtolower($transfer['status']) : '';
                if ($status === 'confirmed') {
                    $confirmed = $transfer;
                }
            }
        }

        $chosen = $confirmed !== null ? $confirmed : $latest;
        if ($chosen === null) {
            return array('tx_hash' => '', 'explorer_url' => '');
        }

        return array(
            'tx_hash' => (string) $chosen['tx_hash'],
            'explorer_url' => isset($chosen['explorer_url']) && is_string($chosen['explorer_url']) ? $chosen['explorer_url'] : '',
        );
    }

    private function eventTypeForStatus($status)
    {
        switch (StatusMapper::invoiceAction('', $status)) {
            case StatusMapper::ACTION_CONFIRMING:
                return 'invoice.confirming';
            case StatusMapper::ACTION_AWAITING_PAYMENT:
                return ((string) $status === 'awaiting_payment') ? 'invoice.awaiting_payment' : 'invoice.underpaid_waiting';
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
     * @param array<int, string> $path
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

    /**
     * @param array<string, mixed> $source
     */
    private function scalar(array $source, $key, $fallback)
    {
        return isset($source[$key]) && is_scalar($source[$key]) && trim((string) $source[$key]) !== ''
            ? trim((string) $source[$key])
            : (string) $fallback;
    }

    private function commitEvent()
    {
        if (method_exists($this->eventStore, 'commit')) {
            $this->eventStore->commit();
        }
    }

    private function releaseEvent()
    {
        if (method_exists($this->eventStore, 'release')) {
            $this->eventStore->release();
        }
    }
}
