<?php
/**
 * Staff order endpoint (docs/live-chat/staff-order-endpoint.md): every
 * rejection returns the identical 404, the rate limit returns 429 after 30,
 * and a good pass returns the staff shape with no personal data.
 */

use PHPUnit\Framework\TestCase;

if (!class_exists('Zend_Log')) {
    class Zend_Log { const INFO = 6; }
}
if (!class_exists('Mage_Core_Controller_Front_Action')) {
    class Mage_Core_Controller_Front_Action
    {
        public static $request;
        public static $response;
        public function getRequest() { return self::$request; }
        public function getResponse() { return self::$response; }
    }
}

class Idea89_Test_Request
{
    public array $headers = [];
    public array $params = [];
    public function getHeader($n) { return $this->headers[$n] ?? false; }
    public function getParam($n) { return $this->params[$n] ?? null; }
}

class Idea89_Test_Response
{
    public array $headers = [];
    public int $code = 200;
    public string $body = '';
    public function setHeader($n, $v, $r = false) { $this->headers[$n] = $v; return $this; }
    public function setHttpResponseCode($c) { $this->code = $c; return $this; }
    public function setBody($b) { $this->body = $b; return $this; }
}

class Idea89_Test_Cache
{
    public array $store = [];
    public function load($k) { return $this->store[$k] ?? false; }
    public function save($d, $k, $tags = [], $ttl = null) { $this->store[$k] = $d; return true; }
}

class Idea89_Test_App
{
    public Idea89_Test_Cache $cache;
    public function __construct() { $this->cache = new Idea89_Test_Cache(); }
    public function getCache() { return $this->cache; }
    public function getStore() { return new Idea89_Test_DataObject(['id' => 1]); }
}

class Idea89_Test_Config
{
    public function __construct(private bool $on = true, private string $secret = 'sek', private string $key = 'key_abc') {}
    public function isEnabled() { return $this->on; }
    public function getSigningSecret() { return $this->secret; }
    public function getApiKey() { return $this->key; }
}

class Idea89_Test_OrderModel extends Idea89_Test_DataObject
{
    public ?Idea89_Test_DataObject $found = null;
    public function loadByIncrementId($id)
    {
        return ($this->found && $this->found->data['increment_id'] === $id) ? $this->found : new Idea89_Test_DataObject([]);
    }
}

class Mage_Sales_Model_Order extends Idea89_Test_DataObject {}

class Idea89_Test_Order extends Mage_Sales_Model_Order
{
    public array $items = [];
    public array $history = [];
    public $shipping = false;
    public function getAllVisibleItems() { return $this->items; }
    public function getStatusHistoryCollection() { return $this->history; }
    public function getTracksCollection() { return []; }
    public function getShippingAddress() { return $this->shipping; }
    public function getConfig() { return new class { public function getStatusLabel($s) { return ucfirst($s); } }; }
}

class Idea89_Test_Currency
{
    private string $code = '';
    public function setData($k, $v) { $this->code = $v; return $this; }
    public function format($amount, $o = [], $c = false) { return '£' . number_format($amount, 2); }
}

class Idea89_Test_Product extends Idea89_Test_DataObject
{
    public static array $byId = [];
    public function load($id, $field = null) { return new self(self::$byId[$id] ?? []); }
    public function getProductUrl() { return 'https://store.example/' . $this->data['url_key'] . '.html'; }
}

class Idea89_Test_MediaConfig
{
    public function getMediaUrl($f) { return 'https://store.example/media/catalog/product' . $f; }
}

class Idea89_Test_AdminHelper
{
    public ?string $url = 'https://store.example/admin/sales_order/view/order_id/45/';
    public function getUrl($route, $params = []) { return (string) $this->url; }
}

require_once IDEA89_M1_DIR . 'Model/StaffOrderPass.php';
require_once IDEA89_M1_DIR . 'Model/StaffOrderRateLimit.php';
require_once IDEA89_M1_DIR . 'Model/OrderSanitizer.php';
require_once IDEA89_M1_DIR . 'Model/TrackingUrlResolver.php';
require_once IDEA89_M1_DIR . 'controllers/StaffController.php';

