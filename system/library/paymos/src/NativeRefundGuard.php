<?php

declare(strict_types=1);

namespace PaymosOpenCart;

final class NativeRefundGuard
{
    public const ERROR_MESSAGE = 'Refund through Paymos is unavailable; the reason is in the OpenCart error log. If it is refund_reconnect_required, click Connect Paymos and approve the same project.';

    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public function beforeReturn(string $route, array $args): void
    {
        $slash = strrpos($route, '/');
        $dot = strrpos($route, '.');
        $pos = max($slash === false ? -1 : $slash, $dot === false ? -1 : $dot);
        $method = $pos >= 0 ? substr($route, $pos + 1) : $route;
        if ($method === 'addReturn') {
            $this->assertOrderAllowed((int) ($args[0]['order_id'] ?? 0));
        } else {
            $query = $this->db->query('SELECT `order_id` FROM `' . Migrations::table('return')
                . '` WHERE `return_id` = ' . (int) ($args[0] ?? 0));
            $this->assertOrderAllowed((int) ($query->row['order_id'] ?? 0));
            if ($method === 'editReturn') {
                // Rebinding a return must not hide its original payment.
                $this->assertOrderAllowed((int) ($args[1]['order_id'] ?? 0));
            }
        }
    }

    public function beforeOrderHistory(array $args): void
    {
        $statusId = (int) ($args[1] ?? 0);
        // The seeded status keeps its ID when its translations change.
        if ($statusId !== 11) {
            $query = $this->db->query('SELECT `order_status_id` FROM `' . Migrations::table('order_status')
                . '` WHERE `order_status_id` = ' . $statusId . " AND LOWER(TRIM(`name`)) = 'refunded' LIMIT 1");
            if (!$query->row) {
                return;
            }
        }
        $this->assertOrderAllowed((int) ($args[0] ?? 0));
    }

    private function assertOrderAllowed(int $orderId): void
    {
        if ($orderId < 1) {
            return;
        }
        $query = $this->db->query('SELECT * FROM `' . Migrations::table('order') . '` WHERE `order_id` = ' . $orderId);
        $order = is_array($query->row) ? $query->row : array();
        if (RefundAdapter::paymentCodeFromOrder($order) === 'paymos.paymos'
            || (($order['payment_code'] ?? '') === 'paymos.paymos')) {
            throw new \RuntimeException(self::ERROR_MESSAGE);
        }
        // A paid invoice survives edits to the order's payment method and
        // survives earlier expired/cancelled renewal rows for the same order.
        $query = $this->db->query('SELECT `id`, `status`, `paid_late_noted` FROM `' . Migrations::table(Migrations::INVOICES_TABLE)
            . '` WHERE `opencart_order_id` = ' . $orderId
            . " AND (`status` IN ('paid', 'paid_over') OR (`paid_late_noted` IS NOT NULL AND `paid_late_noted` <> '')) LIMIT 1");
        if (!empty($query->row)) {
            throw new \RuntimeException(self::ERROR_MESSAGE);
        }
    }
}
