<?php

declare(strict_types=1);

namespace Opencart\Catalog\Controller\Extension\Paymos\Payment;

require_once (defined('DIR_EXTENSION') ? DIR_EXTENSION : dirname(DIR_APPLICATION) . '/extension/') . 'paymos/system/library/paymos/src/Autoloader.php';

\PaymosOpenCart\Autoloader::register();

class Paymos extends \Opencart\System\Engine\Controller
{
    public function index(): string
    {
        $this->load->language('extension/paymos/payment/paymos');

        $data['button_confirm'] = $this->config->get('payment_paymos_button_text') ?: $this->language->get('button_confirm');
        $data['error_checkout'] = $this->language->get('error_checkout');
        // OpenCart 4 dispatches the checkout confirm button to the payment
        // extension's confirm() method (see core cod.php / free_checkout.php).
        $data['action'] = $this->url->link(
            'extension/paymos/payment/paymos.confirm',
            'language=' . $this->config->get('config_language'),
            true
        );

        return $this->load->view('extension/paymos/payment/paymos', $data);
    }

    public function confirm(): void
    {
        $this->load->language('extension/paymos/payment/paymos');

        $method = isset($this->request->server['REQUEST_METHOD'])
            ? strtoupper((string) $this->request->server['REQUEST_METHOD'])
            : '';
        if ($method !== 'POST') {
            $this->response->addHeader('Allow: POST');
            http_response_code(405);
            $this->response->addHeader('Content-Type: application/json');
            $this->response->setOutput(json_encode(['error' => $this->language->get('error_checkout')]));
            return;
        }

        $json = [];

        // Validate the order the same way the core gateways do: the session must
        // carry an order_id that resolves to a real order via model checkout/order.
        if (isset($this->session->data['order_id'])) {
            $this->load->model('checkout/order');
            $order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);
            if (!$order_info) {
                $json['error'] = $this->language->get('error_checkout');
            }
        } else {
            $json['error'] = $this->language->get('error_checkout');
        }

        // Guard: only act when Paymos is the chosen payment method. Without this,
        // hitting this route while another gateway was selected would still mint a
        // Paymos invoice for the order (core gateways guard on the method code).
        if (!isset($this->session->data['payment_method'])
            || !is_array($this->session->data['payment_method'])
            || !isset($this->session->data['payment_method']['code'])
            || $this->session->data['payment_method']['code'] !== 'paymos.paymos') {
            $json['error'] = $this->language->get('error_checkout');
        }

        if (!$json) {
            try {
                \PaymosOpenCart\Migrations::ensure($this->db);

                $result = $this->checkoutRunner()->start((int) $this->session->data['order_id'], $this->settings());

                // Order has left draft status 0 and is now linked to a live Paymos invoice:
                // clear cart and checkout session keys so revisiting checkout never reuses
                // or overwrites this order.
                $this->clearCheckoutSession();
                $json['redirect'] = $result['payment_url'];
            } catch (\Throwable $e) {
                $this->log->write('[Paymos] Checkout failed: ' . $e->getMessage());
                $json['error'] = $this->language->get(\PaymosOpenCart\GatewayCheckout::buyerErrorKey($e));
            }
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    public function success(): void
    {
        $this->clearCheckoutSession();
        $this->response->redirect($this->url->link(
            'checkout/success',
            'language=' . $this->config->get('config_language'),
            true
        ));
    }

    public function callback(): void
    {
        $this->response->addHeader('Content-Type: text/plain; charset=utf-8');
        $this->response->addHeader('X-Content-Type-Options: nosniff');

        $server = isset($this->request->server) && is_array($this->request->server) ? $this->request->server : [];
        $method = isset($server['REQUEST_METHOD']) ? strtoupper((string) $server['REQUEST_METHOD']) : '';
        if ($method !== 'POST') {
            $this->response->addHeader('Allow: POST');
            http_response_code(405);
            $this->response->setOutput('Method Not Allowed');
            return;
        }

        $rawBody = $this->readRawBody();
        $signature = self::resolveSignatureHeader($server, $this->requestHeaders());
        $settings = $this->settings();

        // Never run DDL (Migrations::ensure) or construct RefundAdapter before HMAC
        // verification passes: EventStore::remember() runs memoized Migrations::ensure()
        // only after signature verification, and RefundAdapter is constructed lazily
        // only for verified withdrawal.* events.
        $registry = $this->registry;
        $result = $this->callbackProcessor($settings, static function () use ($registry, $settings): \PaymosOpenCart\RefundAdapter {
            return \PaymosOpenCart\RefundAdapter::fromRegistry($registry, $settings);
        })->handle($rawBody, $signature, $settings);

        // Set the status via http_response_code(), not a hand-built "HTTP/1.1 …"
        // status line: a raw status line is invalid under HTTP/2 and the front
        // controller / web server may discard it, returning 200 with a junk
        // header — the Paymos webhook worker would then treat a failed callback
        // as delivered and never retry.
        http_response_code($result->statusCode());
        $this->response->setOutput($result->body());
    }

    /**
     * Resolve `X-Webhook-Signature` across Apache, nginx, CGI/FastCGI redirect rules,
     * and PHP SAPI header maps.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed>|null $headers
     */
    public static function resolveSignatureHeader(array $server, ?array $headers = null): string
    {
        foreach (['HTTP_X_WEBHOOK_SIGNATURE', 'REDIRECT_HTTP_X_WEBHOOK_SIGNATURE'] as $key) {
            if (isset($server[$key]) && is_scalar($server[$key]) && trim((string) $server[$key]) !== '') {
                return trim((string) $server[$key]);
            }
        }

        if ($headers === null && function_exists('getallheaders')) {
            $fetched = getallheaders();
            $headers = is_array($fetched) ? $fetched : [];
        }

        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                if (strtolower(trim((string) $name)) === 'x-webhook-signature'
                    && is_scalar($value) && trim((string) $value) !== '') {
                    return trim((string) $value);
                }
            }
        }