class StaffOrderTest extends TestCase
{
    private const SECRET = 'sek';
    private const KEY    = 'key_abc';
    private const ORIGIN = 'https://app.idea89.com';
    private const NOT_FOUND = '{"error":"order_not_found"}';

    private Idea89_Test_Request $request;
    private Idea89_Test_Response $response;
    private Idea89_Test_OrderModel $orderModel;

    protected function setUp(): void
    {
        Mage::reset();
        Idea89_Test_Product::$byId = [
            123 => ['id' => 123, 'visibility' => 4, 'status' => 1, 'url_key' => 'lavender-candle', 'small_image' => '/l/a/lav.jpg'],
            124 => ['id' => 124, 'visibility' => 1, 'status' => 1, 'url_key' => 'hidden', 'small_image' => '/h.jpg'],
        ];
        Mage::$app = new Idea89_Test_App();
        $config = new Idea89_Test_Config();
        $this->orderModel = new Idea89_Test_OrderModel();
        $this->orderModel->found = $this->buildOrder();
        Mage::$models = [
            'idea89_assistant/orderTrackingConfig' => $config,
            'idea89_assistant/personalizationConfig' => $config,
            'idea89_assistant/staffOrderPass' => new Idea89_Assistant_Model_StaffOrderPass(),
            'idea89_assistant/staffOrderRateLimit' => new Idea89_Assistant_Model_StaffOrderRateLimit(),
            'idea89_assistant/orderSanitizer' => new Idea89_Assistant_Model_OrderSanitizer(),
            'idea89_assistant/trackingUrlResolver' => new Idea89_Assistant_Model_TrackingUrlResolver(),
            'sales/order' => $this->orderModel,
            'catalog/product' => new Idea89_Test_Product(),
            'catalog/product_media_config' => new Idea89_Test_MediaConfig(),
            'directory/currency' => new Idea89_Test_Currency(),
        ];
        Mage::$helpers['adminhtml'] = new Idea89_Test_AdminHelper();
        $this->request = new Idea89_Test_Request();
        $this->response = new Idea89_Test_Response();
        Mage_Core_Controller_Front_Action::$request = $this->request;
        Mage_Core_Controller_Front_Action::$response = $this->response;
        $this->request->headers['Origin'] = self::ORIGIN;
    }

    private function buildOrder(): Idea89_Test_Order
    {
        $o = new Idea89_Test_Order([
            'id' => 45, 'store_id' => 1, 'increment_id' => '100000023', 'status' => 'complete',
            'created_at' => '2026-12-01 10:20:30', 'order_currency_code' => 'GBP',
            'subtotal' => 30.0, 'shipping_amount' => 4.5, 'discount_amount' => -3.0, 'grand_total' => 31.5,
            'shipping_description' => 'Royal Mail Tracked 48', 'customer_email' => ' Jane@Example.com ',
            'customer_firstname' => 'Jane', 'status_label' => 'Complete',
        ]);
        $o->items = [
            new Idea89_Test_DataObject(['name' => 'Lavender candle', 'sku' => 'CAN-LAV', 'qty_ordered' => 2, 'price' => 15.0, 'row_total' => 30.0, 'product_id' => 123]),
            new Idea89_Test_DataObject(['name' => 'Gone', 'sku' => 'X', 'qty_ordered' => 1, 'price' => 1.0, 'row_total' => 1.0, 'product_id' => 124]),
        ];
        $o->shipping = new Idea89_Test_DataObject(['postcode' => 'sw1a 1aa', 'firstname' => 'Jane', 'telephone' => '0123']);
        $o->history = [
            new Idea89_Test_DataObject(['status' => 'complete', 'created_at' => '2026-12-02 09:00:00', 'comment' => 'PRIVATE NOTE']),
            new Idea89_Test_DataObject(['status' => 'processing', 'created_at' => '2026-12-01 10:20:30', 'comment' => 'secret']),
            new Idea89_Test_DataObject(['status' => 'processing', 'created_at' => '2026-12-01 11:00:00', 'comment' => 'another']),
        ];
        return $o;
    }

