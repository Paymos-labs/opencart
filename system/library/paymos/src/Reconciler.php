<?php

declare(strict_types=1);

namespace PaymosOpenCart;

use Paymos\Client;
use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\StatusMapper;

final class Reconciler
{
    /** @var InvoiceStoreInterface */
    private $store;

    /** @var OpenCartAdapterInterface */
    private $opencart;

    /** @var callable|null */
    private $clientFactory;

    private $refundAdapter;

    public function __construct(InvoiceStoreInterface $store, OpenCartAdapterInterface $opencart, ?callable $clientFactory = null, ?RefundAdapter $refundAdapter = null)
    {
        $this->store = $store;
        $this->opencart = $opencart;
        $this->clientFactory = $clientFactory;
        $this->refundAdapter = $refundAdapter;
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function run(array $settings, $now = null)
    {
        return $this->runDetailed($settings, $now)['applied'];
    }

    /** @return array{checked:int,applied:int,failed:int,errors:array} */
    public function runDetailed(array $settings, $now = null): array
    {
        $now = $now === null ? time() : (int) $now;
        $count = 0;
        $checked = 0;
        $failed = 0;
        $errors = array();

        foreach ($this->store->findUnpaidRecent(50, $now - 86400) as $row) {
            try {
                $applied = $this->store->synchronized($row['opencart_order_id'], function () use ($row, $settings, $now, &$checked) {
                    $fresh = $this->store->findByExternalOrderId($row['external_order_id']);
                    if (!is_array($fresh) || (int) $fresh['opencart_order_id'] !== (int) $row['opencart_order_id']
                        || StatusMapper::isFinalStatus((string) $fresh['status'])
                        // A create intent has no Paymos invoice id to read yet; the
                        // next checkout of the order replays and binds it.
                        || GatewayCheckout::isPendingIntent($fresh)) { return false; }
                    $row = $fresh;
                    $activeEnvironment = Config::fromSettings($settings)->environment();
                    $rowEnvironment = isset($row['environment']) && is_string($row['environment']) ? $row['environment'] : '';
                    if (!EnvironmentGuard::isSettlementAllowed($rowEnvironment, $activeEnvironment)) {
                        $invoiceId = isset($row['paymos_invoice_id']) && is_scalar($row['paymos_invoice_id'])
                            ? (string) $row['paymos_invoice_id']
                            : '';
                        $this->opencart->log('Paymos reconcile skipped row due to environment mismatch.', array(
                            'reason' => 'environment_mismatch',
                            'invoice' => $invoiceId,
                            'order_id' => (int) $row['opencart_order_id'],
                            'attempt_environment' => EnvironmentGuard::normalize($rowEnvironment),
                            'active_environment' => EnvironmentGuard::normalize($activeEnvironment),
                            'note' => EnvironmentGuard::mismatchNote($invoiceId, $rowEnvironment, $activeEnvironment),
                            'row' => $row,
                        ));
                        return false;
                    }
                    $invoice = $this->client($rowEnvironment, $settings)->invoices()->get((string) $row['paymos_invoice_id']);
                    $this->store->assertLocked($row['opencart_order_id']);
                    if (!$this->snapshotMatches($row, $invoice, $activeEnvironment)) {
                        $this->opencart->log('Paymos reconcile skipped invoice snapshot mismatch.', array(
                            'invoice' => $invoice,
                            'row' => $row,
                        ));
                        throw new \RuntimeException('Paymos invoice does not match the saved order.');
                    }

                    $checked++;

                    if (StatusMapper::invoiceAction('', $this->field($invoice, array('status'))) === StatusMapper::ACTION_IGNORE) {
                        return false;
                    }

                    return (new CallbackProcessor($this->opencart, $this->store, new InMemoryEventStore(), $this->clientFactory))
                        ->applyTrustedInvoice($invoice, $row, $settings, $now);
                });
                if ($applied) {
                    $count++;
                }
            } catch (\Throwable $e) {
                $failed++;
                $detail = $e instanceof \Paymos\Exception\ApiException ? trim((string) $e->detail()) : '';
                $errors[] = $detail !== '' ? $detail : $e->getMessage();
                $this->opencart->log('Paymos reconcile failed.', array(
                    'error' => $e->getMessage(),
                    'row' => $row,
                ));
            }
        }

        if ($this->refundAdapter !== null) {
            try { $count += $this->refundAdapter->runDue(new \DateTimeImmutable('@' . $now)); }
            catch (\Throwable $e) {
                $failed++;
                $detail = $e instanceof \Paymos\Exception\ApiException ? trim((string) $e->detail()) : '';
                $errors[] = $detail !== '' ? $detail : $e->getMessage();
            }
        }
        $errors = array_values(array_unique(array_filter($errors, static function ($message) {
            return trim((string) $message) !== '';
        })));
        return array('checked' => $checked, 'applied' => $count, 'failed' => $failed, 'errors' => $errors);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $invoice
     */
    private function snapshotMatches(array $row, array $invoice, ?string $activeEnvironment = null): bool
    {
        $environment = isset($row['environment']) && is_string($row['environment']) ? trim($row['environment']) : '';
        $isTest = array_key_exists('is_test', $invoice) ? $invoice['is_test'] : null;
        if (!EnvironmentGuard::matchesIsTest($isTest, $environment)) {
            return false;
        }
        if ($activeEnvironment !== null && !EnvironmentGuard::isSettlementAllowed($environment, $activeEnvironment)) {
            return false;
        }
        $status = trim($this->field($invoice, array('status')));
        if ($status === '') {
            return false;
        }

        return $this->matchesRequired((string) ($row['paymos_invoice_id'] ?? ''), $this->field($invoice, array('invoice_id')))
            && $this->matchesRequired((string) ($row['project_id'] ?? ''), $this->field($invoice, array('project_id')))
            && $this->matchesRequired((string) ($row['external_order_id'] ?? ''), $this->field($invoice, array('order', 'external_id')))
            && $this->amountMatchesRequired((string) ($row['amount'] ?? ''), $this->field($invoice, array('order', 'amount')))
            && $this->matchesRequired(strtoupper((string) ($row['currency'] ?? '')), strtoupper($this->field($invoice, array('order', 'currency'))));
    }

    private function matchesRequired($expected, $actual): bool
    {
        $expected = trim((string) $expected);
        $actual = trim((string) $actual);

        return $expected !== '' && $actual !== '' && $expected === $actual;
    }

    /**
     * Decimal-safe: the server echoes a fiat amount at the currency's own scale
     * ("2500" for JPY, "33.100" for KWD) while an older snapshot may hold
     * "2500.00" — the same amount, which a string compare skipped on every run.
     */
    private function amountMatchesRequired($expected, $actual): bool
    {
        $expected = trim((string) $expected);
        $actual = trim((string) $actual);

        return $expected !== '' && $actual !== '' && AmountGuard::amountsEqual($expected, $actual);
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
}