        return '';
    }

    public function maintenanceStartup(): void
    {
        $this->bypassMaintenanceForWebhook();
    }

    public function maintenanceBefore(string &$route, array &$args): void
    {
        $this->bypassMaintenanceForWebhook();
    }

    public function refundCron(int $cronId = 0, string $code = '', string $cycle = '', string $dateAdded = '', string $dateModified = ''): void
    {
        if (func_num_args() === 0 && is_object($this->response)) {
            $this->response->addHeader('Content-Type: text/plain; charset=utf-8');
            $this->response->addHeader('X-Content-Type-Options: nosniff');
            http_response_code(403);
            $this->response->setOutput('Forbidden');
            return;
        }
        if ($cronId < 1 || $code !== \PaymosOpenCart\Installer::REFUND_CRON_CODE || $cycle !== 'minute') {
            throw new \RuntimeException('refund_cron_context_invalid');
        }
        \PaymosOpenCart\Migrations::ensure($this->db);
        \PaymosOpenCart\RefundAdapter::fromRegistry($this->registry, $this->settings())->runDue(new \DateTimeImmutable('now'));
    }

    public function nativeReturnBefore(string &$route, array &$args): void
    {
        (new \PaymosOpenCart\NativeRefundGuard($this->db))->beforeReturn($route, $args);
    }

    public function nativeOrderHistoryBefore(string &$route, array &$args): void
    {
        (new \PaymosOpenCart\NativeRefundGuard($this->db))->beforeOrderHistory($args);
    }

    protected function checkoutRunner(): \PaymosOpenCart\GatewayCheckout
    {
        return new \PaymosOpenCart\GatewayCheckout(
            new \PaymosOpenCart\InvoiceStore($this->db),
            new \PaymosOpenCart\OpenCartAdapter($this->registry)
        );
    }

    /**
     * @param array<string, mixed> $settings
     */
    protected function callbackProcessor(array $settings, callable $refundAdapterFactory): \PaymosOpenCart\CallbackProcessor
    {
        return new \PaymosOpenCart\CallbackProcessor(
            new \PaymosOpenCart\OpenCartAdapter($this->registry),
            new \PaymosOpenCart\InvoiceStore($this->db),
            new \PaymosOpenCart\EventStore($this->db),
            null,
            $refundAdapterFactory
        );
    }

    protected function readRawBody(): string
    {
        $rawBody = file_get_contents('php://input');
        return $rawBody === false ? '' : $rawBody;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function requestHeaders(): ?array
    {
        return null;
    }

    private function bypassMaintenanceForWebhook(): void
    {
        if (!is_object($this->config) || !$this->config->get('config_maintenance')) {
            return;
        }
        $route = isset($this->request->get['route']) && is_string($this->request->get['route'])
            ? trim($this->request->get['route'])
            : '';
        if ($route === 'extension/paymos/payment/paymos.callback'
            || $route === 'extension/paymos/payment/paymos/callback') {
            $this->config->set('config_maintenance', 0);
        }
    }

    private function clearCheckoutSession(): void
    {
        if (is_object($this->cart) && (method_exists($this->cart, 'clear') || isset($this->cart->clear))) {
            $this->cart->clear();
        }
        if (is_object($this->session) && isset($this->session->data) && is_array($this->session->data)) {
            foreach (['order_id', 'shipping_method', 'shipping_methods', 'payment_method', 'payment_methods', 'comment', 'coupon', 'reward'] as $key) {
                unset($this->session->data[$key]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        $keys = [
            'payment_paymos_status',
            'payment_paymos_mode',
            'payment_paymos_title',
            'payment_paymos_button_text',
            'payment_paymos_pending_status_id',
            'payment_paymos_confirming_status_id',
            'payment_paymos_paid_status_id',
            'payment_paymos_failed_status_id',
            'payment_paymos_cancelled_status_id',
        ];

        $settings = [];
        foreach ($keys as $key) {
            $settings[$key] = $this->config->get($key);
        }

        $legacyKey = trim((string) $this->config->get('config_encryption'));
        $settings['payment_paymos_credentials'] = $this->config->get('payment_paymos_credentials');
        $settings['payment_paymos_encryption_key'] = \PaymosOpenCart\EncryptionKey::resolveForRead($legacyKey);
        if ($legacyKey !== '') {
            $settings['payment_paymos_legacy_encryption_key'] = $legacyKey;
        }

        return $settings;
    }
}
