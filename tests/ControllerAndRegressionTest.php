<?php

declare(strict_types=1);

use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Connect\DeviceConnectClient;
use Paymos\Exception\ApiException;
use Paymos\Exception\ValidationException;
use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Plugin\AesGcmEnvelope;
use PaymosOpenCart\Autoloader;
use PaymosOpenCart\CallbackProcessor;
use PaymosOpenCart\Config;
use PaymosOpenCart\EncryptionKey;
use PaymosOpenCart\GatewayCheckout;
use PaymosOpenCart\InMemoryEventStore;
use PaymosOpenCart\InMemoryInvoiceStore;
use PaymosOpenCart\Installer;
use PaymosOpenCart\InvoiceStore;
use PaymosOpenCart\Migrations;
use PaymosOpenCart\OpenCartAdapter;
use PaymosOpenCart\OrderAmount;
use PaymosOpenCart\Reconciler;
use PaymosOpenCart\RefundAdapter;
use PaymosOpenCart\RefundIntentStore;

final class FakeAdminResponse
{
    public $headers = array();
    public $output = '';
    public $redirectedTo = '';

    public function addHeader($header) { $this->headers[] = (string) $header; }
    public function setOutput($output) { $this->output = (string) $output; }
    public function redirect($url) { $this->redirectedTo = (string) $url; }
}

final class FakeAdminUrl
{
    public $calls = array();

    public function link($route, $args = '', $js = false)
    {
        $this->calls[] = array('route' => (string) $route, 'args' => (string) $args, 'js' => (bool) $js);
        $sep = $js ? '&' : '&amp;';
        $url = 'https://store.example/admin/index.php?route=' . $route;
        if ($args !== '') {
            $url .= $sep . str_replace('&', $sep, ltrim((string) $args, '&'));
        }
        return $url;
    }
}

final class FakeKeyValueConfig
{
    public $values = array();

    public function __construct(array $values = array()) { $this->values = $values; }
    public function get($key) { return $this->values[$key] ?? null; }
    public function set($key, $value) { $this->values[$key] = $value; }
}

final class FakeSettingModel
{
    public $groups = array();
    public $edits = array();

    public function getSetting($code) { return $this->groups[$code] ?? array(); }
    public function editSetting($code, array $data) { $this->groups[$code] = $data; $this->edits[] = array($code, $data); }
    public function editValue($code, $key, $value) { $this->groups[$code][$key] = $value; }
}

final class FakeAdminControllerRegistry
{
    public $items = array();
    public $models = array();
    public $views = array();

    public function __construct(array $configValues = array())
    {
        $self = $this;
        $this->items['config'] = new FakeKeyValueConfig(array_merge(array('application' => 'Admin'), $configValues));
        $this->items['response'] = new FakeAdminResponse();
        $this->items['url'] = new FakeAdminUrl();
        $this->items['log'] = new FakeOpenCartLog();
        $this->items['document'] = new class {
            public $title = '';
            public function setTitle($title) { $this->title = (string) $title; }
        };
        $this->items['language'] = new class {
            public function get($key) { return $key; }
        };
        $this->items['session'] = (object) array('data' => array('user_token' => 'tok-secret-123'));
        $this->items['request'] = (object) array(
            'server' => array('REQUEST_METHOD' => 'POST'),
            'get' => array('user_token' => 'tok-secret-123'),
            'post' => array(),
        );
        $this->items['user'] = new class {
            public $allowModify = true;
            public function hasPermission($action, $route) { return $this->allowModify; }
        };
        $this->items['load'] = new class ($self) {
            private $reg;
            public function __construct($reg) { $this->reg = $reg; }
            public function language($route) { return array(); }
            public function model($route)
            {
                if (isset($this->reg->models[$route])) {
                    $this->reg->set('model_' . str_replace('/', '_', $route), $this->reg->models[$route]);
                }
            }
            public function controller($route) { return '<' . $route . '/>'; }
            public function view($route, array $data = array())
            {
                $this->reg->views[] = array('route' => $route, 'data' => $data);
                return 'rendered:' . $route;
            }
        };
    }

    public function get($key) { return $this->items[$key] ?? null; }
    public function set($key, $value) { $this->items[$key] = $value; }
}

function test_opencart_bug01_admin_index_passes_js_true_for_all_five_ajax_urls()
{
    $reg = new FakeAdminControllerRegistry(array('config_url' => 'https://store.example'));
    $reg->models['setting/event'] = new NativeGuardEvents();
    $reg->models['setting/startup'] = new class {
        public $rows = array();
        public function getStartupByCode($code) { return $this->rows[$code] ?? array(); }
        public function deleteStartupByCode($code) { unset($this->rows[$code]); }
        public function addStartup(array $data) { $this->rows[$data['code']] = $data; }
    };
    $reg->models['setting/cron'] = new class {
        public $entries = array();
        public function getCronByCode($code) { return $this->entries[$code] ?? array(); }
        public function addCron($code, $desc, $cycle, $action, $status) { $this->entries[$code] = compact('desc', 'cycle', 'action', 'status'); }
    };
    $reg->models['localisation/order_status'] = new class {
        public function getOrderStatuses() { return array(array('order_status_id' => 1, 'name' => 'Pending')); }
    };
    $reg->set('db', new RefundTestDb());

    (new \Opencart\Admin\Controller\Extension\Paymos\Payment\Paymos($reg))->index();

    assertSameValue(1, count($reg->views), 'Admin index must render its template.');
    $data = $reg->views[0]['data'];
    foreach (array('reconcile', 'refund_panel', 'refund_submit', 'connect_start', 'connect_poll') as $key) {
        assertFalseValue(strpos($data[$key], '&amp;') !== false, $key . ' must not contain HTML-encoded &amp;.');
        assertContainsValue('&user_token=tok-secret-123', $data[$key], $key . ' must contain raw &user_token= for fetch().');
    }
    assertContainsValue('&amp;user_token=tok-secret-123', $data['save'], 'HTML form action keeps standard $js=false URL.');
}

