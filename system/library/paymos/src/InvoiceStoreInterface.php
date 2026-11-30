<?php

declare(strict_types=1);

namespace PaymosOpenCart;

interface InvoiceStoreInterface
{
    /** Serialize all checkout/callback/reconcile work for one native order. */
    public function synchronized($orderId, callable $action);

    public function assertLocked($orderId);

    /**
     * @return array<string, mixed>|null
     */
    public function findByOpenCartOrderId($orderId);

    /**
     * @return array<string, mixed>|null
     */
    public function findByExternalOrderId($externalOrderId);

    /**
     * @param array<string, mixed> $row
     */
    public function save(array $row);

    public function updateStatus($paymosInvoiceId, $status);

    /**
     * Remove an unbound `creating` intent after a deterministic 400/422 validation rejection.
     */
    public function deletePendingIntent($externalOrderId);

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findUnpaidRecent($limit, $sinceTimestamp);
}