    private function pass(array $override = [], string $secret = self::SECRET): string
    {
        $now = time();
        $payload = array_merge([
            'v' => 1, 'aud' => 'staff_order', 'store_ref' => self::KEY, 'order_ref' => '100000023',
            'email_hash' => null, 'ship_hash' => null, 'member' => 'mem_1', 'iat' => $now, 'exp' => $now + 120,
        ], $override);
        $p = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');
        $m = rtrim(strtr(base64_encode(hash_hmac('sha256', $p, $secret, true)), '+/', '-_'), '=');
        return $p . '.' . $m;
    }

    private function call(string $pass): void
    {
        $this->request->params['pass'] = $pass;
        (new Idea89_Assistant_StaffController())->orderAction();
    }

    private function assertRejected(): void
    {
        $this->assertSame(404, $this->response->code);
        $this->assertSame(self::NOT_FOUND, $this->response->body);
        $this->assertSame('no-store', $this->response->headers['Cache-Control']);
    }

    public function testBadMacIsRejected(): void
    {
        $this->call($this->pass([], 'wrong-secret'));
        $this->assertRejected();
        // The Origin itself was allowed, so CORS is present and the body is the shared 404.
        $this->assertSame(self::ORIGIN, $this->response->headers['Access-Control-Allow-Origin']);
    }

    public function testExpiredPassIsRejected(): void
    {
        $this->call($this->pass(['iat' => time() - 200, 'exp' => time() - 80]));
        $this->assertRejected();
    }

    public function testOverlongLifetimeIsRejected(): void
    {
        $this->call($this->pass(['exp' => time() + 301]));
        $this->assertRejected();
    }

    public function testWrongAudienceIsRejected(): void
    {
        $this->call($this->pass(['aud' => 'identity']));
        $this->assertRejected();
    }

    public function testWrongStoreRefIsRejected(): void
    {
        $this->call($this->pass(['store_ref' => 'other_key']));
        $this->assertRejected();
    }

    public function testMissingOriginIsRejectedWithoutCorsHeader(): void
    {
        unset($this->request->headers['Origin']);
        $this->call($this->pass());
        $this->assertRejected();
        $this->assertArrayNotHasKey('Access-Control-Allow-Origin', $this->response->headers);
    }

    public function testWrongOriginIsRejectedWithoutCorsHeader(): void
    {
        $this->request->headers['Origin'] = 'https://evil.example';
        $this->call($this->pass());
        $this->assertRejected();
        $this->assertArrayNotHasKey('Access-Control-Allow-Origin', $this->response->headers);
    }

    public function testDeveloperOriginsOnlyInDeveloperMode(): void
    {
        $this->request->headers['Origin'] = 'http://localhost:3001';
        $this->call($this->pass());
        $this->assertRejected();

        Mage::$developerMode = true;
        $this->response->headers = [];
        $this->call($this->pass());
        $this->assertSame(200, $this->response->code);
        $this->assertSame('http://localhost:3001', $this->response->headers['Access-Control-Allow-Origin']);
    }

    public function testOrderNotFoundIsTheSame404WithCors(): void
    {
        $this->call($this->pass(['order_ref' => '999']));
        $this->assertRejected();
        $this->assertSame(self::ORIGIN, $this->response->headers['Access-Control-Allow-Origin']);
    }

    public function testOrderOnAnotherStoreIsNotFound(): void
    {
        $this->orderModel->found->data['store_id'] = 2;
        $this->call($this->pass());
        $this->assertRejected();
    }

    public function testMalformedPassesAreRejected(): void
    {
        foreach (['', 'abc', 'a.b.c', '.', 'a.'] as $bad) {
            $this->response = new Idea89_Test_Response();
            Mage_Core_Controller_Front_Action::$response = $this->response;
            $this->call($bad);
            $this->assertRejected();
        }
        $this->response = new Idea89_Test_Response();
        Mage_Core_Controller_Front_Action::$response = $this->response;
        $this->call($this->pass(['order_ref' => str_repeat('1', 33)]));
        $this->assertRejected();
    }