function test_opencart_bug02_encryption_key_works_without_config_encryption_and_migrates_legacy()
{
    $tempDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'paymos-oc-key-test-' . bin2hex(random_bytes(6));
    mkdir($tempDir, 0700, true);
    try {
        // 1. Fresh OpenCart 4.1 (no config_encryption): atomic DIR_STORAGE/paymos.key creation.
        EncryptionKey::useEnvironmentForTests($tempDir, 'db-pass-41', 'oc_db');
        $key1 = EncryptionKey::resolveForWrite('');
        assertTrueValue(strlen($key1) === 64, 'Primary key must be 32-byte HKDF hex.');
        $keyPath = $tempDir . DIRECTORY_SEPARATOR . 'paymos.key';
        assertTrueValue(is_file($keyPath), 'Storage key file must be created in DIR_STORAGE.');
        assertSameValue($key1, EncryptionKey::resolveForRead(''), 'Read path must derive identical key from storage file.');

        $sealed = AesGcmEnvelope::seal(array(
            'schema' => 1,
            'environments' => array(
                'sandbox' => array(
                    'api_key' => 'pk_test_oc41',
                    'api_secret' => 'sk_test_oc41',
                    'project_id' => 'prj_oc41',
                    'webhook_secret' => 'whsec_oc41',
                ),
            ),
        ), $key1, 'paymos-opencart-credentials-v1');

        $cfg = Config::fromSettings(array(
            'payment_paymos_mode' => 'sandbox',
            'payment_paymos_credentials' => $sealed,
            'payment_paymos_encryption_key' => EncryptionKey::resolveForRead(''),
        ));
        assertSameValue('pk_test_oc41', $cfg->apiKey('sandbox'), 'OC 4.1 credentials decrypt without config_encryption.');

        // 2. Fallback when DIR_STORAGE is unavailable: derives cleanly from DB_PASSWORD + DB_DATABASE.
        EncryptionKey::useEnvironmentForTests($tempDir . DIRECTORY_SEPARATOR . 'missing-subdir', 'db-secret', 'shop_db');
        $fallbackKey = EncryptionKey::resolveForWrite('');
        assertTrueValue(strlen($fallbackKey) === 64, 'DB fallback key must be derived cleanly when DIR_STORAGE is unavailable.');
        assertSameValue($fallbackKey, EncryptionKey::resolveForRead(''), 'DB fallback key is deterministic across Admin and Catalog.');

        // 3. OC 4.0.2 -> 4.1 legacy config_encryption fallback & re-seal on save().
        EncryptionKey::useEnvironmentForTests($tempDir, 'db-pass-41', 'oc_db');
        $legacyKey = 'legacy-oc-402-encryption-key';
        $legacyEnvelope = AesGcmEnvelope::seal(array(
            'schema' => 1,
            'environments' => array(
                'sandbox' => array(
                    'api_key' => 'pk_test_legacy',
                    'api_secret' => 'sk_test_legacy',
                    'project_id' => 'prj_legacy',
                    'webhook_secret' => 'whsec_legacy',
                ),
            ),
        ), $legacyKey, 'paymos-opencart-credentials-v1');

        $cfgLegacy = Config::fromSettings(array(
            'payment_paymos_mode' => 'sandbox',
            'payment_paymos_credentials' => $legacyEnvelope,
            'payment_paymos_encryption_key' => EncryptionKey::resolveForRead($legacyKey),
            'payment_paymos_legacy_encryption_key' => $legacyKey,
        ));
        assertSameValue('pk_test_legacy', $cfgLegacy->apiKey('sandbox'), 'Legacy OC 4.0.2 envelope remains readable.');

        $migrated = EncryptionKey::migrateEnvelopeIfNeeded($legacyEnvelope, 'paymos-opencart-credentials-v1', $legacyKey);
        assertTrueValue($migrated !== $legacyEnvelope, 'Migration must re-seal legacy envelope with primary key.');
        // After migration, decrypting WITHOUT legacyKey succeeds!
        $cfgMigrated = Config::fromSettings(array(
            'payment_paymos_mode' => 'sandbox',
            'payment_paymos_credentials' => $migrated,
            'payment_paymos_encryption_key' => EncryptionKey::resolveForRead(''),
        ));
        assertSameValue('pk_test_legacy', $cfgMigrated->apiKey('sandbox'), 'Migrated envelope decrypts with primary key alone.');
    } finally {
        @unlink($tempDir . DIRECTORY_SEPARATOR . 'paymos.key');
        @rmdir($tempDir);
    }
}

function test_opencart_bug03_payment_code_helper_and_payment_method_tamper_detection()
{
    assertSameValue('paymos.paymos', RefundAdapter::paymentCodeFromOrder(array(
        'payment_method' => json_encode(array('name' => 'Paymos', 'code' => 'paymos.paymos')),
    )), 'Must read OC4 JSON payment_method.code.');
    assertSameValue('paymos.paymos', RefundAdapter::paymentCodeFromOrder(array(
        'payment_method' => array('name' => 'Paymos', 'code' => 'paymos.paymos'),
    )), 'Must read decoded array payment_method.code.');
    assertSameValue('paymos.paymos', RefundAdapter::paymentCodeFromOrder(array(
        'payment_code' => 'paymos.paymos',
    )), 'Must keep legacy payment_code fallback.');
    assertSameValue('', RefundAdapter::paymentCodeFromOrder(array('payment_method' => 'not-json')), 'Invalid JSON fails closed.');

    // Mutating payment_method during applyCompleted must fail closed and roll back.
    $f = opencart_refund_fixture();
    $intent = opencart_refund_submit($f);
    $f['server']->refunds[$intent->withdrawalId()]['status'] = 'completed';
    $tamperingNative = new class ($f['native'], $f['db']) implements PaymosOpenCart\OpenCartAdapterInterface {
        private $inner;
        private $db;
        public function __construct($inner, $db) { $this->inner = $inner; $this->db = $db; }
        public function getOrder($id) { return $this->inner->getOrder($id); }
        public function orderAmount(array $order) { return $this->inner->orderAmount($order); }
        public function log($message, array $context = array()) { $this->inner->log($message, $context); }
        public function hasOrderHistoryNote($id, $comment) { return $this->inner->hasOrderHistoryNote($id, $comment); }
        public function addOrderHistory($id, $status, $comment, $notify = false, $override = false)
        {
            $this->inner->addOrderHistory($id, $status, $comment, $notify, $override);
            $this->db->tables['order'][0]['payment_method'] = json_encode(array('name' => 'COD', 'code' => 'cod.cod'));
        }
    };
    $adapter = new RefundAdapter($f['store'], $f['invoices'], $tamperingNative, $f['settings'], $f['factory']);
    assertSameValue('show_review', $adapter->reconcile($intent->operationId()), 'Mutating payment_method during projection must abort to review.');
    assertSameValue(0, count($f['db']->tables['order_history']), 'Aborted projection must roll back order history.');
}

