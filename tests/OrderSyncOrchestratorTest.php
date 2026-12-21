<?php

namespace Puleeno\NhanhVn\Syncer\Tests;

use PHPUnit\Framework\TestCase;
use Puleeno\NhanhVn\Entities\Order\OrderSearchResponse;
use Puleeno\NhanhVn\Syncer\Sync\OrderSyncOrchestrator;

/**
 * Order sync regression tests.
 *
 * Fixtures mirror the real Nhanh.vn v3 order payload shape (data nested under
 * info / channel / shippingAddress / products / carrier / payment) and assert
 * that the resulting WooCommerce order contains valid WooCommerce data.
 */
class OrderSyncOrchestratorTest extends TestCase
{
    private OrderSyncOrchestrator $orchestrator;

    /** @var object Fake Nhanh client exposing orders()->searchById() */
    private $client;

    protected function setUp(): void
    {
        parent::setUp();

        $GLOBALS['wpdb']->tables = [];
        $GLOBALS['__wc_orders'] = [];
        $GLOBALS['__next_wc_order_id'] = 5000;
        $GLOBALS['__wc_products'] = [];
        $GLOBALS['__next_wc_product_id'] = 1000;
        $GLOBALS['__wp_users'] = [];
        $GLOBALS['__wp_user_meta'] = [];
        $GLOBALS['__wp_user_logins'] = [];
        $GLOBALS['__next_user_id'] = 10;
        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__wp_options'] = [];

        $this->client = new class {
            /** @var array<int,array<string,mixed>> */
            public array $payloads = [];

            public function orders()
            {
                return $this;
            }

            public function searchById($id)
            {
                return new OrderSearchResponse(['orders' => array_values($this->payloads)]);
            }
        };

        $this->orchestrator = new OrderSyncOrchestrator($this->client, []);
    }

    /**
     * Real v3 payload for order 907879703 (values copied from the live API).
     *
     * @param array<string,mixed> $overrides Nested overrides.
     * @return array<string,mixed>
     */
    private function nhanhPayload(array $overrides = []): array
    {
        $payload = [
            'info' => [
                'id' => 907879703,
                'type' => 1,
                'orderIndex' => 3,
                'status' => 54, // Đơn mới
                'createdAt' => 1797670404,
                'updatedAt' => 1797670500,
                'description' => 'Mã vận đơn: BEST_EXPRESS - 84859917473037',
            ],
            'channel' => [
                'appOrderId' => 'DMIRJ382XORZ1J',
                'saleChannel' => 10,
            ],
            'shippingAddress' => [
                'id' => 3,
                'name' => 'OrekaVN - Phan Phương Đạt',
                'mobile' => '0981212923',
                'email' => 'hotro@oreka.vn',
                'address' => 'Số nhà B2.25 Vinhomes Gardenia, Hàm Nghi, Phường Cầu Diễn, Quận Nam Từ Liêm, Hà Nội',
                'cityId' => 0,
                'districtId' => 0,
            ],
            'products' => [
                [
                    'id' => 1728,
                    'productId' => 1728,
                    'orderProductId' => 144,
                    'code' => 'STGTLHCM021126-414',
                    'name' => 'Công giáo & dân tộc tập 46 2002 bìa cứng mới 80% (Sách tôn giáo - tâm linh) HCM',
                    'barcode' => '2900000372979',
                    'quantity' => 1,
                    'price' => 220000,
                    'priceAfterVAT' => 220000,
                    'discount' => 0,
                    'discountAmount' => 0,
                    'totalAmount' => 220000,
                ],
            ],
            'carrier' => [
                'shipFee' => 0,
                'customerShipFee' => 0,
                'codFee' => 0,
            ],
            'payment' => [
                'codAmount' => 220000,
                'discount' => ['amount' => 0],
                'transfer' => ['amount' => 0],
            ],
        ];

        return $this->arrayMergeRecursive($payload, $overrides);
    }