    public function testDisabledFeatureIsRejected(): void
    {
        Mage::$models['idea89_assistant/orderTrackingConfig'] = new Idea89_Test_Config(false);
        $this->call($this->pass());
        $this->assertRejected();
    }

    public function testRateLimitReturns429AfterThirty(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->response = new Idea89_Test_Response();
            Mage_Core_Controller_Front_Action::$response = $this->response;
            $this->call($this->pass(['order_ref' => '999'])); // not found still counts
            $this->assertSame(404, $this->response->code);
        }
        $this->response = new Idea89_Test_Response();
        Mage_Core_Controller_Front_Action::$response = $this->response;
        $this->call($this->pass());
        $this->assertSame(429, $this->response->code);
        $body = json_decode($this->response->body, true);
        $this->assertSame('rate_limited', $body['error']);
        $this->assertGreaterThan(0, $body['retry_after']);
        $this->assertSame((string) $body['retry_after'], $this->response->headers['Retry-After']);
    }

    public function testRejectedPassesDoNotCountTowardsTheLimit(): void
    {
        for ($i = 0; $i < 40; $i++) {
            $this->call($this->pass([], 'wrong'));
        }
        $this->call($this->pass());
        $this->assertSame(200, $this->response->code);
    }

    public function testGoodPassReturnsStaffShape(): void
    {
        $this->call($this->pass());
        $this->assertSame(200, $this->response->code);
        $this->assertSame(self::ORIGIN, $this->response->headers['Access-Control-Allow-Origin']);
        $this->assertSame('Origin', $this->response->headers['Vary']);
        $this->assertSame('no-store', $this->response->headers['Cache-Control']);
        $this->assertSame('application/json', $this->response->headers['Content-Type']);

        $o = json_decode($this->response->body, true)['order'];
        $this->assertSame('100000023', $o['increment_id']);
        $this->assertSame('complete', $o['status']);
        $this->assertSame('GBP', $o['currency']);
        $this->assertSame('2026-12-01T10:20:30+00:00', $o['placed_at']);
        $this->assertSame('£30.00', $o['subtotal_formatted']);
        $this->assertSame('£4.50', $o['shipping_formatted']);
        $this->assertSame('-£3.00', $o['discount_formatted']);
        $this->assertSame('£31.50', $o['total_formatted']);
        $this->assertSame('Royal Mail Tracked 48', $o['shipping_method']);
        $this->assertSame('123', $o['items'][0]['product_id']);
        $this->assertSame('https://store.example/lavender-candle.html', $o['items'][0]['url']);
        $this->assertSame('https://store.example/media/catalog/product/l/a/lav.jpg', $o['items'][0]['image']);
        $this->assertNull($o['items'][1]['url']);
        $this->assertNull($o['items'][1]['image']);
        $this->assertSame('https://store.example/admin/sales_order/view/order_id/45/', $o['admin_url']);
        $this->assertSame('not_given', $o['email_match']);
        $this->assertSame('not_given', $o['ship_match']);
        // status changes only, oldest first, no comments
        $this->assertSame(['Processing', 'Complete'], array_column($o['history'], 'status_label'));
        $this->assertSame([], $o['tracking']);
    }

    public function testResponseHasNoPersonalOrPaymentData(): void
    {
        $this->call($this->pass(['email_hash' => Idea89_Assistant_Model_StaffOrderPass::hashEmail('jane@example.com')]));
        $raw = $this->response->body;
        foreach (['jane', 'Jane', 'example.com', '0123', 'SW1A', 'PRIVATE NOTE', 'secret', 'another'] as $leak) {
            $this->assertStringNotContainsString($leak, $raw);
        }
        $flat = $this->allKeys(json_decode($raw, true));
        foreach ($flat as $k) {
            $this->assertDoesNotMatchRegularExpression('/email_addr|^email$|address|phone|telephone|name_first|firstname|lastname|customer|payment|comment|postcode|ip$/', $k);
        }
    }

    private function allKeys($data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k)) {
                $out[] = $k;
            }
            if (is_array($v)) {
                $out = array_merge($out, $this->allKeys($v));
            }
        }
        return $out;
    }

    public function testEmailAndPostcodeMatching(): void
    {
        $email = Idea89_Assistant_Model_StaffOrderPass::hashEmail('JANE@example.com ');
        $post  = Idea89_Assistant_Model_StaffOrderPass::hashPostcode('SW1A 1AA');
        $this->call($this->pass(['email_hash' => $email, 'ship_hash' => $post]));
        $o = json_decode($this->response->body, true)['order'];
        $this->assertSame('yes', $o['email_match']);
        $this->assertSame('yes', $o['ship_match']);

        $this->call($this->pass([
            'email_hash' => Idea89_Assistant_Model_StaffOrderPass::hashEmail('other@example.com'),
            'ship_hash'  => Idea89_Assistant_Model_StaffOrderPass::hashPostcode('M1 1AA'),
        ]));
        $o = json_decode($this->response->body, true)['order'];
        $this->assertSame('no', $o['email_match']);
        $this->assertSame('no', $o['ship_match']);
    }

    public function testNoShippingAddressIsNotGiven(): void
    {
        $this->orderModel->found->shipping = false;
        $this->call($this->pass(['ship_hash' => Idea89_Assistant_Model_StaffOrderPass::hashPostcode('SW1A 1AA')]));
        $this->assertSame('not_given', json_decode($this->response->body, true)['order']['ship_match']);
    }

    public function testNoDiscountAndUnbuildableAdminUrlAreNull(): void
    {
        $this->orderModel->found->data['discount_amount'] = 0;
        Mage::$helpers['adminhtml']->url = '';
        $this->call($this->pass());
        $o = json_decode($this->response->body, true)['order'];
        $this->assertNull($o['discount_formatted']);
        $this->assertNull($o['admin_url']);
    }

    public function testHistoryIsCappedAtTwenty(): void
    {
        $this->orderModel->found->history = [];
        for ($i = 0; $i < 30; $i++) {
            $this->orderModel->found->history[] = new Idea89_Test_DataObject([
                'status' => 's' . $i, 'created_at' => gmdate('Y-m-d H:i:s', 1766400000 + $i * 60),
            ]);
        }
        $this->call($this->pass());
        $h = json_decode($this->response->body, true)['order']['history'];
        $this->assertCount(20, $h);
        $this->assertSame('S29', $h[18]['status_label']);
        $this->assertSame('Complete', $h[19]['status_label']);
    }

    public function testHistoryEndsAtTheCurrentStatusWhenNoRowWasWrittenForIt(): void
    {
        $this->orderModel->found->data['updated_at'] = '2026-12-04 08:00:00';
        $this->orderModel->found->history = [
            new Idea89_Test_DataObject(['status' => 'pending', 'created_at' => '2026-12-01 10:20:30']),
            new Idea89_Test_DataObject(['status' => 'processing', 'created_at' => '2026-12-02 09:00:00']),
        ];
        $this->call($this->pass());
        $h = json_decode($this->response->body, true)['order']['history'];
        $this->assertSame(['Pending', 'Processing', 'Complete'], array_column($h, 'status_label'));
        $this->assertSame('2026-12-04T08:00:00+00:00', $h[2]['at']);
    }

    public function testLogsNeverContainPassOrHashes(): void
    {
        $pass = $this->pass(['email_hash' => str_repeat('a', 64)]);
        $this->call($pass);
        $this->call('bad.pass');
        $this->assertNotEmpty(Mage::$logs);
        foreach (Mage::$logs as $line) {
            $this->assertStringNotContainsString($pass, $line);
            $this->assertStringNotContainsString(str_repeat('a', 64), $line);
            $this->assertStringNotContainsString('Jane', $line);
        }
        $this->assertSame('[idea89-staff-order] match order_ref=100000023 member=mem_1', Mage::$logs[0]);
    }

    public function testShopperSanitizerOutputIsUnchanged(): void
    {
        $s = new Idea89_Assistant_Model_OrderSanitizer();
        $out = $s->sanitize($this->buildOrder(), true);
        $this->assertSame(
            ['increment_id', 'placed_at', 'status', 'status_label', 'total_formatted', 'item_count', 'shipping_method', 'items', 'tracking'],
            array_keys($out)
        );
    }
}