function test_opencart_bug04_and_19_catalog_confirm_clears_cart_and_enforces_post_and_getmethods()
{
    // 1. Model::getMethods() checks status, credentials, and cart total > 0.
    $cartTotal = 50.0;
    $cart = new class ($cartTotal) {
        public $total;
        public $cleared = 0;
        public function __construct($total) { $this->total = $total; }
        public function getTotal() { return $this->total; }
        public function clear() { $this->cleared++; }
    };
    $catalogReg = new FakeAdminControllerRegistry(array(
        'application' => 'Catalog',
        'config_language' => 'de-de',
        'payment_paymos_status' => '1',
        'payment_paymos_credentials' => '',
        'payment_paymos_sort_order' => '3',
    ));
    $catalogReg->set('cart', $cart);
    $model = new \Opencart\Catalog\Model\Extension\Paymos\Payment\Paymos($catalogReg);

    assertSameValue(array(), $model->getMethods(), 'Unconnected store (empty credentials) must hide Paymos at checkout.');
    $catalogReg->get('config')->set('payment_paymos_credentials', 'sealed-envelope');
    $cart->total = 0.0;
    assertSameValue(array(), $model->getMethods(), 'Zero-total cart must hide Paymos at checkout.');
    $cart->total = 42.50;
    $methods = $model->getMethods();
    assertSameValue('paymos.paymos', $methods['option']['paymos']['code'], 'Enabled, connected, positive cart exposes Paymos.');

    // 2. OrderAmount rejects zero and negative totals.
    foreach (array('0', '0.00', '-10.00') as $badTotal) {
        $threw = false;
        try {
            OrderAmount::inOrderCurrency(opencart_order(array('total' => $badTotal)), new FakeOpenCartCurrency());
        } catch (RuntimeException $e) {
            $threw = true;
        }
        assertTrueValue($threw, 'OrderAmount must reject non-positive total ' . $badTotal);
    }

    // 3. Catalog index() passes language=... and $js=true + error_checkout.
    $controller = new class ($catalogReg) extends \Opencart\Catalog\Controller\Extension\Paymos\Payment\Paymos {
        public $checkoutCallback;
        protected function checkoutRunner(): GatewayCheckout
        {
            return call_user_func($this->checkoutCallback);
        }
    };
    $controller->index();
    $viewData = $catalogReg->views[0]['data'];
    assertContainsValue('language=de-de', $viewData['action'], 'Catalog index action must carry language query param.');
    assertFalseValue(strpos($viewData['action'], '&amp;') !== false, 'Catalog index action must pass $js=true.');
    assertSameValue('error_checkout', $viewData['error_checkout'], 'Catalog index must expose localized error_checkout.');

    // 4. Catalog confirm() rejects GET (405), rejects non-array payment_method, and clears cart/session on success.
    $catalogReg->get('request')->server['REQUEST_METHOD'] = 'GET';
    http_response_code(200);
    $controller->confirm();
    assertSameValue(405, http_response_code(), 'Catalog confirm() must reject GET with 405.');

    $catalogReg->get('request')->server['REQUEST_METHOD'] = 'POST';
    $catalogReg->models['checkout/order'] = new class {
        public function getOrder($id) { return (int) $id === 42 ? opencart_order() : array(); }
    };
    $catalogReg->set('db', new RefundTestDb());
    $catalogReg->get('session')->data = array(
        'order_id' => 42,
        'payment_method' => 'paymos.paymos', // scalar instead of OC4 array
    );
    http_response_code(200);
    $controller->confirm();
    assertTrueValue(isset(json_decode($catalogReg->get('response')->output, true)['error']), 'Non-array payment_method must be rejected safely.');

    // Success clears cart and all 8 checkout session keys.
    $catalogReg->get('session')->data = array(
        'order_id' => 42,
        'payment_method' => array('code' => 'paymos.paymos'),
        'payment_methods' => array('paymos' => array()),
        'shipping_method' => array('code' => 'flat.flat'),
        'shipping_methods' => array('flat' => array()),
        'comment' => 'Leave at door',
        'coupon' => 'VIP',
        'reward' => 10,
        'customer_id' => 77,
    );
    $store = new InMemoryInvoiceStore();
    $adapter = new FakeOpenCartAdapter();
    $transport = new MockTransport(array(new HttpResponse(201, json_encode(array(
        'invoice_id' => 'inv_cart_clear',
        'status' => 'awaiting_client',
        'payment_url' => 'https://checkout.paymos.test/inv_cart_clear',
    )), array())));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $settings = opencart_settings();
    $controller->checkoutCallback = static function () use ($store, $adapter, $client) {
        return new GatewayCheckout($store, $adapter, static function () use ($client) { return $client; });
    };
    $controller->confirm();
    $out = json_decode($catalogReg->get('response')->output, true);
    assertSameValue('https://checkout.paymos.test/inv_cart_clear', $out['redirect'], 'Successful confirm returns redirect URL.');
    assertSameValue(1, $cart->cleared, 'Successful confirm must clear the cart.');
    foreach (array('order_id', 'shipping_method', 'shipping_methods', 'payment_method', 'payment_methods', 'comment', 'coupon', 'reward') as $k) {
        assertFalseValue(array_key_exists($k, $catalogReg->get('session')->data), 'Checkout session key must be unset: ' . $k);
    }
    assertSameValue(77, $catalogReg->get('session')->data['customer_id'], 'Unrelated session keys like customer_id must remain.');

    // 5. Catalog success() redirects to checkout/success with language and $js=true.
    $controller->success();
    assertContainsValue('checkout/success', $catalogReg->get('response')->redirectedTo, 'success() redirects to checkout/success.');
    assertContainsValue('language=de-de', $catalogReg->get('response')->redirectedTo, 'success() preserves language.');
    assertFalseValue(strpos($catalogReg->get('response')->redirectedTo, '&amp;') !== false, 'success() redirect URL must not contain &amp;.');
}

