<?php

namespace Puleeno\NhanhVn\Syncer\Sync;

use Puleeno\NhanhVn\Syncer\Database\JobRepository;
use Puleeno\NhanhVn\Syncer\Database\OrderMapRepository;
use Puleeno\NhanhVn\Syncer\Database\ProductMapRepository;
use Puleeno\NhanhVn\Syncer\Database\Schema;
use Puleeno\NhanhVn\Syncer\Woo\WooBridge;

class OrderSyncOrchestrator
{
    /** @var object Nhanh SDK client */
    private $client;
    /** @var array<string,mixed> */
    private $settings;
    /** @var WooBridge */
    private $woo;
    /** @var ProductMapRepository */
    private $productMaps;
    /** @var OrderMapRepository */
    private $orderMaps;
    /** @var JobRepository */
    private $jobs;
    /** @var int */
    private $jobId = 0;

    public function __construct($client, array $settings = [])
    {
        $this->client = $client;
        $this->settings = $settings;
        $this->woo = new WooBridge();
        $this->productMaps = new ProductMapRepository();
        $this->orderMaps = new OrderMapRepository();
        $this->jobs = new JobRepository();
    }

    /**
     * Sync a single order from Nhanh to WooCommerce.
     *
     * @param int $nhanhOrderId Nhanh order ID
     * @param string $source Sync source (webhook_add, webhook_update, cron, manual)
     * @return array{success:bool, wc_order_id:int, message:string}
     */
    public function syncOrderFromNhanh(int $nhanhOrderId, string $source = 'manual'): array
    {
        // Create a job for logging if not already in a job context
        if ($this->jobId === 0) {
            $this->jobId = $this->jobs->create('order_sync_single', ['order_id' => $nhanhOrderId, 'source' => $source]);
            if ($this->jobId > 0) {
                $this->jobs->start($this->jobId);
            }
        }

        $lockKey = $this->acquireLock('nhanh_sync_order_' . $nhanhOrderId);
        if ($lockKey === null) {
            return ['success' => false, 'wc_order_id' => 0, 'message' => 'Order sync already in progress'];
        }

        try {
            // 1. Fetch order details from Nhanh
            $orderResponse = $this->client->orders()->searchById($nhanhOrderId);
            $orders = $orderResponse->getOrders();

            if (empty($orders)) {
                $this->logError($nhanhOrderId, 'Order not found in Nhanh');
                return ['success' => false, 'wc_order_id' => 0, 'message' => 'Order not found in Nhanh'];
            }

            $nhanhOrder = $orders[0];

            // Resolve the authoritative ID from the fetched payload. Nhanh v3 can
            // return a different order than requested; dedupe must always use the
            // real ID or every cron/webhook item creates a duplicate WC order.
            $resolvedOrderId = $this->orderId($nhanhOrder);
            if ($resolvedOrderId <= 0) {
                $this->logError($nhanhOrderId, 'Order payload missing Nhanh ID');
                return ['success' => false, 'wc_order_id' => 0, 'message' => 'Order payload missing Nhanh ID'];
            }
            if ($resolvedOrderId !== $nhanhOrderId) {
                $this->jobs->log(
                    $this->jobId > 0 ? $this->jobId : 0,
                    'order_sync',
                    'warning',
                    'Nhanh ID mismatch during order sync',
                    sprintf('Requested %d but Nhanh returned %d; using the returned ID for dedupe.', $nhanhOrderId, $resolvedOrderId),
                    null,
                    (string) $resolvedOrderId,
                    ['direction' => 'nhanh_to_wc', 'source' => $source]
                );
            }
            $nhanhOrderId = $resolvedOrderId;

            // 2. Check if already mapped (map + WC meta fallback prevents duplicates)
            global $wpdb;
            $table = Schema::table('order_map');
            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT wc_order_id FROM {$table} WHERE nhanh_order_id = %s",
                (string) $nhanhOrderId
            ), ARRAY_A);

            $wcOrderId = $existing ? (int) $existing['wc_order_id'] : 0;
            if ($wcOrderId <= 0) {
                $wcOrderId = $this->findExistingWcOrderId((string) $nhanhOrderId);
            }

            // 3. Sync customer
            $wcCustomerId = $this->syncCustomer($nhanhOrder);

            // 4. Resolve order items to WC products
            $lineItems = $this->resolveOrderItems($nhanhOrder);

            // 5. Create or update WC order
            if ($wcOrderId > 0 && function_exists('wc_get_order')) {
                $wcOrder = wc_get_order($wcOrderId);
                if ($wcOrder) {
                    $wcOrderId = $this->updateWcOrder($wcOrder, $nhanhOrder, $wcCustomerId, $lineItems);
                    $message = 'Order updated';
                } else {
                    $wcOrderId = $this->createWcOrder($nhanhOrder, $wcCustomerId, $lineItems);
                    $message = 'Order created (previous mapping lost)';
                }
            } else {
                $wcOrderId = $this->createWcOrder($nhanhOrder, $wcCustomerId, $lineItems);
                $message = 'Order created';
            }

            if ($wcOrderId <= 0) {
                $this->logError($nhanhOrderId, 'Failed to create/update WC order');
                return ['success' => false, 'wc_order_id' => 0, 'message' => 'Failed to create/update WC order'];
            }