    private function arrayMergeRecursive(array $base, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key])) {
                $base[$key] = $this->arrayMergeRecursive($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }

    private function sync(array $overrides = []): array
    {
        $this->client->payloads = [$this->nhanhPayload($overrides)];
        return $this->orchestrator->syncOrderFromNhanh(907879703, 'unit-test');
    }

    public function testCreatesWooOrderWithValidV3NestedData(): void
    {
        $result = $this->sync();

        $this->assertTrue($result['success'], $result['message']);
        $this->assertGreaterThan(0, $result['wc_order_id']);

        $wcOrder = wc_get_order($result['wc_order_id']);
        $this->assertInstanceOf(\WC_Order::class, $wcOrder);

        // The reported bug: line items existed but "Thành tiền" was 0 ₫.
        $this->assertSame(220000.0, (float) $wcOrder->get_total());
        $this->assertSame(0.0, (float) $wcOrder->get_shipping_total());
        $this->assertSame(0.0, (float) $wcOrder->get_discount_total());
        $this->assertSame('pending', $wcOrder->get_status());

        // Customer / shipping data must land on the WooCommerce order.
        $this->assertSame('OrekaVN', $wcOrder->get_billing_first_name());
        $this->assertSame('Phan Phương Đạt', $wcOrder->get_billing_last_name());
        $this->assertSame('0981212923', $wcOrder->get_billing_phone());
        $this->assertSame('hotro@oreka.vn', $wcOrder->get_billing_email());
        $this->assertSame('0981212923', $wcOrder->get_shipping_phone());

        // Nhanh traceability meta must not be empty.
        $this->assertSame('907879703', (string) $wcOrder->get_meta('_nhanh_order_id'));
        $this->assertNotEmpty((string) $wcOrder->get_meta('_nhanh_order_code'));
        $this->assertSame('Đơn mới', (string) $wcOrder->get_meta('_nhanh_order_status'));
        $this->assertNotEmpty((string) $wcOrder->get_meta('_nhanh_created_datetime'));
        $this->assertSame('nhanh_to_wc', (string) $wcOrder->get_meta('_nhanh_source'));

        // Line item + placeholder product use Nhanh's own product code as SKU.
        $items = $wcOrder->get_items();
        $this->assertCount(1, $items);
        $firstItem = reset($items);
        $this->assertSame(220000.0, (float) $firstItem->get_total());
        $this->assertGreaterThan(0, wc_get_product_id_by_sku('STGTLHCM021126-414'));

        // Mapping table must record the real total, not 0.
        $map = $GLOBALS['wpdb']->get_row(
            'SELECT * FROM wp_nhanh_sync_order_map WHERE nhanh_order_id = 907879703',
            ARRAY_A
        );
        $this->assertIsArray($map);
        $this->assertSame($result['wc_order_id'], (int) $map['wc_order_id']);
        $this->assertSame(220000.0, (float) $map['total_amount']);
    }

    /**
     * @dataProvider numericStatusProvider
     */
    public function testMapsNumericNhanhStatusToWooCommerceStatus(int $nhanhStatus, string $expectedWcStatus, string $expectedLabel): void
    {
        $result = $this->sync(['info' => ['status' => $nhanhStatus]]);

        $this->assertTrue($result['success'], $result['message']);
        $wcOrder = wc_get_order($result['wc_order_id']);
        $this->assertSame($expectedWcStatus, $wcOrder->get_status());
        $this->assertSame($expectedLabel, (string) $wcOrder->get_meta('_nhanh_order_status'));
    }

    public static function numericStatusProvider(): array
    {
        return [
            'new' => [54, 'pending', 'Đơn mới'],
            'confirming' => [55, 'processing', 'Đang xác nhận'],
            'confirmed' => [56, 'processing', 'Đã xác nhận'],
            'packing' => [40, 'processing', 'Đã đóng gói'],
            'shipping' => [59, 'on-hold', 'Đang chuyển'],
            'success' => [60, 'completed', 'Thành công'],
            'customer cancelled' => [63, 'cancelled', 'Khách hủy'],
            'returned' => [72, 'refunded', 'Đã chuyển hoàn'],
        ];
    }

    public function testTotalFallsBackToProductsAndCarrierWhenPaymentMissing(): void
    {
        $result = $this->sync([
            'payment' => ['codAmount' => 0, 'discount' => ['amount' => 0]],
            'products' => [[
                'quantity' => 2,
                'priceAfterVAT' => 97500,
                'totalAmount' => 195000,
            ]],
            'carrier' => ['shipFee' => 25000, 'customerShipFee' => 25000],
        ]);

        $this->assertTrue($result['success'], $result['message']);
        $wcOrder = wc_get_order($result['wc_order_id']);
        // 195 000 products + 25 000 carrier fee = 220 000, not 0 ₫.
        $this->assertSame(220000.0, (float) $wcOrder->get_total());
        $this->assertSame(25000.0, (float) $wcOrder->get_shipping_total());
        $fallbackItems = $wcOrder->get_items();
        $fallbackItem = reset($fallbackItems);
        $this->assertSame(195000.0, (float) $fallbackItem->get_total());
    }

    public function testUsesPaymentAmountShippingAndDiscountAsWooCommerceTotals(): void
    {
        $result = $this->sync([
            'payment' => [
                'codAmount' => 245000,
                'discount' => ['amount' => 20000],
            ],
            'carrier' => ['shipFee' => 25000, 'customerShipFee' => 25000],
        ]);

        $this->assertTrue($result['success'], $result['message']);
        $wcOrder = wc_get_order($result['wc_order_id']);
        $this->assertSame(245000.0, (float) $wcOrder->get_total());
        $this->assertSame(25000.0, (float) $wcOrder->get_shipping_total());
        $this->assertSame(20000.0, (float) $wcOrder->get_discount_total());
    }

    public function testUpdatesExistingMappedOrderWithoutCreatingDuplicate(): void
    {
        $first = $this->sync();
        $this->assertTrue($first['success'], $first['message']);

        $second = $this->sync([
            'info' => ['status' => 60],
            'payment' => ['codAmount' => 250000],
        ]);

        $this->assertTrue($second['success'], $second['message']);
        $this->assertSame($first['wc_order_id'], $second['wc_order_id']);
        $this->assertCount(1, $GLOBALS['__wc_orders']);

        $wcOrder = wc_get_order($second['wc_order_id']);
        $this->assertSame(250000.0, (float) $wcOrder->get_total());
        $this->assertSame('completed', $wcOrder->get_status());
        $this->assertSame('Thành công', (string) $wcOrder->get_meta('_nhanh_order_status'));
        $this->assertNotEmpty((string) $wcOrder->get_meta('_nhanh_last_sync'));
    }

    public function testUpdateRepairsLegacyOrderWithMissingNhanhMeta(): void
    {
        $legacy = wc_create_order(['customer_id' => 0]);
        $legacy->set_total(0);
        $legacy->save();
        $GLOBALS['wpdb']->replace('wp_nhanh_sync_order_map', [
            'wc_order_id' => $legacy->get_id(),
            'nhanh_order_id' => '907879703',
            'nhanh_order_code' => '',
            'source' => 'legacy-broken-sync',
            'sync_status' => 'synced',
            'total_amount' => 0,
            'last_synced_at' => current_time('mysql', 1),
            'updated_at' => current_time('mysql', 1),
        ]);

        $result = $this->sync(['info' => ['status' => 60]]);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame($legacy->get_id(), $result['wc_order_id']);

        $wcOrder = wc_get_order($result['wc_order_id']);
        $this->assertSame(220000.0, (float) $wcOrder->get_total());
        $this->assertSame('907879703', (string) $wcOrder->get_meta('_nhanh_order_id'));
        $this->assertNotEmpty((string) $wcOrder->get_meta('_nhanh_order_code'));
        $this->assertSame('Thành công', (string) $wcOrder->get_meta('_nhanh_order_status'));
        $this->assertNotEmpty((string) $wcOrder->get_meta('_nhanh_created_datetime'));
        $this->assertSame('nhanh_to_wc', (string) $wcOrder->get_meta('_nhanh_source'));
    }

    public function testMismatchedReturnedIdDoesNotCreateDuplicateOrders(): void
    {
        // Reproduce the Nhanh v3 bug: searchById($requested) returned a different
        // order (the first item of an unfiltered list). Dedupe must key off the
        // returned order's real ID so repeated syncs update, never duplicate.
        $this->client->payloads = [$this->nhanhPayload(['info' => ['id' => 908998776]])];

        $first = $this->orchestrator->syncOrderFromNhanh(907879703, 'unit-test');
        $this->assertTrue($first['success'], $first['message']);

        $second = $this->orchestrator->syncOrderFromNhanh(907879703, 'unit-test');
        $this->assertTrue($second['success'], $second['message']);

        $this->assertSame($first['wc_order_id'], $second['wc_order_id']);
        $this->assertCount(1, $GLOBALS['__wc_orders']);

        $wcOrder = wc_get_order($first['wc_order_id']);
        $this->assertSame('908998776', (string) $wcOrder->get_meta('_nhanh_order_id'));

        $map = $GLOBALS['wpdb']->get_row(
            'SELECT * FROM wp_nhanh_sync_order_map WHERE nhanh_order_id = 908998776',
            ARRAY_A
        );
        $this->assertIsArray($map);
        $this->assertSame($first['wc_order_id'], (int) $map['wc_order_id']);
    }

    public function testGuestOrderWithoutContactStillCreatesOrder(): void
    {
        $result = $this->sync([
            'shippingAddress' => [
                'name' => 'Khách lẻ',
                'mobile' => '',
                'email' => '',
                'address' => '',
            ],
        ]);

        $this->assertTrue($result['success'], $result['message']);
        $wcOrder = wc_get_order($result['wc_order_id']);
        $this->assertSame(0, $wcOrder->get_customer_id());
        $this->assertSame(220000.0, (float) $wcOrder->get_total());
    }
}