function test_opencart_bug06_and_07_admin_csrf_post_allowlist_and_return_url_decode()
{
    $tempDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'paymos-oc-admin-test-' . bin2hex(random_bytes(6));
    mkdir($tempDir, 0700, true);
    try {
        EncryptionKey::useEnvironmentForTests($tempDir, 'pw', 'db');
        $reg = new FakeAdminControllerRegistry(array('config_url' => 'https://store.example'));
        $settingsModel = new FakeSettingModel();
        $settingsModel->groups['payment_paymos'] = array(
            'payment_paymos_credentials' => 'existing-cred-envelope',
            'payment_paymos_connect_state' => 'existing-connect-envelope',
        );
        $reg->models['setting/setting'] = $settingsModel;
        $reg->get('config')->set('payment_paymos_credentials', 'existing-cred-envelope');
        $reg->get('config')->set('payment_paymos_connect_state', 'existing-connect-envelope');

        $captured = array();
        $transport = new MockTransport(array(
            new HttpResponse(200, json_encode(array(
                'device_code' => 'dev_1',
                'user_code' => 'ABCD-1234',
                'verification_uri_complete' => 'https://app.paymos.io/connect?code=ABCD-1234',
                'expires_in' => 600,
                'interval' => 5,
            )), array()),
        ));
        $controller = new class ($reg, $transport) extends \Opencart\Admin\Controller\Extension\Paymos\Payment\Paymos {
            private $transport;
            public function __construct($reg, $transport) { parent::__construct($reg); $this->transport = $transport; }
            protected function connectClient(): DeviceConnectClient
            {
                return new DeviceConnectClient('https://app.paymos.io', $this->transport);
            }
        };

        // 1. All 4 admin endpoints reject GET with HTTP 405 before mutating anything.
        foreach (array('save', 'connectStart', 'connectPoll', 'reconcile') as $action) {
            $reg->get('request')->server['REQUEST_METHOD'] = 'GET';
            http_response_code(200);
            $controller->{$action}();
            assertSameValue(405, http_response_code(), $action . ' must reject GET with 405.');
        }

        // 2. Wrong user_token is rejected on all 4 endpoints.
        $reg->get('request')->server['REQUEST_METHOD'] = 'POST';
        $reg->get('request')->get['user_token'] = 'wrong-token';
        foreach (array('save', 'connectStart', 'connectPoll', 'reconcile') as $action) {
            $controller->{$action}();
            $body = json_decode($reg->get('response')->output, true);
            assertTrueValue(isset($body['error']) && !isset($body['success']), $action . ' must reject wrong user_token.');
        }
        assertSameValue(0, count($settingsModel->edits), 'Rejected requests must never write settings.');

        // 3. save() uses strict 10-field allowlist & preserves BOTH credentials and connect_state.
        $reg->get('request')->get['user_token'] = 'tok-secret-123';
        $reg->get('request')->post = array(
            'payment_paymos_status' => '1',
            'payment_paymos_mode' => 'BOGUS',
            'payment_paymos_title' => '  Crypto  ',
            'payment_paymos_button_text' => '  Pay Now  ',
            'payment_paymos_pending_status_id' => '0',
            'payment_paymos_confirming_status_id' => '12',
            'payment_paymos_paid_status_id' => '-5',
            'payment_paymos_failed_status_id' => '14',
            'payment_paymos_cancelled_status_id' => 'abc',
            'payment_paymos_sort_order' => '4',
            'payment_paymos_credentials' => 'INJECTED',
            'payment_paymos_connect_state' => 'INJECTED',
            'payment_paymos_injected_extra' => 'evil',
        );
        $controller->save();
        $saved = $settingsModel->groups['payment_paymos'];
        assertSameValue('1', $saved['payment_paymos_status'], 'status saved.');
        assertSameValue('sandbox', $saved['payment_paymos_mode'], 'invalid mode falls back to sandbox.');
        assertSameValue('Crypto', $saved['payment_paymos_title'], 'title trimmed.');
        assertSameValue(1, $saved['payment_paymos_pending_status_id'], '0 status falls back to pending default 1.');
        assertSameValue(12, $saved['payment_paymos_confirming_status_id'], 'valid confirming status saved.');
        assertSameValue(5, $saved['payment_paymos_paid_status_id'], 'negative status falls back to paid default 5.');
        assertSameValue(14, $saved['payment_paymos_failed_status_id'], 'valid failed status saved.');
        assertSameValue(7, $saved['payment_paymos_cancelled_status_id'], 'non-numeric status falls back to cancelled default 7.');
        assertSameValue(4, $saved['payment_paymos_sort_order'], 'sort_order cast to int.');
        assertSameValue('existing-cred-envelope', $saved['payment_paymos_credentials'], 'credentials preserved, never overwritten by POST.');
        assertSameValue('existing-connect-envelope', $saved['payment_paymos_connect_state'], 'connect_state preserved, never wiped by save().');
        assertFalseValue(array_key_exists('payment_paymos_injected_extra', $saved), 'unknown POST keys must never be persisted.');

        // 4. connectStart() decodes HTML entities (`&amp;` -> `&`) from Request::clean().
        $reg->get('request')->post = array(
            'paymos_return_url' => 'https://store.example/admin/index.php?route=extension/paymos/payment/paymos&amp;user_token=tok-secret-123',
        );
        $controller->connectStart();
        $startOut = json_decode($reg->get('response')->output, true);
        assertSameValue('ABCD-1234', $startOut['success']['user_code'], 'connectStart succeeds on OC 4.1 without config_encryption.');
        $verificationQuery = array();
        parse_str((string) parse_url($startOut['success']['verification_url'], PHP_URL_QUERY), $verificationQuery);
        assertSameValue(
            'https://store.example/admin/index.php?route=extension/paymos/payment/paymos&user_token=tok-secret-123',
            $verificationQuery['return_url'] ?? '',
            'connectStart must decode &amp; back to & before embedding return_url.'
        );
    } finally {
        @unlink($tempDir . DIRECTORY_SEPARATOR . 'paymos.key');
        @rmdir($tempDir);
    }
}

function test_opencart_bug08_multistore_orders_refund_and_reconcile_and_pin_store_id()
{
    $f = opencart_refund_fixture();
    $f['db']->tables['order'][0]['store_id'] = '3';
    $panel = $f['adapter']->panel(42, null);
    assertSameValue(null, $panel['unavailable_reason'], 'Multi-store order (store_id=3) must open refund panel.');
    assertTrueValue($panel['can_full'], 'Multi-store order allows full refund.');

    $intent = $f['adapter']->submit(42, null, array('mode' => 'full', 'request_token' => 'multistore-token-01'));
    assertSameValue('3', $intent->fullDraft()['store_id'], 'full_draft must pin the order store_id.');

    $f['server']->refunds[$intent->withdrawalId()]['status'] = 'completed';
    assertSameValue('apply_completed', $f['adapter']->reconcile($intent->operationId()), 'Multi-store refund reconciles and projects cleanly.');
    assertSameValue(1, count($f['db']->tables['order_history']), 'History written for multi-store order.');

    // Changing store_id mid-refund must fail closed to review.
    $f2 = opencart_refund_fixture();
    $f2['db']->tables['order'][0]['store_id'] = '3';
    $intent2 = $f2['adapter']->submit(42, null, array('mode' => 'full', 'request_token' => 'multistore-token-02'));
    $f2['db']->tables['order'][0]['store_id'] = '4';
    $f2['server']->refunds[$intent2->withdrawalId()]['status'] = 'completed';
    assertSameValue('show_review', $f2['adapter']->reconcile($intent2->operationId()), 'Changing store_id mid-refund must block projection.');
    assertSameValue(0, count($f2['db']->tables['order_history']), 'No history written when store_id changed.');
}

function test_opencart_bug09_config_status_id_per_action_defaults()
{
    $settings = opencart_settings(array(
        'payment_paymos_pending_status_id' => '',
        'payment_paymos_confirming_status_id' => '0',
        'payment_paymos_paid_status_id' => '',
        'payment_paymos_failed_status_id' => null,
        'payment_paymos_cancelled_status_id' => '',
    ));
    $config = Config::fromSettings($settings);
    assertSameValue(1, $config->statusId('pending'), 'pending default is 1.');
    assertSameValue(2, $config->statusId('confirming'), 'confirming default is 2.');
    assertSameValue(5, $config->statusId('paid'), 'paid default is 5 (not 1!).');
    assertSameValue(10, $config->statusId('failed'), 'failed default is 10.');
    assertSameValue(7, $config->statusId('cancelled'), 'cancelled default is 7.');
}

