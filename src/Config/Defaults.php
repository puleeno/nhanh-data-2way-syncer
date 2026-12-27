<?php

namespace Puleeno\NhanhVn\Syncer\Config;

class Defaults
{
    public const OPTION_SETTINGS = 'nhanh_syncer_settings';

    /**
     * @return array<string,mixed>
     */
    public static function settings(): array
    {
        $settingsUrl = function_exists('admin_url') ? admin_url('admin.php?page=nhanh-syncer-settings') : '';
        return [
            'app_id' => '',
            'secret_key' => '',
            'access_token' => '',
            'business_id' => '',
            'business_name' => '',
            'return_link' => $settingsUrl,
            'webhook_url' => function_exists('home_url') ? home_url('/wp-json/nhanh-syncer/v1/webhook') : '',
            'webhook_secret' => '',
            'webhook_active' => 1,
            'auto_sync_enabled' => 1,
            'sync_interval_minutes' => 3,
            'safety_stock_buffer' => 2,
            'auto_price_update' => 1,
            'auto_stock_update' => 1,
            'auto_create_missing_web_product' => 0,
            'brand_taxonomy' => 'product_brand',
            // Keep WooCommerce term names when true = false (default). Enable to rename from Nhanh.
            'sync_term_names' => 0,
            // Post status applied to products created by the Nhanh -> Woo import.
            'import_post_status' => 'publish',
            // Import performance / scoping knobs.
            'import_images' => 1,
            'import_max_per_run' => 500,
            'import_max_seconds' => 600,
            // Order import settings
            'auto_order_sync_enabled' => 1,
            'order_sync_interval_minutes' => 15,
            'order_import_max_per_run' => 500,
            'order_import_max_seconds' => 300,
            // Detailed per-item audit logging (categories/products/images/publish status)
            'detailed_import_logging' => 1,
            // UI/performance modes for catalogs with many products/variations/orders.
            'ui_mode' => 'compact', // compact|advanced
            'products_per_page_compact' => 20,
            'products_per_page_advanced' => 100,
            'terms_per_page_compact' => 20,
            'terms_per_page_advanced' => 100,
            'orders_per_page_compact' => 20,
            'orders_per_page_advanced' => 100,
            'logs_per_page_compact' => 20,
            'logs_per_page_advanced' => 100,
            // Disable writing to nhanh_sync_logs table to control DB growth on low-memory VPS.
            'disable_sync_logs' => 0,
            // Image storage mode: 'reference' (default, GUID=URL, no download) | 'local' (download to disk)
            'image_storage_mode' => 'reference',
            'is_connected' => 0,
            'ping_latency_ms' => 0,
            'last_heartbeat' => '',
        ];
    }
}
