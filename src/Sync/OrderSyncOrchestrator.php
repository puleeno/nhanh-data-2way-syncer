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

        try {
            // 1. Fetch order details from Nhanh
            $orderResponse = $this->client->orders()->searchById($nhanhOrderId);
            $orders = $orderResponse->getOrders();

            if (empty($orders)) {
                $this->logError($nhanhOrderId, 'Order not found in Nhanh');
                return ['success' => false, 'wc_order_id' => 0, 'message' => 'Order not found in Nhanh'];
            }

            $nhanhOrder = $orders[0];

            // 2. Check if already mapped
            global $wpdb;
            $table = Schema::table('order_map');
            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT wc_order_id FROM {$table} WHERE nhanh_order_id = %s",
                (string) $nhanhOrderId
            ), ARRAY_A);

            $wcOrderId = $existing ? (int) $existing['wc_order_id'] : 0;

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
            $this->updateOrderMapping($wcOrderId, $nhanhOrder, $source);

            // 7. Log success
            $this->logSuccess($nhanhOrderId, $wcOrderId, $nhanhOrder, $source, $message);

            return ['success' => true, 'wc_order_id' => $wcOrderId, 'message' => $message];

        } catch (\Throwable $e) {
            $this->logError($nhanhOrderId, $e->getMessage());
            return ['success' => false, 'wc_order_id' => 0, 'message' => $e->getMessage()];
        }
    }

    private function logSuccess(int $nhanhOrderId, int $wcOrderId, $nhanhOrder, string $source, string $message): void
    {
        $this->jobs->log(
            $this->jobId > 0 ? $this->jobId : 0,
            'order_sync',
            'success',
            "Order {$message} from Nhanh (source: {$source})",
            sprintf('Nhanh ID: %s, Code: %s, WC Order: %d', $nhanhOrderId, $nhanhOrder->getCode() ?? '', $wcOrderId),
            null,
            (string) ($nhanhOrder->getCode() ?? $nhanhOrderId),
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
        $mobile = $nhanhOrder->getCustomerMobile();
        $name = $nhanhOrder->getCustomerName();
        $email = $nhanhOrder->getCustomerEmail();
        $address = $nhanhOrder->getCustomerAddress();
        $city = $nhanhOrder->getCustomerCity();
        $district = $nhanhOrder->getCustomerDistrict();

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
                $parts = explode(' ', trim($name), 2);
                update_user_meta($customerId, 'first_name', $parts[0] ?? '');
                update_user_meta($customerId, 'last_name', $parts[1] ?? '');
                update_user_meta($customerId, 'billing_first_name', $parts[0] ?? '');
                update_user_meta($customerId, 'billing_last_name', $parts[1] ?? '');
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
            $nhanhCustomerId = $nhanhOrder->getCustomerId();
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
        $products = $nhanhOrder->getProducts();
        $lineItems = [];

        if (empty($products) || !is_array($products)) {
            return $lineItems;
        }

        foreach ($products as $item) {
            if (!is_array($item)) {
                continue;
            }

            $nhanhProductId = isset($item['productId']) ? (string) $item['productId'] : '';
            $sku = isset($item['sku']) ? (string) $item['sku'] : '';
            $barcode = isset($item['barcode']) ? (string) $item['barcode'] : '';
            $name = isset($item['name']) ? (string) $item['name'] : '';
            $quantity = isset($item['quantity']) ? (int) $item['quantity'] : 1;
            $price = isset($item['price']) ? (float) $item['price'] : 0;
            $discount = isset($item['discount']) ? (float) $item['discount'] : 0;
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
                'subtotal' => ($price - $discount) * $quantity,
                'total' => ($price - $discount) * $quantity,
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

        // Add line items
        foreach ($lineItems as $item) {
            if ($item['product_id'] > 0) {
                $wcOrder->add_product(
                    wc_get_product($item['product_id']),
                    $item['quantity'],
                    $item['variation_id'] > 0 ? [$item['variation_id']] : []
                );
            } else {
                // Add line item without product (custom line item)
                $wcOrder->add_product(
                    new \WC_Product_Simple(),
                    $item['quantity'],
                    []
                );
                // We need to manually set the name/price for custom items
                $items = $wcOrder->get_items();
                $lastItem = end($items);
                if ($lastItem) {
                    $lastItem->set_name($item['name']);
                    $lastItem->set_subtotal($item['price']);
                    $lastItem->set_total($item['price'] * $item['quantity']);
                    foreach ($item['meta_data'] as $key => $value) {
                        $lastItem->update_meta_data($key, $value);
                    }
                    $lastItem->save();
                }
            }
        }

        // Set order totals from Nhanh
        $totalMoney = $nhanhOrder->getCalcTotalMoney() ?? 0;
        $shipFee = $nhanhOrder->getShipFee() ?? 0;
        $discount = $nhanhOrder->getMoneyDiscount() ?? 0;

        $wcOrder->set_total($totalMoney);
        $wcOrder->set_shipping_total($shipFee);
        $wcOrder->set_discount_total($discount);

        // Set payment method and status
        $this->setOrderPaymentAndStatus($wcOrder, $nhanhOrder);

        // Set Nhanh metadata
        $wcOrder->update_meta_data('_nhanh_order_id', (string) $nhanhOrder->getId());
        $wcOrder->update_meta_data('_nhanh_order_code', (string) ($nhanhOrder->getCode() ?? ''));
        $wcOrder->update_meta_data('_nhanh_order_type', (string) ($nhanhOrder->getType() ?? ''));
        $wcOrder->update_meta_data('_nhanh_order_status', (string) ($nhanhOrder->getStatusName() ?? ''));
        $wcOrder->update_meta_data('_nhanh_created_datetime', (string) ($nhanhOrder->getCreatedDateTime() ?? ''));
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

        $totalMoney = $nhanhOrder->getCalcTotalMoney() ?? 0;
        $shipFee = $nhanhOrder->getShipFee() ?? 0;
        $discount = $nhanhOrder->getMoneyDiscount() ?? 0;

        $wcOrder->set_total($totalMoney);
        $wcOrder->set_shipping_total($shipFee);
        $wcOrder->set_discount_total($discount);

        $this->setOrderPaymentAndStatus($wcOrder, $nhanhOrder);

        $wcOrder->update_meta_data('_nhanh_order_code', (string) ($nhanhOrder->getCode() ?? ''));
        $wcOrder->update_meta_data('_nhanh_order_status', (string) ($nhanhOrder->getStatusName() ?? ''));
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
        $name = $nhanhOrder->getCustomerName();
        $mobile = $nhanhOrder->getCustomerMobile();
        $email = $nhanhOrder->getCustomerEmail();
        $address = $nhanhOrder->getCustomerAddress();
        $city = $nhanhOrder->getCustomerCity();
        $district = $nhanhOrder->getCustomerDistrict();

        if ($name) {
            $parts = explode(' ', trim($name), 2);
            $wcOrder->{"set_{$prefix}first_name"}($parts[0] ?? '');
            $wcOrder->{"set_{$prefix}last_name"}($parts[1] ?? '');
        }
        if ($mobile) {
            $wcOrder->{"set_{$prefix}phone"}($mobile);
        }
        if ($email) {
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
        $statusCode = $nhanhOrder->getStatusCode();
        $statusName = $nhanhOrder->getStatusName();
        $moneyTransfer = $nhanhOrder->getMoneyTransfer() ?? 0;
        $paymentGateway = $nhanhOrder->getTrafficSourceName() ?? '';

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
    private function mapNhanhStatusToWc(?string $statusCode, ?string $statusName): string
    {
        if ($statusCode === null) {
            return 'pending';
        }

        // Common Nhanh status codes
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
    private function updateOrderMapping(int $wcOrderId, $nhanhOrder, string $source): void
    {
        global $wpdb;
        $table = Schema::table('order_map');

        $wpdb->replace($table, [
            'wc_order_id' => $wcOrderId,
            'nhanh_order_id' => (string) $nhanhOrder->getId(),
            'nhanh_order_code' => (string) ($nhanhOrder->getCode() ?? ''),
            'source' => $source,
            'sync_status' => 'synced',
            'total_amount' => $nhanhOrder->getCalcTotalMoney() ?? 0,
            'last_synced_at' => current_time('mysql', 1),
            'updated_at' => current_time('mysql', 1),
        ], ['%d', '%s', '%s', '%s', '%s', '%f', '%s', '%s']);
    }
}