function test_opencart_bug10_reconciler_skips_unpaid_cleanly_and_fails_closed_on_missing_or_wrong_fields()
{
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'opencart_order_id' => 42, 'paymos_invoice_id' => 'inv_wait', 'external_order_id' => 'oc_42_0',
        'environment' => 'sandbox', 'project_id' => 'prj_123', 'amount' => '100.00', 'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_wait', 'status' => 'created', 'renew_count' => 0,
        'created_at' => date('Y-m-d H:i:s', 1708990000),
    ));
    $adapter = new FakeOpenCartAdapter();
    $transport = new MockTransport(array(
        new HttpResponse(200, json_encode(array(
            'invoice_id' => 'inv_wait', 'project_id' => 'prj_123', 'status' => 'awaiting_client', 'is_test' => true,
            'order' => array('external_id' => 'oc_42_0', 'amount' => '100.00', 'currency' => 'USD'),
        )), array()),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $res = (new Reconciler($store, $adapter, static function () use ($client) { return $client; }))
        ->runDetailed(opencart_settings(), 1709000000);
    assertSameValue(1, $res['checked'], 'Normal awaiting_client invoice must be counted as checked.');
    assertSameValue(0, $res['applied'], 'Normal awaiting_client invoice applies nothing.');
    assertSameValue(0, $res['failed'], 'Normal awaiting_client invoice must NOT be treated as a mismatch error.');
    assertSameValue(array(), $res['errors'], 'No error messages for normal unpaid invoice.');

    // Missing required fields OR wrong is_test must fail closed.
    $badPayloads = array(
        'missing_project_id' => array('invoice_id' => 'inv_wait', 'status' => 'paid', 'is_test' => true, 'order' => array('external_id' => 'oc_42_0', 'amount' => '100.00', 'currency' => 'USD')),
        'missing_external_id' => array('invoice_id' => 'inv_wait', 'project_id' => 'prj_123', 'status' => 'paid', 'is_test' => true, 'order' => array('amount' => '100.00', 'currency' => 'USD')),
        'missing_amount' => array('invoice_id' => 'inv_wait', 'project_id' => 'prj_123', 'status' => 'paid', 'is_test' => true, 'order' => array('external_id' => 'oc_42_0', 'currency' => 'USD')),
        'missing_currency' => array('invoice_id' => 'inv_wait', 'project_id' => 'prj_123', 'status' => 'paid', 'is_test' => true, 'order' => array('external_id' => 'oc_42_0', 'amount' => '100.00')),
        'missing_is_test' => array('invoice_id' => 'inv_wait', 'project_id' => 'prj_123', 'status' => 'paid', 'order' => array('external_id' => 'oc_42_0', 'amount' => '100.00', 'currency' => 'USD')),
        'wrong_is_test' => array('invoice_id' => 'inv_wait', 'project_id' => 'prj_123', 'status' => 'paid', 'is_test' => false, 'order' => array('external_id' => 'oc_42_0', 'amount' => '100.00', 'currency' => 'USD')),
        'string_is_test' => array('invoice_id' => 'inv_wait', 'project_id' => 'prj_123', 'status' => 'paid', 'is_test' => 'true', 'order' => array('external_id' => 'oc_42_0', 'amount' => '100.00', 'currency' => 'USD')),
    );
    foreach ($badPayloads as $label => $bad) {
        $caseAdapter = new FakeOpenCartAdapter();
        $badClient = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), new MockTransport(array(
            new HttpResponse(200, json_encode($bad), array()),
        )));
        $badRes = (new Reconciler($store, $caseAdapter, static function () use ($badClient) { return $badClient; }))
            ->runDetailed(opencart_settings(), 1709000000);
        assertSameValue(1, $badRes['failed'], $label . ': must fail closed.');
        assertSameValue(0, $badRes['applied'], $label . ': must not apply.');
        assertSameValue(0, count($caseAdapter->histories), $label . ': must not mutate order.');
    }
}

function test_opencart_bug12_validation_400_discards_creating_intent_and_reconciler_excludes_creating()
{
    $store = new InMemoryInvoiceStore();
    $adapter = new FakeOpenCartAdapter();
    $badProblem = new HttpResponse(400, json_encode(array(
        'type' => 'https://api.paymos.io/errors/validation',
        'title' => 'Bad Request',
        'status' => 400,
        'detail' => 'Amount below minimum.',
        'code' => 'amount_too_small',
    )), array('Content-Type' => 'application/problem+json'));
    $goodCreate = new HttpResponse(201, json_encode(array(
        'invoice_id' => 'inv_after_400',
        'status' => 'awaiting_client',
        'payment_url' => 'https://checkout.paymos.test/inv_after_400',
    )), array());
    $transport = new MockTransport(array($badProblem, $goodCreate));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $checkout = new GatewayCheckout($store, $adapter, static function () use ($client) { return $client; });

    $threw = false;
    try {
        $checkout->start(42, opencart_settings());
    } catch (ValidationException $e) {
        $threw = true;
    }
    assertTrueValue($threw, 'HTTP 400 must throw ValidationException.');
    assertSameValue(null, $store->findByOpenCartOrderId(42), 'Deterministic 400 must remove the pending creating intent.');

    // Subsequent checkout with updated total succeeds cleanly!
    $adapter->orders[42]['total'] = '150.00';
    $result = $checkout->start(42, opencart_settings());
    assertSameValue('inv_after_400', $result['invoice_id'], 'Order recovers cleanly after 400 instead of being bricked.');
    $secondPayload = json_decode($transport->requests()[1]['body'], true);
    assertSameValue('150.00', $secondPayload['amount'], 'Second attempt uses the updated order amount.');

    // InvoiceStore::findUnpaidRecent excludes `creating` in SQL and in-memory.
    $store->save(array(
        'opencart_order_id' => 99, 'paymos_invoice_id' => 'pending:oc_99_0', 'external_order_id' => 'oc_99_0',
        'environment' => 'sandbox', 'project_id' => 'prj_123', 'amount' => '10.00', 'currency' => 'USD',
        'payment_url' => '', 'status' => 'creating', 'renew_count' => 0,
    ));
    foreach ($store->findUnpaidRecent(50, 0) as $row) {
        assertTrueValue($row['status'] !== 'creating', 'InMemoryInvoiceStore::findUnpaidRecent must exclude creating rows.');
    }
    $sqlDb = new FakeOpenCartStoreDb();
    (new InvoiceStore($sqlDb))->findUnpaidRecent(50, 0);
    assertContainsValue("'creating'", $sqlDb->last('SELECT'), 'InvoiceStore::findUnpaidRecent SQL must exclude creating rows.');
}

function test_opencart_bug14_maintenance_bypass_only_allows_webhook_callback_and_registers_cleanly()
{
    $events = new NativeGuardEvents();
    $startup = new class {
        public $rows = array();
        public function getStartupByCode($code) { return $this->rows[$code] ?? array(); }
        public function deleteStartupByCode($code) { unset($this->rows[$code]); }
        public function addStartup(array $data) { $this->rows[$data['code']] = $data; }
    };
    Installer::registerMaintenanceBypass($events, $startup);
    assertSameValue(2, count($events->rows), 'Registers both OC 4.0.2 and OC 4.1 maintenance bypass events.');
    assertTrueValue(isset($startup->rows[Installer::MAINTENANCE_STARTUP_CODE]), 'Registers native startup hook.');

    $reg = new FakeAdminControllerRegistry(array('application' => 'Catalog', 'config_maintenance' => '1'));
    $reg->get('request')->get = array('route' => 'common/home');
    $catalog = new \Opencart\Catalog\Controller\Extension\Paymos\Payment\Paymos($reg);
    $catalog->maintenanceStartup();
    assertSameValue('1', $reg->get('config')->get('config_maintenance'), 'Non-webhook routes must remain in Maintenance Mode.');

    $reg->get('request')->get = array('route' => 'extension/paymos/payment/paymos.callback');
    $catalog->maintenanceStartup();
    assertSameValue(0, $reg->get('config')->get('config_maintenance'), 'Webhook callback bypasses Maintenance Mode via startup.');

    $reg->get('config')->set('config_maintenance', '1');
    $route = 'startup/maintenance';
    $args = array();
    $catalog->maintenanceBefore($route, $args);
    assertSameValue(0, $reg->get('config')->get('config_maintenance'), 'Webhook callback bypasses Maintenance Mode via event.');

    $events->rows['third_party'] = array('code' => 'third_party');
    $startup->rows['third_party'] = array('code' => 'third_party');
    Installer::unregisterMaintenanceBypass($events, $startup);
    assertSameValue(array('third_party'), array_keys($events->rows), 'Unregister preserves other events.');
    assertSameValue(array('third_party'), array_keys($startup->rows), 'Unregister preserves other startup entries.');
}