            // 6. Update order mapping
            $this->updateOrderMapping($wcOrderId, $nhanhOrder, $source, $lineItems);

            // 7. Log success
            $this->logSuccess($nhanhOrderId, $wcOrderId, $nhanhOrder, $source, $message);

            return ['success' => true, 'wc_order_id' => $wcOrderId, 'message' => $message];

        } catch (\Throwable $e) {
            $this->logError($nhanhOrderId, $e->getMessage());
            return ['success' => false, 'wc_order_id' => 0, 'message' => $e->getMessage()];
        } finally {
            $this->releaseLock($lockKey);
        }
    }

    private function logSuccess(int $nhanhOrderId, int $wcOrderId, $nhanhOrder, string $source, string $message): void
    {
        $this->jobs->log(
            $this->jobId > 0 ? $this->jobId : 0,
            'order_sync',
            'success',
            "Order {$message} from Nhanh (source: {$source})",
            sprintf('Nhanh ID: %s, Code: %s, WC Order: %d', $nhanhOrderId, $this->orderCode($nhanhOrder), $wcOrderId),
            null,
            (string) ($this->orderCode($nhanhOrder) ?: $nhanhOrderId),
            [
                'direction' => 'nhanh_to_wc',
                'wc_order_id' => $wcOrderId,
                'nhanh_order_id' => (string) $nhanhOrderId,
                'source' => $source,
            ]
        );
    }

    private function logError(int $nhanhOrderId, string $message): void
    {
        $this->jobs->log(
            $this->jobId > 0 ? $this->jobId : 0,
            'order_sync',
            'error',
            'Order sync failed',
            $message,
            null,
            (string) $nhanhOrderId,
            [
                'direction' => 'nhanh_to_wc',
                'nhanh_order_id' => (string) $nhanhOrderId,
            ]
        );
    }

    /**
     * Sync customer from order data.
     */
    private function syncCustomer($nhanhOrder): int
    {
        $ship = $this->attr($nhanhOrder,'shippingAddress',[]); if(!is_array($ship)) $ship=[];
        $mobile = $this->attr($nhanhOrder,'customerMobile') ?: ($ship['mobile'] ?? '');
        $name = $this->attr($nhanhOrder,'customerName') ?: ($ship['name'] ?? '');
        $email = $this->attr($nhanhOrder,'customerEmail') ?: ($ship['email'] ?? '');
        $address = $this->attr($nhanhOrder,'customerAddress') ?: ($ship['address'] ?? '');
        $city = $this->attr($nhanhOrder,'customerCity') ?: ($ship['cityName'] ?? ($ship['city'] ?? ''));
        $district = $this->attr($nhanhOrder,'customerDistrict') ?: ($ship['districtName'] ?? ($ship['district'] ?? ''));

        if (empty($mobile) && empty($email)) {
            return 0; // Guest order
        }

        // Try to find existing customer by email or phone
        $customerId = 0;

        if (!empty($email) && function_exists('get_user_by')) {
            $user = get_user_by('email', $email);
            if ($user) {
                $customerId = (int) $user->ID;
            }
        }

        if ($customerId === 0 && !empty($mobile) && function_exists('get_users')) {
            // Search by billing phone meta
            $users = get_users([
                'meta_key' => 'billing_phone',
                'meta_value' => $mobile,
                'number' => 1,
            ]);
            if (!empty($users)) {
                $customerId = (int) $users[0]->ID;
            }
        }

        // Create new customer if not found
        if ($customerId === 0 && function_exists('wc_create_new_customer')) {
            $username = 'nhanh_' . sanitize_user($mobile ?: ($email ?: 'customer_' . time()));
            $password = wp_generate_password(16, false);
            $customerId = wc_create_new_customer($email ?: $username . '@nhanh.local', $username, $password);
        }

        // Update customer meta with Nhanh data
        if ($customerId > 0 && function_exists('update_user_meta')) {
            if (!empty($name)) {
                [$firstName, $lastName] = $this->splitName((string) $name);
                update_user_meta($customerId, 'first_name', $firstName);
                update_user_meta($customerId, 'last_name', $lastName);
                update_user_meta($customerId, 'billing_first_name', $firstName);
                update_user_meta($customerId, 'billing_last_name', $lastName);
            }
            if (!empty($mobile)) {
                update_user_meta($customerId, 'billing_phone', $mobile);
            }
            if (!empty($address)) {
                update_user_meta($customerId, 'billing_address_1', $address);
            }
            if (!empty($city)) {
                update_user_meta($customerId, 'billing_city', $city);
            }
            if (!empty($district)) {
                update_user_meta($customerId, 'billing_state', $district);
            }
            // Store Nhanh customer ID
            $nhanhCustomerId = $this->attr($nhanhOrder,'customerId') ?: ($this->info($nhanhOrder)['customerId'] ?? null);
            if (!empty($nhanhCustomerId)) {
                update_user_meta($customerId, '_nhanh_customer_id', (string) $nhanhCustomerId);
            }
        }

        return $customerId;
    }

    /**
     * Resolve Nhanh order items to WC line items.
     * CRITICAL: Even if products don't exist in WC, create placeholder products
     * so the order can be fully synced.
     */
    private function resolveOrderItems($nhanhOrder): array
    {
        $products = $this->attr($nhanhOrder,'products',[]); if (is_object($products) && method_exists($products,'toArray')) $products=$products->toArray();
        $lineItems = [];

        if (empty($products) || !is_array($products)) {
            return $lineItems;
        }

        foreach ($products as $item) {
            if (!is_array($item)) {
                continue;
            }

            $nhanhProductId = isset($item['productId']) ? (string) $item['productId'] : (isset($item['id']) ? (string) $item['id'] : '');
            // Nhanh v3 uses `code` for the product SKU (no `sku` key).
            $sku = isset($item['sku']) ? (string) $item['sku'] : '';
            if ($sku === '' && isset($item['code'])) {
                $sku = (string) $item['code'];
            }
            $barcode = isset($item['barcode']) ? (string) $item['barcode'] : '';
            $name = isset($item['name']) ? (string) $item['name'] : '';
            $quantity = isset($item['quantity']) ? (int) $item['quantity'] : 1;
            $price = isset($item['price']) ? (float) $item['price'] : 0;
            if ($price <= 0 && isset($item['priceAfterVAT'])) {
                $price = (float) $item['priceAfterVAT'];
            }
            $discount = isset($item['discount']) ? (float) $item['discount'] : 0;
            if ($discount <= 0 && isset($item['discountAmount'])) {
                $discount = (float) $item['discountAmount'];
            }
            $lineTotal = isset($item['totalAmount']) ? (float) $item['totalAmount'] : ($price - $discount) * $quantity;
            $variantId = isset($item['variantId']) ? (string) $item['variantId'] : '';

            $wcProductId = 0;
            $wcVariationId = 0;

            // Try to find existing product mapping
            if ($nhanhProductId !== '') {
                $mapped = $this->productMaps->findByNhanhId((string) $nhanhProductId);
                if ($mapped) {
                    $wcProductId = (int) ($mapped['wc_product_id'] ?? 0);
                    $wcVariationId = (int) ($mapped['wc_variation_id'] ?? 0);
                }
            }

            // If not mapped by Nhanh ID, try by SKU
            if ($wcProductId === 0 && $sku !== '' && function_exists('wc_get_product_id_by_sku')) {
                $wcProductId = (int) wc_get_product_id_by_sku($sku);
            }

            // If still not found, try by barcode
            if ($wcProductId === 0 && $barcode !== '' && function_exists('wc_get_product_id_by_sku')) {
                // Some stores use barcode as SKU
                $wcProductId = (int) wc_get_product_id_by_sku($barcode);
            }

            // CRITICAL: If product doesn't exist in WC, create a placeholder product
            // so the order can be fully synced with all line items
            if ($wcProductId === 0) {
                $wcProductId = $this->createPlaceholderProduct($nhanhProductId, $sku, $barcode, $name, $price);
            }

            // If it's a variable product and we have variant ID, try to find/create variation
            if ($wcProductId > 0 && $variantId !== '' && function_exists('wc_get_product')) {
                $product = wc_get_product($wcProductId);
                if ($product && $product->is_type('variable')) {
                    // Check if variation already mapped
                    $mappedVar = $this->productMaps->findByNhanhId((string) $variantId);
                    if ($mappedVar) {
                        $wcVariationId = (int) ($mappedVar['wc_variation_id'] ?? 0);
                    }
                    if ($wcVariationId === 0) {
                        // Try to find variation by SKU
                        if ($sku !== '' && function_exists('wc_get_product_id_by_sku')) {
                            $wcVariationId = (int) wc_get_product_id_by_sku($sku);
                        }
                        if ($wcVariationId === 0) {
                            // Create placeholder variation
                            $wcVariationId = $this->createPlaceholderVariation($wcProductId, $variantId, $sku, $name, $price);
                        }
                    }
                }
            }

            $lineItems[] = [
                'product_id' => $wcProductId > 0 ? $wcProductId : 0,
                'variation_id' => $wcVariationId > 0 ? $wcVariationId : 0,
                'quantity' => $quantity,
                'subtotal' => $lineTotal,
                'total' => $lineTotal,
                'subtotal_tax' => 0,
                'total_tax' => 0,
                'name' => $name,
                'sku' => $sku,
                'price' => $price - $discount,
                'meta_data' => [
                    '_nhanh_product_id' => $nhanhProductId,
                    '_nhanh_variant_id' => $variantId,
                    '_nhanh_sku' => $sku,
                    '_nhanh_barcode' => $barcode,
                ],
            ];
        }

        return $lineItems;
    }

    /**
     * Create a placeholder product in WC when the real product hasn't been synced yet.
     * This ensures orders can be fully synced even if product catalog isn't complete.
     */
    private function createPlaceholderProduct(string $nhanhProductId, string $sku, string $barcode, string $name, float $price): int
    {
        // Generate a unique SKU if not provided
        if ($sku === '') {
            $sku = 'NHANH-' . ($nhanhProductId ?: 'UNKNOWN-' . uniqid());
        }

        // Check if product with this SKU already exists
        if (function_exists('wc_get_product_id_by_sku')) {
            $existing = wc_get_product_id_by_sku($sku);
            if ($existing > 0) {
                // Update mapping
                $this->productMaps->upsert([
                    'nhanh_id' => $nhanhProductId,
                    'nhanh_code' => $sku,
                    'nhanh_barcode' => $barcode,
                    'nhanh_name' => $name,
                    'nhanh_price' => $price,
                    'wc_product_id' => $existing,
                    'wc_variation_id' => 0,
                    'wc_sku' => $sku,
                    'sync_status' => 'placeholder',
                ]);
                return $existing;
            }
        }

        // Create placeholder product
        $productData = [
            'name' => $name ?: 'Sản phẩm từ Nhanh.vn #' . $nhanhProductId,
            'sku' => $sku,
            'type' => 'simple',
            'regular_price' => (string) $price,
            'price' => (string) $price,
            'status' => 'draft', // Draft so it doesn't appear in shop
            'manage_stock' => false,
            'description' => 'Sản phẩm placeholder được tạo tự động khi đồng bộ đơn hàng từ Nhanh.vn. Sản phẩm thực chưa được đồng bộ từ danh mục sản phẩm.',
            'meta' => [
                '_nhanh_product_id' => $nhanhProductId,
                '_nhanh_barcode' => $barcode,
                '_is_placeholder' => 'yes',
            ],
        ];

        $wcProductId = $this->woo->upsertProduct($productData);

        if ($wcProductId > 0) {
            $this->productMaps->upsert([
                'nhanh_id' => $nhanhProductId,
                'nhanh_code' => $sku,
                'nhanh_barcode' => $barcode,
                'nhanh_name' => $name,
                'nhanh_price' => $price,
                'wc_product_id' => $wcProductId,
                'wc_variation_id' => 0,
                'wc_sku' => $sku,
                'sync_status' => 'placeholder',
            ]);
        }

        return $wcProductId;
    }

    /**
     * Create a placeholder variation for variable products.
     */
    private function createPlaceholderVariation(int $parentId, string $variantId, string $sku, string $name, float $price): int
    {
        if ($sku === '') {
            $sku = 'NHANH-VAR-' . $variantId;
        }

        if (function_exists('wc_get_product_id_by_sku')) {
            $existing = wc_get_product_id_by_sku($sku);
            if ($existing > 0) {
                $this->productMaps->upsert([
                    'nhanh_id' => $variantId,
                    'nhanh_code' => $sku,
                    'nhanh_barcode' => '',
                    'nhanh_name' => $name,
                    'nhanh_price' => $price,
                    'wc_product_id' => $parentId,
                    'wc_variation_id' => $existing,
                    'wc_sku' => $sku,
                    'sync_status' => 'placeholder',
                ]);
                return $existing;
            }
        }

        $variationData = [
            'sku' => $sku,
            'regular_price' => (string) $price,
            'price' => (string) $price,
            'manage_stock' => false,
            'attributes' => [],
            'meta' => [
                '_nhanh_variant_id' => $variantId,
                '_is_placeholder' => 'yes',
            ],
        ];

        $wcVariationId = $this->woo->upsertVariation($parentId, $variationData);

        if ($wcVariationId > 0) {
            $this->productMaps->upsert([
                'nhanh_id' => $variantId,
                'nhanh_code' => $sku,
                'nhanh_barcode' => '',
                'nhanh_name' => $name,
                'nhanh_price' => $price,
                'wc_product_id' => $parentId,
                'wc_variation_id' => $wcVariationId,
                'wc_sku' => $sku,
                'sync_status' => 'placeholder',
            ]);
        }

        return $wcVariationId;
    }

    /**
     * Create a new WC order from Nhanh order data.
     */
    private function createWcOrder($nhanhOrder, int $customerId, array $lineItems): int
    {
        if (!function_exists('wc_create_order')) {
            return 0;
        }

        $wcOrder = wc_create_order(['customer_id' => $customerId > 0 ? $customerId : 0]);

        if (!$wcOrder || is_wp_error($wcOrder)) {
            return 0;
        }

        $orderId = $wcOrder->get_id();

        // Set billing/shipping address
        $this->setOrderAddress($wcOrder, $nhanhOrder, 'billing');
        $this->setOrderAddress($wcOrder, $nhanhOrder, 'shipping');

        // Add line items. WooCommerce derives item totals from the product
        // price, so always overwrite them with Nhanh's actual line amounts.
        foreach ($lineItems as $item) {
            $product = ($item['product_id'] > 0 && function_exists('wc_get_product'))
                ? wc_get_product($item['product_id'])
                : null;

            if ($product) {
                $wcOrder->add_product(
                    $product,
                    $item['quantity'],
                    $item['variation_id'] > 0 ? [$item['variation_id']] : []
                );
            } else {
                $wcOrder->add_product(new \WC_Product_Simple(), $item['quantity'], []);
            }

            $items = $wcOrder->get_items();
            $lastItem = end($items);
            if ($lastItem) {
                $lastItem->set_name($item['name']);
                $lastItem->set_quantity($item['quantity']);
                $lastItem->set_subtotal($item['total']);
                $lastItem->set_total($item['total']);
                foreach ($item['meta_data'] as $key => $value) {
                    $lastItem->update_meta_data($key, $value);
                }
                if (method_exists($lastItem, 'save')) {
                    $lastItem->save();
                }
            }
        }

        // Set order totals from Nhanh (never let WC recalculate to 0).
        [$totalMoney, $shipFee, $discount] = $this->resolveTotals($nhanhOrder, $lineItems);
        $wcOrder->set_shipping_total($shipFee);
        $wcOrder->set_discount_total($discount);
        $wcOrder->set_total($totalMoney);

        // Set payment method and status
        $this->setOrderPaymentAndStatus($wcOrder, $nhanhOrder);

        // Set Nhanh metadata
        $wcOrder->update_meta_data('_nhanh_order_id', (string) $this->orderId($nhanhOrder));
        $wcOrder->update_meta_data('_nhanh_order_code', (string) $this->orderCode($nhanhOrder));
        $wcOrder->update_meta_data('_nhanh_order_type', (string) $this->orderType($nhanhOrder));
        $wcOrder->update_meta_data('_nhanh_order_status', (string) $this->orderStatusName($nhanhOrder));
        $wcOrder->update_meta_data('_nhanh_created_datetime', (string) $this->orderCreatedAt($nhanhOrder));
        $wcOrder->update_meta_data('_nhanh_source', 'nhanh_to_wc');

        $wcOrder->save();

        return $orderId;
    }

    /**
     * Update existing WC order from Nhanh order data.
     */
    private function updateWcOrder($wcOrder, $nhanhOrder, int $customerId, array $lineItems): int
    {
        $orderId = $wcOrder->get_id();

        // Update customer if changed
        if ($customerId > 0) {
            $wcOrder->set_customer_id($customerId);
        }

        // Update address
        $this->setOrderAddress($wcOrder, $nhanhOrder, 'billing');
        $this->setOrderAddress($wcOrder, $nhanhOrder, 'shipping');

        // Note: For order updates, we typically don't replace line items
        // unless it's a full replacement. For now, just update totals and status.

        [$totalMoney, $shipFee, $discount] = $this->resolveTotals($nhanhOrder, $lineItems);
        $wcOrder->set_shipping_total($shipFee);
        $wcOrder->set_discount_total($discount);
        $wcOrder->set_total($totalMoney);

        $this->setOrderPaymentAndStatus($wcOrder, $nhanhOrder);

        // Repair orders created by earlier broken syncs: all Nhanh meta is
        // rewritten, not just status/code, so empty meta gets backfilled.
        $wcOrder->update_meta_data('_nhanh_order_id', (string) $this->orderId($nhanhOrder));
        $wcOrder->update_meta_data('_nhanh_order_code', (string) $this->orderCode($nhanhOrder));
        $wcOrder->update_meta_data('_nhanh_order_type', (string) $this->orderType($nhanhOrder));
        $wcOrder->update_meta_data('_nhanh_order_status', (string) $this->orderStatusName($nhanhOrder));
        $wcOrder->update_meta_data('_nhanh_created_datetime', (string) $this->orderCreatedAt($nhanhOrder));
        $wcOrder->update_meta_data('_nhanh_source', 'nhanh_to_wc');
        $wcOrder->update_meta_data('_nhanh_last_sync', current_time('mysql', 1));

        $wcOrder->save();

        return $orderId;
    }

    /**
     * Set billing or shipping address on WC order.
     */
    private function setOrderAddress($wcOrder, $nhanhOrder, string $type): void
    {
        $prefix = $type === 'billing' ? 'billing_' : 'shipping_';
        $ship = $this->attr($nhanhOrder,'shippingAddress',[]); if(!is_array($ship)) $ship=[];
        $name = $this->attr($nhanhOrder,'customerName') ?: ($ship['name'] ?? '');
        $mobile = $this->attr($nhanhOrder,'customerMobile') ?: ($ship['mobile'] ?? '');
        $email = $this->attr($nhanhOrder,'customerEmail') ?: ($ship['email'] ?? '');
        $address = $this->attr($nhanhOrder,'customerAddress') ?: ($ship['address'] ?? '');
        $city = $this->attr($nhanhOrder,'customerCity') ?: ($ship['cityName'] ?? ($ship['city'] ?? ''));
        $district = $this->attr($nhanhOrder,'customerDistrict') ?: ($ship['districtName'] ?? ($ship['district'] ?? ''));

        if ($name) {
            [$firstName, $lastName] = $this->splitName((string) $name);
            $wcOrder->{"set_{$prefix}first_name"}($firstName);
            $wcOrder->{"set_{$prefix}last_name"}($lastName);
        }
        if ($mobile && method_exists($wcOrder, "set_{$prefix}phone")) {
            $wcOrder->{"set_{$prefix}phone"}($mobile);
        }
        if ($email && method_exists($wcOrder, "set_{$prefix}email")) {
            $wcOrder->{"set_{$prefix}email"}($email);
        }
        if ($address) {
            $wcOrder->{"set_{$prefix}address_1"}($address);
        }
        if ($city) {
            $wcOrder->{"set_{$prefix}city"}($city);
        }
        if ($district) {
            $wcOrder->{"set_{$prefix}state"}($district);
        }
    }

    /**
     * Set payment method and order status based on Nhanh data.
     */
    private function setOrderPaymentAndStatus($wcOrder, $nhanhOrder): void
    {
        $statusCode = $this->orderStatusCode($nhanhOrder);
        $statusName = $this->orderStatusName($nhanhOrder);
        $moneyTransfer = $this->orderMoney($nhanhOrder, 'moneyTransfer', 0);
        $channel = $this->attr($nhanhOrder, 'channel', []);
        if (is_object($channel) && method_exists($channel, 'toArray')) {
            $channel = $channel->toArray();
        }
        $channelName = is_array($channel) ? (string) ($channel['saleChannel'] ?? '') : '';
        $paymentGateway = (string) ($this->attr($nhanhOrder, 'trafficSourceName', '') ?: $channelName);

        // Map Nhanh status to WC status
        $wcStatus = $this->mapNhanhStatusToWc($statusCode, $statusName);
        $wcOrder->set_status($wcStatus);

        // Set payment method
        if ($moneyTransfer > 0) {
            $wcOrder->set_payment_method('cod');
            $wcOrder->set_payment_method_title('Thanh toán khi nhận hàng (COD)');
        } elseif (!empty($paymentGateway)) {
            $wcOrder->set_payment_method('bank_transfer');
            $wcOrder->set_payment_method_title('Chuyển khoản: ' . $paymentGateway);
        } else {
            $wcOrder->set_payment_method('cod');
            $wcOrder->set_payment_method_title('Thanh toán khi nhận hàng');
        }
    }

    /**
     * Map Nhanh order status to WC order status.
     */
    private function mapNhanhStatusToWc($statusCode, ?string $statusName): string
    {
        if ($statusCode === null || $statusCode === '') {
            return 'pending';
        }
        $statusCode = (string) $statusCode;

        // Nhanh v3 uses numeric status codes (see apidocs.nhanh.vn/v3/modelconstant).
        $numericStatusMap = [
            '40' => 'processing', // Đã đóng gói
            '42' => 'processing', // Đang đóng gói
            '43' => 'on-hold',    // Chờ thu gom
            '54' => 'pending',    // Đơn mới
            '55' => 'processing', // Đang xác nhận
            '56' => 'processing', // Đã xác nhận
            '57' => 'pending',    // Chờ khách xác nhận
            '58' => 'cancelled',  // Hãng vận chuyển hủy đơn
            '59' => 'on-hold',    // Đang chuyển
            '60' => 'completed',  // Thành công
            '61' => 'cancelled',  // Thất bại
            '63' => 'cancelled',  // Khách hủy
            '64' => 'cancelled',  // Hệ thống hủy
            '68' => 'cancelled',  // Hết hàng
            '71' => 'refunded',   // Đang chuyển hoàn
            '72' => 'refunded',   // Đã chuyển hoàn
            '73' => 'processing', // Đổi kho xuất hàng
            '74' => 'refunded',   // Xác nhận hoàn
        ];
        if (isset($numericStatusMap[$statusCode])) {
            return $numericStatusMap[$statusCode];
        }

        // Legacy/text status codes
        $statusMap = [
            'NEW' => 'pending',
            'PROCESSING' => 'processing',
            'CONFIRMED' => 'processing',
            'PACKING' => 'processing',
            'SHIPPING' => 'on-hold',
            'DELIVERING' => 'on-hold',
            'DELIVERED' => 'completed',
            'COMPLETED' => 'completed',
            'CANCELLED' => 'cancelled',
            'RETURNED' => 'refunded',
            'RETURNING' => 'refunded',
        ];

        // Try by code first
        if (isset($statusMap[$statusCode])) {
            return $statusMap[$statusCode];
        }

        // Try by name (case-insensitive)
        if ($statusName) {
            $name = strtolower($statusName);
            if (str_contains($name, 'hủy') || str_contains($name, 'cancel')) return 'cancelled';
            if (str_contains($name, 'hoàn') || str_contains($name, 'trả')) return 'refunded';
            if (str_contains($name, 'giao') || str_contains($name, 'thành công')) return 'completed';
            if (str_contains($name, 'xác nhận') || str_contains($name, 'đóng gói') || str_contains($name, 'vận')) return 'processing';
            if (str_contains($name, 'mới') || str_contains($name, 'chờ')) return 'pending';
        }

        return 'pending';
    }

    /**
     * Update order mapping in database.
     */
    private function updateOrderMapping(int $wcOrderId, $nhanhOrder, string $source, array $lineItems = []): void
    {
        global $wpdb;
        $table = Schema::table('order_map');
        [$total] = $this->resolveTotals($nhanhOrder, $lineItems);

        $payload = [
            'wc_order_id' => $wcOrderId,
            'nhanh_order_id' => (string) $this->orderId($nhanhOrder),
            'nhanh_order_code' => (string) $this->orderCode($nhanhOrder),
            'source' => $source,
            'sync_status' => 'synced',
            'total_amount' => $total,
            'last_synced_at' => current_time('mysql', 1),
            'updated_at' => current_time('mysql', 1),
        ];
        $formats = ['%d', '%s', '%s', '%s', '%s', '%f', '%s', '%s'];

        $existing = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table} WHERE nhanh_order_id = %s LIMIT 1", (string) $payload['nhanh_order_id']), ARRAY_A);
        if (!$existing) {
            $existing = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table} WHERE wc_order_id = %d LIMIT 1", $wcOrderId), ARRAY_A);
        }
        if ($existing && !empty($existing['id'])) {
            $wpdb->update($table, $payload, ['id' => (int) $existing['id']], $formats, ['%d']);
            return;
        }
        $payload['created_at'] = current_time('mysql', 1);
        $wpdb->insert($table, $payload, array_merge($formats, ['%s']));
    }

    private function findExistingWcOrderId(string $nhanhOrderId): int
    {
        global $wpdb;
        // HPOS meta table
        $hpos = $wpdb->prefix . 'wc_orders_meta';
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT order_id FROM {$hpos} WHERE meta_key = '_nhanh_order_id' AND meta_value = %s ORDER BY order_id DESC LIMIT 1",
            $nhanhOrderId
        ));
        if ($id > 0) return $id;

        // Legacy post meta fallback
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_nhanh_order_id' AND meta_value = %s ORDER BY post_id DESC LIMIT 1",
            $nhanhOrderId
        ));
        return $id > 0 ? $id : 0;
    }

    private function acquireLock(string $key, int $ttl = 60): ?string
    {
        $token = uniqid('nhanh_sync_', true);
        $expires = time() + max(10, $ttl);
        $stored = ['token' => $token, 'expires' => $expires];
        if (function_exists('set_transient') && function_exists('get_transient')) {
            $existing = get_transient($key);
            if (is_array($existing) && !empty($existing['expires']) && (int) $existing['expires'] > time()) {
                return null;
            }
            if (set_transient($key, $stored, $ttl)) {
                $current = get_transient($key);
                if (is_array($current) && ($current['token'] ?? '') === $token) {
                    return $key . '|' . $token;
                }
            }
        }
        // Fallback to option lock.
        $existing = get_option($key);
        if (is_array($existing) && !empty($existing['expires']) && (int) $existing['expires'] > time()) {
            return null;
        }
        update_option($key, $stored, false);
        $current = get_option($key);
        return (is_array($current) && ($current['token'] ?? '') === $token) ? ($key . '|' . $token) : null;
    }

    private function releaseLock(?string $lock): void
    {
        if (!$lock) return;
        [$key, $token] = array_pad(explode('|', $lock, 2), 2, '');
        if ($key === '') return;
        $value = function_exists('get_transient') ? get_transient($key) : false;
        if (!is_array($value)) $value = get_option($key);
        if (is_array($value) && ($token === '' || ($value['token'] ?? '') === $token)) {
            if (function_exists('delete_transient')) delete_transient($key);
            delete_option($key);
        }
    }


    private function attr($order, string $key, $default = null) {
        if (is_array($order)) return $order[$key] ?? $default;
        if (is_object($order) && method_exists($order, 'getAttribute')) {
            $v = $order->getAttribute($key);
            return $v !== null ? $v : $default;
        }
        if (is_object($order) && method_exists($order, 'toArray')) {
            $a = $order->toArray();
            return is_array($a) ? ($a[$key] ?? $default) : $default;
        }
        return $default;
    }
    private function info($order): array { $i = $this->attr($order,'info',[]); return is_array($i)?$i:[]; }
    private function orderId($order): int {
        $id = $this->attr($order,'id'); if (empty($id) && is_object($order) && method_exists($order,'getId')) $id = $order->getId();
        if (empty($id)) $id = $this->info($order)['id'] ?? 0; return (int)$id;
    }
    private function orderCode($order): string {
        $v = $this->attr($order,'code',''); if (($v===''||$v===null) && is_object($order) && method_exists($order,'getCode')) $v=$order->getCode();
        if ($v===''||$v===null) { $info=$this->info($order); $v=$info['code'] ?? $info['orderCode'] ?? ''; }
        if ($v===''||$v===null) {
            $channel = $this->attr($order,'channel',[]);
            if (is_object($channel) && method_exists($channel,'toArray')) $channel=$channel->toArray();
            if (is_array($channel)) $v = $channel['appOrderId'] ?? '';
        }
        if ($v===''||$v===null) { $info=$this->info($order); $v=$info['id'] ?? ''; }
        return (string)($v ?? '');
    }
    private function orderType($order): string { $v=$this->attr($order,'type',''); if($v===''||$v===null) $v=$this->info($order)['type'] ?? ''; return (string)($v??''); }
    private function orderStatusName($order): string {
        $v=$this->attr($order,'statusName',''); if(($v===''||$v===null) && is_object($order)&&method_exists($order,'getStatusName')) $v=$order->getStatusName();
        if($v===''||$v===null) { $info=$this->info($order); $v=$info['statusName'] ?? ($info['status'] ?? ''); }
        if (is_numeric($v)) $v = $this->nhanhStatusLabel((int) $v);
        return (string)($v ?? '');
    }
    /** Human-readable Nhanh v3 numeric order status labels. */
    private function nhanhStatusLabel(int $status): string {
        $labels = [
            40 => 'Đã đóng gói', 42 => 'Đang đóng gói', 43 => 'Chờ thu gom',
            54 => 'Đơn mới', 55 => 'Đang xác nhận', 56 => 'Đã xác nhận', 57 => 'Chờ khách xác nhận',
            58 => 'Hãng vận chuyển hủy đơn', 59 => 'Đang chuyển', 60 => 'Thành công', 61 => 'Thất bại',
            63 => 'Khách hủy', 64 => 'Hệ thống hủy', 68 => 'Hết hàng',
            71 => 'Đang chuyển hoàn', 72 => 'Đã chuyển hoàn', 73 => 'Đổi kho xuất hàng', 74 => 'Xác nhận hoàn',
        ];
        return $labels[$status] ?? (string) $status;
    }
    /** Split a full name into WC first/last name without a leading dash from "Shop - Name". */
    private function splitName(string $name): array {
        $parts = explode(' ', trim($name), 2);
        return [trim($parts[0] ?? ''), trim(ltrim($parts[1] ?? '', " -\t"))];
    }
    private function orderStatusCode($order) {
        $v=$this->attr($order,'statusCode',null); if($v===null && is_object($order)&&method_exists($order,'getStatusCode')) $v=$order->getStatusCode();
        if($v===null) $v=$this->info($order)['status'] ?? null; return $v;
    }
    private function orderCreatedAt($order): string {
        $v=$this->attr($order,'createdDateTime',''); if(($v===''||$v===null) && is_object($order)&&method_exists($order,'getCreatedDateTime')) $v=$order->getCreatedDateTime();
        if($v===''||$v===null) { $ts=$this->info($order)['createdAt'] ?? null; if($ts) $v=date('Y-m-d H:i:s',(int)$ts); }
        return (string)($v ?? '');
    }
    private function orderMoney($order, string $key, $default=0): float {
        $v=$this->attr($order,$key,null);
        if($v===null && is_object($order)) { $m='get'.ucfirst($key); if(method_exists($order,$m)) $v=$order->$m(); }
        if($v===null) {
            $info=$this->info($order); $payment=$this->attr($order,'payment',[]); $carrier=$this->attr($order,'carrier',[]);
            $map=[
              'calcTotalMoney'=>[$info['calcTotalMoney']??null, is_array($payment)?($payment['codAmount']??($payment['customerAmount']??($payment['amount']??null))):null],
              'shipFee'=>[$info['shipFee']??null, is_array($carrier)?($carrier['customerShipFee']??($carrier['shipFee']??null)):null],
              'moneyDiscount'=>[$info['moneyDiscount']??null, is_array($payment) && isset($payment['discount']) && is_array($payment['discount']) ? ($payment['discount']['amount']??null) : null],
              'moneyTransfer'=>[$info['moneyTransfer']??null, is_array($payment) && isset($payment['transfer']) && is_array($payment['transfer']) ? ($payment['transfer']['amount']??null) : null],
              'codFee'=>[$info['codFee']??null, is_array($carrier)?($carrier['codFee']??null):null],
            ];
            foreach(($map[$key]??[]) as $cand){ if($cand!==null && $cand!==''){ $v=$cand; break; } }
        }
        return (float)($v ?? $default);
    }

    /**
     * Resolve [total, shipping, discount] from the Nhanh payload.
     * Payment.codAmount is authoritative in v3; fall back to product lines so
     * WooCommerce never receives a 0 ₫ total when items exist.
     */
    private function resolveTotals($order, array $lineItems = []): array
    {
        $shipFee = $this->orderMoney($order, 'shipFee', 0);
        $discount = $this->orderMoney($order, 'moneyDiscount', 0);
        $total = $this->orderMoney($order, 'calcTotalMoney', 0);

        if ($total <= 0) {
            $total = $this->computeTotalFromProducts($order, $shipFee, $discount);
        }
        if ($total <= 0) {
            $sum = 0.0;
            foreach ($lineItems as $lineItem) {
                $sum += (float) ($lineItem['total'] ?? $lineItem['price'] ?? 0);
            }
            $total = $sum + $shipFee - $discount;
        }
        if ($total < 0) {
            $total = 0;
        }

        return [$total, $shipFee, $discount];
    }

    private function computeTotalFromProducts($order, float $shipFee=0, float $discount=0): float {
        $products = $this->attr($order,'products',[]);
        if (is_object($products) && method_exists($products,'toArray')) $products = $products->toArray();
        $sum = 0.0;
        if (is_array($products)) {
            foreach ($products as $p) {
                if (!is_array($p)) continue;
                $line = $p['totalAmount'] ?? $p['amount'] ?? null;
                if ($line === null) {
                    $qty = (float)($p['quantity'] ?? 1);
                    $price = (float)($p['priceAfterVAT'] ?? $p['price'] ?? $p['displaySalePrice'] ?? 0);
                    $line = $qty * $price;
                }
                $sum += (float)$line;
            }
        }
        $total = $sum + $shipFee - $discount;
        return $total > 0 ? $total : 0.0;
    }
}
