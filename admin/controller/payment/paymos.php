<?php

declare(strict_types=1);

namespace Opencart\Admin\Controller\Extension\Paymos\Payment;

require_once (defined('DIR_EXTENSION') ? DIR_EXTENSION : dirname(DIR_APPLICATION) . '/extension/') . 'paymos/system/library/paymos/src/Autoloader.php';

\PaymosOpenCart\Autoloader::register();

class Paymos extends \Opencart\System\Engine\Controller
{
    public function index(): void
    {
        if ($this->user->hasPermission('modify', 'extension/paymos/payment/paymos')) {
            $this->registerRefundGuards();
            $this->registerMaintenanceBypass();
            try {
                $this->registerRefundCron();
            } catch (\Throwable $error) {
                $this->log->write('[Paymos] Refund cron registration failed: ' . $error->getMessage());
            }
        }
        $this->load->language('extension/paymos/payment/paymos');
        $this->document->setTitle($this->language->get('heading_title'));

        foreach (['text_paymos_connect', 'text_paymos_connect_intro', 'text_paymos_connected', 'text_paymos_connect_store', 'text_paymos_connect_starting', 'text_paymos_connect_waiting', 'text_paymos_connect_open', 'text_paymos_connect_blocked', 'text_paymos_connect_code', 'text_paymos_refunds', 'text_paymos_refund_order_id', 'text_paymos_refund_show', 'text_paymos_refund_full', 'text_paymos_refund_overpayment', 'text_paymos_refund_operation', 'text_paymos_refund_type', 'text_paymos_refund_status', 'text_paymos_refund_amount', 'text_paymos_refund_loaded', 'text_paymos_refund_load_failed', 'text_paymos_refund_request_failed', 'text_paymos_refund_not_sent', 'text_paymos_calculated'] as $label) {
            $data[$label] = $this->language->get($label);
        }

        $data['breadcrumbs'] = [];
        $data['breadcrumbs'][] = [
            'text' => $this->language->get('text_home'),
            'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token']),
        ];
        $data['breadcrumbs'][] = [
            'text' => $this->language->get('text_extension'),
            'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment'),
        ];
        $data['breadcrumbs'][] = [
            'text' => $this->language->get('heading_title'),
            'href' => $this->url->link('extension/paymos/payment/paymos', 'user_token=' . $this->session->data['user_token']),
        ];

        $tokenParam = 'user_token=' . $this->session->data['user_token'];
        $data['save'] = $this->url->link('extension/paymos/payment/paymos.save', $tokenParam);
        // JS fetch() URLs must pass $js = true so OpenCart does not HTML-encode `&` into `&amp;`.
        $data['reconcile'] = $this->url->link('extension/paymos/payment/paymos.reconcile', $tokenParam, true);
        $data['refund_panel'] = $this->url->link('extension/paymos/payment/paymos.refundPanel', $tokenParam, true);
        $data['refund_submit'] = $this->url->link('extension/paymos/payment/paymos.refund', $tokenParam, true);
        $data['connect_start'] = $this->url->link('extension/paymos/payment/paymos.connectStart', $tokenParam, true);
        $data['connect_poll'] = $this->url->link('extension/paymos/payment/paymos.connectPoll', $tokenParam, true);
        $data['back'] = $this->url->link('marketplace/extension', $tokenParam . '&type=payment');
        $data['webhook_url'] = $this->storeUrl() . '/index.php?route=extension/paymos/payment/paymos.callback';
        $data['generated_config'] = trim((string) $this->config->get('payment_paymos_credentials')) !== '';

        $this->load->model('localisation/order_status');
        $data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

        $fields = [
            'payment_paymos_status',
            'payment_paymos_mode',
            'payment_paymos_title',
            'payment_paymos_button_text',
            'payment_paymos_pending_status_id',
            'payment_paymos_confirming_status_id',
            'payment_paymos_paid_status_id',
            'payment_paymos_failed_status_id',
            'payment_paymos_cancelled_status_id',
            'payment_paymos_sort_order',
        ];

        foreach ($fields as $field) {
            $data[$field] = $this->config->get($field);
        }

        $data['payment_paymos_mode'] = $data['payment_paymos_mode'] ?: 'sandbox';
        $data['payment_paymos_title'] = $data['payment_paymos_title'] ?: $this->language->get('text_title_default');
        $data['payment_paymos_button_text'] = $data['payment_paymos_button_text'] ?: $this->language->get('button_confirm');
        $data['payment_paymos_pending_status_id'] = $data['payment_paymos_pending_status_id'] ?: \PaymosOpenCart\Config::defaultStatusId('pending');
        $data['payment_paymos_confirming_status_id'] = $data['payment_paymos_confirming_status_id'] ?: \PaymosOpenCart\Config::defaultStatusId('confirming');
        $data['payment_paymos_paid_status_id'] = $data['payment_paymos_paid_status_id'] ?: \PaymosOpenCart\Config::defaultStatusId('paid');
        $data['payment_paymos_failed_status_id'] = $data['payment_paymos_failed_status_id'] ?: \PaymosOpenCart\Config::defaultStatusId('failed');
        $data['payment_paymos_cancelled_status_id'] = $data['payment_paymos_cancelled_status_id'] ?: \PaymosOpenCart\Config::defaultStatusId('cancelled');

        $data['header'] = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer'] = $this->load->controller('common/footer');

        $this->response->setOutput($this->load->view('extension/paymos/payment/paymos', $data));
    }

    public function save(): void
    {
        $this->load->language('extension/paymos/payment/paymos');
        $json = [];

        $guard = $this->guardAdminPost();
        if ($guard !== null) {
            $this->sendJson($guard['json'], $guard['status'], $guard['headers']);
            return;
        }

        $post = is_array($this->request->post) ? $this->request->post : [];
        $mode = strtolower(trim((string) ($post['payment_paymos_mode'] ?? 'sandbox')));
        $toSave = [
            'payment_paymos_status' => !empty($post['payment_paymos_status']) ? '1' : '0',
            'payment_paymos_mode' => in_array($mode, ['sandbox', 'live'], true) ? $mode : 'sandbox',
            'payment_paymos_title' => trim((string) ($post['payment_paymos_title'] ?? '')),
            'payment_paymos_button_text' => trim((string) ($post['payment_paymos_button_text'] ?? '')),
            'payment_paymos_pending_status_id' => $this->validatedStatusId($post['payment_paymos_pending_status_id'] ?? null, 'pending'),
            'payment_paymos_confirming_status_id' => $this->validatedStatusId($post['payment_paymos_confirming_status_id'] ?? null, 'confirming'),
            'payment_paymos_paid_status_id' => $this->validatedStatusId($post['payment_paymos_paid_status_id'] ?? null, 'paid'),
            'payment_paymos_failed_status_id' => $this->validatedStatusId($post['payment_paymos_failed_status_id'] ?? null, 'failed'),
            'payment_paymos_cancelled_status_id' => $this->validatedStatusId($post['payment_paymos_cancelled_status_id'] ?? null, 'cancelled'),
            'payment_paymos_sort_order' => (int) ($post['payment_paymos_sort_order'] ?? 0),
        ];

        $this->load->model('setting/setting');
        $existing = $this->model_setting_setting->getSetting('payment_paymos');
        if (!is_array($existing)) {
            $existing = [];
        }

        // editSetting() replaces every value with this prefix. Preserve both
        // opaque encrypted envelopes without ever accepting them from POST,
        // and opportunistically re-seal legacy OC 4.0.2 envelopes on save.
        $credentials = trim((string) ($existing['payment_paymos_credentials'] ?? $this->config->get('payment_paymos_credentials')));
        if ($credentials !== '') {
            try {
                $credentials = \PaymosOpenCart\EncryptionKey::migrateEnvelopeIfNeeded(
                    $credentials,
                    'paymos-opencart-credentials-v1',
                    $this->legacyEncryptionKey()
                );
            } catch (\Throwable $migrationError) {
                $this->log->write('[Paymos] Credential envelope migration skipped: ' . $migrationError->getMessage());
            }
            $toSave['payment_paymos_credentials'] = $credentials;
        }

        $connectState = trim((string) ($existing['payment_paymos_connect_state'] ?? $this->config->get('payment_paymos_connect_state')));
        if ($connectState !== '') {
            try {
                $connectState = \PaymosOpenCart\EncryptionKey::migrateEnvelopeIfNeeded(
                    $connectState,
                    'paymos-opencart-connect-state-v1',
                    $this->legacyEncryptionKey()
                );
            } catch (\Throwable $migrationError) {
                $this->log->write('[Paymos] Connect state envelope migration skipped: ' . $migrationError->getMessage());
            }
            $toSave['payment_paymos_connect_state'] = $connectState;
        }

        $this->model_setting_setting->editSetting('payment_paymos', $toSave);
        $json['success'] = $this->language->get('text_success');

        $this->sendJson($json);
    }

    public function connectStart(): void
    {
        $this->connectResponse(function (): array {
            // The admin page posts its own URL so approval can return the merchant to it.
            // OpenCart's Request::clean() HTML-escapes `&` to `&amp;`; decode before forwarding.
            $returnUrl = isset($this->request->post['paymos_return_url'])
                ? html_entity_decode((string) $this->request->post['paymos_return_url'], ENT_QUOTES, 'UTF-8')
                : '';
            $state = $this->connectClient()->start('opencart', $this->sourceUrl(), $returnUrl);
            $this->saveProtected('payment_paymos_connect_state', array(
                'schema' => 1,
                'expires_at' => time() + (int) $state['expires_in'],
                'state' => $state,
            ), 'paymos-opencart-connect-state-v1');
            return array(
                'verification_url' => $state['verification_url'],
                'user_code' => $state['user_code'],
                'interval' => $state['interval'],
            );
        });
    }

    public function connectPoll(): void
    {
        $this->connectResponse(function (): array {
            $payload = $this->loadProtected('payment_paymos_connect_state', 'paymos-opencart-connect-state-v1');
            if (!isset($payload['state']['device_code']) || time() >= (int) ($payload['expires_at'] ?? 0)) {
                throw new \RuntimeException('No active Paymos connection request.');
            }
            $result = $this->connectClient()->poll((string) $payload['state']['device_code']);
            if ($result['status'] === 'connected') {
                if ($result['plugin'] !== 'opencart' || rtrim((string) $result['source_url'], '/') !== $this->sourceUrl()) {
                    throw new \RuntimeException('Paymos connection response does not match this store.');
                }
                $this->saveProtected('payment_paymos_credentials', array(
                    'schema' => 1,
                    'environments' => $result['credentials'],
                ), 'paymos-opencart-credentials-v1');
                $this->deleteSettingValue('payment_paymos_connect_state');
                return array('status' => 'connected');
            }
            if (in_array($result['status'], array('authorization_pending', 'slow_down'), true)) {
                return array('status' => $result['status']);
            }
            $this->deleteSettingValue('payment_paymos_connect_state');
            throw new \RuntimeException('Paymos connection was denied or expired.');
        });
    }

    public function reconcile(): void
    {
        $this->load->language('extension/paymos/payment/paymos');

        $guard = $this->guardAdminPost();
        if ($guard !== null) {
            $this->sendJson($guard['json'], $guard['status'], $guard['headers']);
            return;
        }

        try {
            \PaymosOpenCart\Migrations::ensure($this->db);
            $settings = $this->settings();
            $result = (new \PaymosOpenCart\Reconciler(
                new \PaymosOpenCart\InvoiceStore($this->db),
                new \PaymosOpenCart\OpenCartAdapter($this->registry),
                null,
                \PaymosOpenCart\RefundAdapter::fromRegistry($this->registry, $settings)
            ))->runDetailed($settings);

            $json = self::reconcileResponse($result, $this->language->get('text_reconcile_success'));
        } catch (\Throwable $error) {
            $this->log->write('[Paymos] Reconcile failed: ' . $error->getMessage());
            $json = ['error' => $error->getMessage() !== '' ? $error->getMessage() : 'Paymos reconcile failed.'];
        }

        $this->sendJson($json);
    }

    public static function reconcileResponse(array $result, string $successTemplate): array
    {
        $message = sprintf($successTemplate, $result['applied']);
        $json = array('result' => $result);
        if ($result['failed'] > 0) {
            $reason = implode('; ', $result['errors']);
            $key = $result['checked'] === 0 && $result['applied'] === 0 ? 'error' : 'warning';
            if ($key === 'warning' && $result['applied'] > 0) {
                $reason = trim($message . ' ' . $reason);
            }
            $json[$key] = $reason !== '' ? $reason : 'Paymos reconcile failed.';
        } else { $json['success'] = $message; }
        return $json;
    }

    public function install(): void
    {
        // OpenCart 4.0.2.0 or later only (BUG-161): refuses older stores and
        // removes the extension row core has just added.
        $this->load->model('setting/extension');
        $installed = \PaymosOpenCart\Installer::install(
            $this->db,
            $this->model_setting_extension,
            $this->log,
            defined('VERSION') ? (string) VERSION : ''
        );
        if ($installed) {
            $this->seedDefaultSettings();
            $this->registerRefundGuards();
            $this->registerMaintenanceBypass();
            try {
                $this->registerRefundCron();
            } catch (\Throwable $error) {
                $this->log->write('[Paymos] Refund cron registration failed: ' . $error->getMessage());
            }
        }
    }

    public function uninstall(): void
    {
        $this->load->model('setting/cron');
        $cron = $this->model_setting_cron->getCronByCode(\PaymosOpenCart\Installer::REFUND_CRON_CODE);
        if ($cron && $cron['action'] === \PaymosOpenCart\Installer::REFUND_CRON_ACTION) {
            $this->model_setting_cron->deleteCronByCode(\PaymosOpenCart\Installer::REFUND_CRON_CODE);
        }
        \PaymosOpenCart\Installer::uninstall($this->db);
        $this->load->model('setting/event');
        \PaymosOpenCart\Installer::unregisterRefundGuards($this->model_setting_event);
        $this->unregisterMaintenanceBypass();
    }

    public function refundPanel(): void
    {
        $this->refundResponse(false);
    }

    public function nativeReturnBefore(string &$route, array &$args): void
    {
        (new \PaymosOpenCart\NativeRefundGuard($this->db))->beforeReturn($route, $args);
    }

    public function refund(): void
    {
        $this->refundResponse(true);
    }

    private function refundResponse(bool $write): void
    {
        $json = array();
        try {
            \PaymosOpenCart\RefundAdapter::assertProtectedRequest($this->request->server, $this->request->get,
                $this->session->data, $this->user->hasPermission('modify', 'extension/paymos/payment/paymos'), $write);
            $orderId = isset($this->request->get['order_id']) ? $this->request->get['order_id'] : '';
            if (!is_scalar($orderId) || !preg_match('/^[1-9][0-9]*$/D', (string) $orderId)) {
                throw new \RuntimeException('refund_order_required');
            }
            \PaymosOpenCart\Migrations::ensure($this->db);
            if ($write) {
                $this->registerRefundCron();
            }
            $adapter = \PaymosOpenCart\RefundAdapter::fromRegistry($this->registry, $this->settings());
            $json['success'] = $write ? $adapter->publicState($adapter->submit((int) $orderId, null, $this->request->post))
                : $adapter->panel((int) $orderId, null);
        } catch (\Throwable $error) {
            $this->log->write('[Paymos] Refund action failed: ' . $error->getMessage());
            $json = array('error' => \PaymosOpenCart\NativeRefundGuard::ERROR_MESSAGE, 'reason' => 'refund_action_unavailable');
        }
        http_response_code(200);
        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    private function registerRefundCron(): void
    {
        $this->load->model('setting/cron');
        \PaymosOpenCart\Installer::registerRefundCron($this->model_setting_cron, $this->db);
    }

    private function registerRefundGuards(): void
    {
        $this->load->model('setting/event');
        \PaymosOpenCart\Installer::registerRefundGuards($this->model_setting_event);
    }

    private function registerMaintenanceBypass(): void
    {
        try {
            $this->load->model('setting/event');
            $startup = $this->loadStartupModel();
            \PaymosOpenCart\Installer::registerMaintenanceBypass($this->model_setting_event, $startup);
        } catch (\Throwable $error) {
            $this->log->write('[Paymos] Maintenance bypass registration failed: ' . $error->getMessage());
        }
    }

    private function unregisterMaintenanceBypass(): void
    {
        try {
            $this->load->model('setting/event');
            $startup = $this->loadStartupModel();
            \PaymosOpenCart\Installer::unregisterMaintenanceBypass($this->model_setting_event, $startup);
        } catch (\Throwable $error) {
            $this->log->write('[Paymos] Maintenance bypass cleanup failed: ' . $error->getMessage());
        }
    }

    /**
     * @return object|null
     */
    private function loadStartupModel()
    {
        try {
            $this->load->model('setting/startup');
            return is_object($this->model_setting_startup) ? $this->model_setting_startup : null;
        } catch (\Throwable $error) {
            return null;
        }
    }

    private function seedDefaultSettings(): void
    {
        try {
            $this->load->model('setting/setting');
            $existing = $this->model_setting_setting->getSetting('payment_paymos');
            if (!is_array($existing)) {
                $existing = [];
            }
            $defaults = [
                'payment_paymos_mode' => 'sandbox',
                'payment_paymos_pending_status_id' => \PaymosOpenCart\Config::defaultStatusId('pending'),
                'payment_paymos_confirming_status_id' => \PaymosOpenCart\Config::defaultStatusId('confirming'),
                'payment_paymos_paid_status_id' => \PaymosOpenCart\Config::defaultStatusId('paid'),
                'payment_paymos_failed_status_id' => \PaymosOpenCart\Config::defaultStatusId('failed'),
                'payment_paymos_cancelled_status_id' => \PaymosOpenCart\Config::defaultStatusId('cancelled'),
                'payment_paymos_sort_order' => 0,
            ];
            $changed = false;
            foreach ($defaults as $key => $value) {
                if (!array_key_exists($key, $existing) || $existing[$key] === '' || $existing[$key] === null) {
                    $existing[$key] = $value;
                    $changed = true;
                }
            }
            if ($changed) {
                $this->model_setting_setting->editSetting('payment_paymos', $existing);
            }
        } catch (\Throwable $error) {
            $this->log->write('[Paymos] Default settings seed failed: ' . $error->getMessage());
        }
    }

    /**
     * @return array{status: int, headers: array<int, string>, json: array<string, string>}|null
     */
    private function guardAdminPost(): ?array
    {
        $method = isset($this->request->server['REQUEST_METHOD'])
            ? strtoupper((string) $this->request->server['REQUEST_METHOD'])
            : '';
        if ($method !== 'POST') {
            return [
                'status' => 405,
                'headers' => ['Allow: POST'],
                'json' => ['error' => 'Method not allowed.'],
            ];
        }

        $deniedMessage = is_object($this->language) && method_exists($this->language, 'get')
            ? trim((string) $this->language->get('error_permission'))
            : '';
        if ($deniedMessage === '' || $deniedMessage === 'error_permission') {
            $deniedMessage = 'Access denied.';
        }

        $sessionToken = isset($this->session->data['user_token']) && is_string($this->session->data['user_token'])
            ? $this->session->data['user_token']
            : '';
        $requestToken = isset($this->request->get['user_token']) && is_string($this->request->get['user_token'])
            ? $this->request->get['user_token']
            : '';
        if (!$this->user->hasPermission('modify', 'extension/paymos/payment/paymos')
            || $sessionToken === '' || $requestToken === ''
            || !hash_equals($sessionToken, $requestToken)) {
            return [
                'status' => 200,
                'headers' => [],
                'json' => ['error' => $deniedMessage],
            ];
        }

        return null;
    }

    /**
     * @param mixed $raw
     */
    private function validatedStatusId($raw, string $action): int
    {
        if (is_scalar($raw) && preg_match('/^[1-9][0-9]*$/D', trim((string) $raw))) {
            return (int) trim((string) $raw);
        }
        return \PaymosOpenCart\Config::defaultStatusId($action);
    }

    /**
     * @param array<string, mixed> $json
     * @param array<int, string> $headers
     */
    private function sendJson(array $json, int $status = 200, array $headers = []): void
    {
        http_response_code($status);
        foreach ($headers as $header) {
            $this->response->addHeader($header);
        }
        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        $settings = [];
        foreach ($this->config->get('payment_paymos') ?: [] as $key => $value) {
            $settings[$key] = $value;
        }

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

        foreach ($keys as $key) {
            $settings[$key] = $this->config->get($key);
        }

        $legacyKey = $this->legacyEncryptionKey();
        $settings['payment_paymos_credentials'] = $this->config->get('payment_paymos_credentials');
        $settings['payment_paymos_encryption_key'] = $this->encryptionKeyForRead();
        if ($legacyKey !== '') {
            $settings['payment_paymos_legacy_encryption_key'] = $legacyKey;
        }

        return $settings;
    }

    private function connectResponse(callable $callback): void
    {
        if (is_object($this->load) && method_exists($this->load, 'language')) {
            try {
                $this->load->language('extension/paymos/payment/paymos');
            } catch (\Throwable $e) {
                // Keep default fallback error text if language loading is unavailable.
            }
        }
        $guard = $this->guardAdminPost();
        if ($guard !== null) {
            $this->sendJson($guard['json'], $guard['status'], $guard['headers']);
            return;
        }

        $json = array();
        try {
            $json['success'] = $callback();
        } catch (\Throwable $exception) {
            $json['error'] = $exception->getMessage();
        }
        $this->sendJson($json);
    }

    protected function connectClient(): \Paymos\Connect\DeviceConnectClient
    {
        return new \Paymos\Connect\DeviceConnectClient('https://app.paymos.io');
    }

    /**
     * The storefront root, as Paymos must see it.
     *
     * `config_url` is only editable in the ADDITIONAL-stores form; OpenCart never
     * writes it for the default store and offers no field for it there, so on a
     * normal single-store install it is simply absent. Reading only that setting
     * left the source URL empty, which made connecting impossible and rendered the
     * webhook address on this page without a host. `HTTP_CATALOG` is defined by
     * OpenCart's own admin/config.php on every install and is exactly the
     * storefront root, so it is the reliable source; `config_url` still wins when a
     * merchant has deliberately set it.
     */
    private function storeUrl(): string
    {
        $url = trim((string) $this->config->get('config_url'));
        if ($url === '' && defined('HTTP_CATALOG')) {
            $url = (string) HTTP_CATALOG;
        }

        return rtrim($url, '/');
    }

    private function sourceUrl(): string
    {
        $url = $this->storeUrl();
        if (stripos($url, 'https://') !== 0) {
            // Say what to fix. Paymos rejects a non-HTTPS store, and its own error
            // ("CMS and HTTPS store URL are required") does not tell the merchant
            // which of their settings is at fault.
            throw new \RuntimeException(
                'Paymos needs this store to be reachable over HTTPS. Serve the storefront over HTTPS'
                . ' and make sure the store URL in your OpenCart config.php uses https://'
                . ($url === '' ? '' : ' (currently "' . $url . '").')
            );
        }

        return $url;
    }

    private function legacyEncryptionKey(): string
    {
        return trim((string) $this->config->get('config_encryption'));
    }

    private function encryptionKeyForWrite(): string
    {
        return \PaymosOpenCart\EncryptionKey::resolveForWrite($this->legacyEncryptionKey());
    }

    private function encryptionKeyForRead(): string
    {
        return \PaymosOpenCart\EncryptionKey::resolveForRead($this->legacyEncryptionKey());
    }

    private function saveProtected(string $setting, array $payload, string $aad): void
    {
        $encoded = \Paymos\Plugin\AesGcmEnvelope::seal($payload, $this->encryptionKeyForWrite(), $aad);
        $this->load->model('setting/setting');

        // editValue() is a bare UPDATE and cannot insert. On a freshly installed
        // extension there are no payment_paymos rows yet, so it silently wrote
        // nothing — the connect state vanished and polling answered "No active
        // Paymos connection request" forever, with no way for the merchant to
        // finish connecting. Re-saving the whole group inserts what is missing.
        $settings = $this->model_setting_setting->getSetting('payment_paymos');
        if (!is_array($settings)) {
            $settings = [];
        }
        $settings[$setting] = $encoded;
        $this->model_setting_setting->editSetting('payment_paymos', $settings);
    }

    private function loadProtected(string $setting, string $aad): array
    {
        $encoded = trim((string) $this->config->get($setting));
        if ($encoded === '') {
            return array();
        }
        return \PaymosOpenCart\EncryptionKey::openEnvelope(
            $encoded,
            $aad,
            $this->encryptionKeyForRead(),
            $this->legacyEncryptionKey()
        );
    }

    private function deleteSettingValue(string $setting): void
    {
        $this->load->model('setting/setting');
        $this->model_setting_setting->editValue('payment_paymos', $setting, '');
    }
}