function test_opencart_bug15_and_16_callback_http_mapping_headers_and_zero_pre_auth_ddl()
{
    // 1. Header fallback resolution.
    assertSameValue('sig_primary', \Opencart\Catalog\Controller\Extension\Paymos\Payment\Paymos::resolveSignatureHeader(
        array('HTTP_X_WEBHOOK_SIGNATURE' => 'sig_primary'), array('x-webhook-signature' => 'sig_other')
    ), 'HTTP_X_WEBHOOK_SIGNATURE takes precedence.');
    assertSameValue('sig_redirect', \Opencart\Catalog\Controller\Extension\Paymos\Payment\Paymos::resolveSignatureHeader(
        array('REDIRECT_HTTP_X_WEBHOOK_SIGNATURE' => 'sig_redirect'), array()
    ), 'REDIRECT_HTTP_X_WEBHOOK_SIGNATURE fallback works.');
    assertSameValue('sig_headers', \Opencart\Catalog\Controller\Extension\Paymos\Payment\Paymos::resolveSignatureHeader(
        array(), array('x-WeBhOoK-SiGnAtUrE' => 'sig_headers')
    ), 'Case-insensitive getallheaders() fallback works.');

    // 2. Non-POST returns 405 with Allow: POST, Content-Type charset, X-Content-Type-Options, and 0 DB queries!
    $reg = new FakeAdminControllerRegistry(array('application' => 'Catalog'));
    $countingDb = new class {
        public $queries = 0;
        public function query($sql) { $this->queries++; throw new RuntimeException('Should not query DB'); }
        public function escape($v) { return addslashes((string) $v); }
    };
    $reg->set('db', $countingDb);
    $reg->get('request')->server = array('REQUEST_METHOD' => 'GET');
    $rawBody = '';
    $hdrs = array();
    $cat = new class ($reg, $rawBody, $hdrs) extends \Opencart\Catalog\Controller\Extension\Paymos\Payment\Paymos {
        public $bodyToReturn = '';
        public $headersToReturn = array();
        protected function readRawBody(): string { return $this->bodyToReturn; }
        protected function requestHeaders(): ?array { return $this->headersToReturn; }
    };
    http_response_code(200);
    $cat->callback();
    assertSameValue(405, http_response_code(), 'Non-POST webhook must return 405.');
    assertSameValue(0, $countingDb->queries, 'Non-POST webhook must run 0 DB queries.');
    $headerBlob = implode("\n", $reg->get('response')->headers);
    assertContainsValue('Content-Type: text/plain; charset=utf-8', $headerBlob, 'Webhook must set text/plain UTF-8.');
    assertContainsValue('X-Content-Type-Options: nosniff', $headerBlob, 'Webhook must set nosniff.');
    assertContainsValue('Allow: POST', $headerBlob, '405 must set Allow: POST.');

    // 3. Unauthenticated POST (bad signature) must execute 0 DB queries (no pre-HMAC DDL, no RefundAdapter).
    opencart_settings();
    $reg->get('request')->server = array('REQUEST_METHOD' => 'POST');
    $cat->bodyToReturn = '{"event_id":"evt_unauth"}';
    $cat->headersToReturn = array('X-Webhook-Signature' => 't=1709000000,v1=' . str_repeat('0', 64));
    $cat->callback();
    assertSameValue(401, http_response_code(), 'Bad signature returns 401.');
    assertSameValue(0, $countingDb->queries, 'Unauthenticated webhook must execute ZERO DB/DDL queries.');

    // 4. Verified invoice event does NOT instantiate lazy RefundAdapter factory.
    $store = opencart_store_with_status('created');
    $adapter = new FakeOpenCartAdapter();
    $lazyBuilt = 0;
    $processor = new CallbackProcessor($adapter, $store, new InMemoryEventStore(), null, static function () use (&$lazyBuilt) {
        $lazyBuilt++;
        throw new RuntimeException('Should not construct RefundAdapter for invoice events.');
    });
    $body = json_encode(opencart_invoice_event('evt_lazy_inv', 'invoice.confirming', 'confirming'));
    $res = $processor->handle($body, opencart_signed_header('whsec_sandbox', $body, 1709000000), opencart_settings(), 1709000000);
    assertSameValue(200, $res->statusCode(), 'Invoice confirming event succeeds.');
    assertSameValue(0, $lazyBuilt, 'RefundAdapter must stay unconstructed for invoice.* events.');

    // 5. Status code mapping: 409 refund_payment_busy, 503 ApiException 429/5xx & transport, 500 PDO/lock/adapter.
    $storeBusy = opencart_store_with_status('created');
    $busyAdapter = new FakeOpenCartAdapter();
    $busyProc = new CallbackProcessor($busyAdapter, $storeBusy, new InMemoryEventStore(), static function () {
        throw new RuntimeException('Paymos HTTP error: Operation timed out');
    });
    $paidBody = json_encode(opencart_invoice_event('evt_503_transport', 'invoice.paid', 'paid'));
    assertSameValue(503, $busyProc->handle($paidBody, opencart_signed_header('whsec_sandbox', $paidBody, 1709000000), opencart_settings(), 1709000000)->statusCode(), 'cURL transport failure maps to 503.');

    foreach (array(429, 500, 503) as $upstreamStatus) {
        $apiProc = new CallbackProcessor($busyAdapter, $storeBusy, new InMemoryEventStore(), static function () use ($upstreamStatus) {
            throw ApiException::fromResponse($upstreamStatus, '{"detail":"busy"}');
        });
        $b = json_encode(opencart_invoice_event('evt_api_' . $upstreamStatus, 'invoice.paid', 'paid'));
        assertSameValue(503, $apiProc->handle($b, opencart_signed_header('whsec_sandbox', $b, 1709000000), opencart_settings(), 1709000000)->statusCode(), 'Upstream HTTP ' . $upstreamStatus . ' maps to 503.');
    }

    $pdoProc = new CallbackProcessor($busyAdapter, $storeBusy, new InMemoryEventStore(), static function () {
        throw new PDOException('MySQL server has gone away');
    });
    $pdoBody = json_encode(opencart_invoice_event('evt_pdo_500', 'invoice.paid', 'paid'));
    assertSameValue(500, $pdoProc->handle($pdoBody, opencart_signed_header('whsec_sandbox', $pdoBody, 1709000000), opencart_settings(), 1709000000)->statusCode(), 'PDOException maps to 500, never 400.');

    // refund_payment_busy -> 409
    $rf = opencart_refund_fixture();
    $rf['db']->busy = true;
    $wdBody = json_encode(array(
        'event_id' => 'evt_wd_busy', 'event_type' => 'withdrawal.completed', 'version' => 1, 'occurred_at' => 1709000000,
        'data' => array('withdrawal_id' => 'wd_1', 'invoice_id' => 'inv_123', 'project_id' => 'prj_123', 'is_test' => true),
    ));
    $rfBusyProc = new CallbackProcessor($rf['native'], $rf['invoices'], new InMemoryEventStore(), $rf['factory'], static function () {
        throw new RuntimeException('refund_payment_busy');
    });
    assertSameValue(409, $rfBusyProc->handle($wdBody, opencart_signed_header('whsec_sandbox', $wdBody, 1709000000), $rf['settings'], 1709000000)->statusCode(), 'refund_payment_busy maps to 409.');

    // Migrations::ensure memoization runs DDL only once per DB object.
    $memoDb = new FakeOpenCartStoreDb();
    Migrations::ensure($memoDb);
    $afterFirst = count($memoDb->queries);
    Migrations::ensure($memoDb);
    assertSameValue($afterFirst, count($memoDb->queries), 'Migrations::ensure must memoize per DB instance.');
}

function test_opencart_bug17_adapter_forwards_override_and_destroys_storefront_sessions()
{
    $histories = array();
    $storefrontSession = new class {
        public $destroyed = 0;
        public function destroy() { $this->destroyed++; }
    };
    $adminSession = new class {
        public $destroyed = 0;
        public function destroy() { $this->destroyed++; }
    };
    $storefront = new FakeOpenCartApplication('Catalog', array(
        'checkout/order' => static function () use (&$histories) {
            $model = new FakeOpenCartProxy();
            $model->addHistory = static function ($orderId, $statusId, $comment = '', $notify = false, $override = false) use (&$histories) {
                $histories[] = compact('orderId', 'statusId', 'comment', 'notify', 'override');
            };
            return $model;
        },
    ));
    $storefront->set('session', $storefrontSession);

    $admin = new FakeOpenCartApplication('Admin', array(
        'sale/order' => static function () {
            $model = new FakeOpenCartProxy();
            $model->getOrder = static function ($id) {
                return opencart_order(array('store_id' => '2', 'language_code' => 'en-gb'));
            };
            return $model;
        },
        'setting/store' => static function () use ($storefront) {
            $model = new FakeOpenCartProxy();
            $model->createStoreInstance = static function () use ($storefront) { return $storefront; };
            return $model;
        },
    ));
    $admin->set('session', $adminSession);

    $adapter = new OpenCartAdapter($admin);
    $adapter->addOrderHistory(42, 5, 'Internal note', false, true);
    assertSameValue(true, $histories[0]['override'], 'Admin storefront proxy must forward override=true.');
    $adapter->cleanupStorefronts();
    assertSameValue(1, $storefrontSession->destroyed, 'Created storefront session must be destroyed cleanly.');
    assertSameValue(0, $adminSession->destroyed, 'Parent admin session must never be destroyed.');
}

function test_opencart_bug22_uninstall_drops_all_refund_tables_and_reconcile_returns_json_on_error()
{
    // 1. Clean uninstall (0 refund intents) drops BOTH core tables AND all 5 refund tables!
    $db = new class {
        public $dropped = array();
        public function query($sql)
        {
            if (preg_match('/^DROP TABLE IF EXISTS `([^`]+)`/', $sql, $m)) {
                $this->dropped[] = $m[1];
            }
            return (object) array('num_rows' => 0, 'row' => array(), 'rows' => array());
        }
        public function escape($v) { return addslashes((string) $v); }
    };
    Installer::uninstall($db);
    $dropped = $db->dropped;
    sort($dropped);
    $expected = array_map(static function ($t) { return Migrations::table($t); }, array(
        'paymos_event', 'paymos_invoice', 'paymos_refund_discovery', 'paymos_refund_external',
        'paymos_refund_installation', 'paymos_refund_intent', 'paymos_refund_projection',
    ));
    sort($expected);
    assertSameValue($expected, $dropped, 'Clean uninstall must drop all 2 core and 5 refund tables.');

    // BUG-1198: Non-empty invoice bindings prevent dropping financial tables even when refund intent table is empty.
    $dbWithInvoices = new class {
        public $dropped = array();
        public function query($sql)
        {
            if (preg_match('/^DROP TABLE IF EXISTS `([^`]+)`/', $sql, $m)) {
                $this->dropped[] = $m[1];
            }
            if (strpos($sql, 'paymos_invoice') !== false && strpos($sql, 'SELECT 1') === 0) {
                return (object) array('num_rows' => 1, 'row' => array('1' => 1), 'rows' => array(array('1' => 1)));
            }
            return (object) array('num_rows' => 0, 'row' => array(), 'rows' => array());
        }
        public function escape($v) { return addslashes((string) $v); }
    };
    Installer::uninstall($dbWithInvoices);
    assertSameValue(array(), $dbWithInvoices->dropped, 'Uninstall must preserve financial tables when paymos_invoice has rows.');

    // 2. Admin reconcile() catches missing encryption key / DB failure and returns JSON error (not HTML 500).
    $reg = new FakeAdminControllerRegistry(array('payment_paymos_credentials' => 'not-valid-envelope'));
    $reg->set('db', new class {
        public function query($sql) { throw new RuntimeException('db_down_during_reconcile'); }
        public function escape($v) { return addslashes((string) $v); }
    });
    (new \Opencart\Admin\Controller\Extension\Paymos\Payment\Paymos($reg))->reconcile();
    $json = json_decode($reg->get('response')->output, true);
    assertSameValue('Paymos reconcile failed.', $json['error'], 'reconcile() must return safe generic JSON error on uncaught throwable without leaking internal details.');
    assertTrueValue(strpos(implode("\n", $reg->get('log')->lines), 'db_down_during_reconcile') !== false, 'reconcile() must still log internal failure details server-side.');
}

function test_opencart_bug23_24_25_27_28_low_priority_fixes()
{
    // Bug #23: Autoloader::register() is idempotent.
    Autoloader::register();
    $countBefore = count(spl_autoload_functions());
    Autoloader::register();
    Autoloader::register();
    assertSameValue($countBefore, count(spl_autoload_functions()), 'Autoloader::register() must be idempotent.');

    // Bug #24: InvoiceStore::synchronized() lock name <= 64 chars with DB name hash, and release failure does not mask action error.
    $db = new class {
        public $lockName = '';
        public function escape($v) { return addslashes((string) $v); }
        public function query($sql)
        {
            if (strpos($sql, 'SELECT DATABASE()') === 0) {
                return (object) array('row' => array('database_name' => 'very_long_opencart_database_name_1234567890'), 'rows' => array(), 'num_rows' => 1);
            }
            if (preg_match("/GET_LOCK\('([^']+)'/", $sql, $m)) {
                $this->lockName = $m[1];
                return (object) array('row' => array('acquired' => 1, 'owner_id' => '99'), 'rows' => array(), 'num_rows' => 1);
            }
            if (strpos($sql, 'SELECT IS_USED_LOCK(') === 0) {
                return (object) array('row' => array('owner_id' => '99', 'connection_id' => '99'), 'rows' => array(), 'num_rows' => 1);
            }
            if (strpos($sql, 'RELEASE_LOCK(') !== false) {
                throw new RuntimeException('connection_gone_during_release');
            }
            return (object) array('row' => array(), 'rows' => array(), 'num_rows' => 0);
        }
    };
    $caught = '';
    try {
        (new InvoiceStore($db))->synchronized(42, static function () {
            throw new RuntimeException('original_action_error');
        });
    } catch (RuntimeException $e) {
        $caught = $e->getMessage();
    }
    assertSameValue('original_action_error', $caught, 'Lock release error in finally must not mask original exception.');
    assertTrueValue(strlen($db->lockName) > 0 && strlen($db->lockName) <= 64, 'GET_LOCK key must stay <= 64 chars.');
    assertTrueValue(strpos($db->lockName, 'pmoc:') === 0, 'GET_LOCK key includes namespaced prefix.');

    // Bug #25: Direct web call to refundCron() with 0 args returns 403 Forbidden cleanly.
    $catReg = new FakeAdminControllerRegistry(array('application' => 'Catalog'));
    http_response_code(200);
    (new \Opencart\Catalog\Controller\Extension\Paymos\Payment\Paymos($catReg))->refundCron();
    assertSameValue(403, http_response_code(), 'Direct web call to refundCron() must return HTTP 403.');
    assertSameValue('Forbidden', $catReg->get('response')->output, 'Direct web call outputs Forbidden.');

    // Bug #27a: GatewayCheckout::snapshotMatches() uses AmountGuard::amountsEqual() ("100" == "100.00").
    $store = new InMemoryInvoiceStore();
    $store->save(array(
        'opencart_order_id' => 42, 'paymos_invoice_id' => 'inv_num', 'external_order_id' => 'oc_42_0',
        'environment' => 'sandbox', 'project_id' => 'prj_123', 'amount' => '100', 'currency' => 'USD',
        'payment_url' => 'https://checkout.paymos.test/inv_num', 'status' => 'awaiting_client', 'renew_count' => 0,
    ));
    $transport = new MockTransport(array(opencart_live_invoice_response('inv_num', 'awaiting_client', time() + 600)));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $res = (new GatewayCheckout($store, new FakeOpenCartAdapter(), static function () use ($client) { return $client; }))
        ->start(42, opencart_settings());
    assertSameValue('1', $res['reused'], '"100" snapshot and "100.00" order amount must match numerically.');

    // Bug #27b: RefundAdapter handles lowercase currency scale keys.
    $rf = opencart_refund_fixture();
    $rf['settings']['native_currency_scales'] = array('usd' => 2);
    $rfAdapter = new RefundAdapter($rf['store'], $rf['invoices'], $rf['native'], $rf['settings'], $rf['factory']);
    assertSameValue(null, $rfAdapter->panel(42, null)['unavailable_reason'], 'Lowercase currency scale key must match uppercase USD.');

    // Bug #28: RefundIntentStore::transaction() does not mask original error if ROLLBACK throws.
    $rbDb = new class (new RefundTestDb()) {
        private $inner;
        public function __construct(RefundTestDb $inner) { $this->inner = $inner; }
        public function escape($v) { return $this->inner->escape($v); }
        public function countAffected() { return $this->inner->countAffected(); }
        public function query($sql)
        {
            if ($sql === 'ROLLBACK') {
                throw new RuntimeException('connection_lost_during_rollback');
            }
            return $this->inner->query($sql);
        }
    };
    $rbStore = new RefundIntentStore($rbDb);
    $txError = '';
    try {
        $rbStore->withPaymentLock('opencart:42', static function () use ($rbStore) {
            $rbStore->transaction(static function () {
                throw new RuntimeException('primary_tx_failure');
            });
        });
    } catch (RuntimeException $e) {
        $txError = $e->getMessage();
    }
    assertSameValue('primary_tx_failure', $txError, 'ROLLBACK failure must never mask the primary transaction exception.');
}

function test_opencart_bug18_blocked_replacement_deduplicates_manual_review_notes()
{
    $store = opencart_store_with_existing_link('awaiting_client');
    $transport = new MockTransport(array(
        opencart_cannot_cancel('awaiting_payment'),
        opencart_live_invoice_response('inv_existing', 'awaiting_payment', time() + 600),
        opencart_cannot_cancel('awaiting_payment'),
        opencart_live_invoice_response('inv_existing', 'awaiting_payment', time() + 600),
    ));
    $client = new Client(new ClientConfig('pk_test_123', 'sk_test_123', 'https://api.paymos.test'), $transport);
    $adapter = new FakeOpenCartAdapter();
    $adapter->orders[42] = opencart_order(array('total' => '120.00', 'order_status_id' => 1));
    $checkout = new GatewayCheckout($store, $adapter, static function () use ($client) { return $client; });

    opencart_start_expecting_block($checkout);
    opencart_start_expecting_block($checkout);

    assertSameValue(1, count($adapter->histories), 'Repeated blocked replacement attempts must write only one review note.');
    assertSameValue(1, $adapter->histories[0]['order_status_id'], 'Blocked replacement must keep current status (1), never Processing (2).');
    assertTrueValue($adapter->histories[0]['override'], 'Blocked replacement note passes override=true.');
}

function test_opencart_bug02_admin_save_migrates_legacy_config_encryption_envelope()
{
    $tempDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'paymos-oc-mig-test-' . bin2hex(random_bytes(6));
    mkdir($tempDir, 0700, true);
    try {
        EncryptionKey::useEnvironmentForTests($tempDir, 'db-pass', 'oc_db');
        $legacyKey = 'old-oc-402-key';
        $legacyCreds = AesGcmEnvelope::seal(array(
            'schema' => 1,
            'environments' => array(
                'sandbox' => array(
                    'api_key' => 'pk_test_mig',
                    'api_secret' => 'sk_test_mig',
                    'project_id' => 'prj_mig',
                    'webhook_secret' => 'whsec_mig',
                ),
            ),
        ), $legacyKey, 'paymos-opencart-credentials-v1');

        $reg = new FakeAdminControllerRegistry(array(
            'config_encryption' => $legacyKey,
            'payment_paymos_credentials' => $legacyCreds,
        ));
        $settingsModel = new FakeSettingModel();
        $settingsModel->groups['payment_paymos'] = array('payment_paymos_credentials' => $legacyCreds);
        $reg->models['setting/setting'] = $settingsModel;
        $reg->get('request')->post = array('payment_paymos_status' => '1', 'payment_paymos_mode' => 'sandbox');

        (new \Opencart\Admin\Controller\Extension\Paymos\Payment\Paymos($reg))->save();

        $resealed = $settingsModel->groups['payment_paymos']['payment_paymos_credentials'];
        assertTrueValue($resealed !== $legacyCreds, 'Admin save() must re-seal legacy OC 4.0.2 credentials using new OC 4.1 key.');
        // Decrypt cleanly with NO config_encryption at all!
        $cfg = Config::fromSettings(array(
            'payment_paymos_mode' => 'sandbox',
            'payment_paymos_credentials' => $resealed,
            'payment_paymos_encryption_key' => EncryptionKey::resolveForRead(''),
        ));
        assertSameValue('pk_test_mig', $cfg->apiKey('sandbox'), 'Re-sealed credentials survive removal of config_encryption.');
    } finally {
        @unlink($tempDir . DIRECTORY_SEPARATOR . 'paymos.key');
        @rmdir($tempDir);
    }
}
