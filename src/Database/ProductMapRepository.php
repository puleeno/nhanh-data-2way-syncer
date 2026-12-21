<?php

namespace Puleeno\NhanhVn\Syncer\Database;

/**
 * Repository over `nhanh_sync_product_map` — the canonical Nhanh→WC link.
 *
 * Import flow writes here first; the actual WooCommerce product create/update
 * is delegated to a dedicated WooBridge so the mapping table stays the source
 * of truth even if a WC call fails midway.
 */
class ProductMapRepository
{
    private function table(): string
    {
        return Schema::table('product_map');
    }

    /**
     * Upsert a product mapping row. Returns the row id (0 on failure).
     */
    public function upsert(array $data): int
    {
        global $wpdb;
        $now = current_time('mysql', 1);

        $payload = array_merge([
            'updated_at' => $now,
        ], $data);

        $existingId = 0;
        $code = (string) ($payload['nhanh_code'] ?? '');
        $nhanhId = (string) ($payload['nhanh_id'] ?? '');
        if ($code !== '') {
            $existingId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table()} WHERE nhanh_code = %s LIMIT 1", $code));
        }
        if ($existingId <= 0 && $nhanhId !== '') {
            $existingId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table()} WHERE nhanh_id = %s LIMIT 1", $nhanhId));
        }

        if ($existingId > 0) {
            $wpdb->update($this->table(), $payload, ['id' => $existingId]);
            return $existingId;
        }

        $payload['created_at'] = $now;
        $res = $wpdb->insert($this->table(), $payload);
        if ($res) {
            return (int) $wpdb->insert_id;
        }

        // Race fallback: another worker inserted first.
        if ($code !== '') {
            $existingId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table()} WHERE nhanh_code = %s LIMIT 1", $code));
        }
        if ($existingId <= 0 && $nhanhId !== '') {
            $existingId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->table()} WHERE nhanh_id = %s LIMIT 1", $nhanhId));
        }
        if ($existingId > 0) {
            $wpdb->update($this->table(), $payload, ['id' => $existingId]);
        }
        return $existingId;
    }

    /**
     * Get one row by nhanh_code.
     *
     * @return array<string,mixed>|null
     */
    public function findByCode(string $code): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table()} WHERE nhanh_code = %s", $code),
            ARRAY_A
        );
        return is_array($row) ? $row : null;
    }

    /**
     * Get one row by Nhanh product id.
     *
     * @return array<string,mixed>|null
     */
    public function findByNhanhId(string $nhanhId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table()} WHERE nhanh_id = %s", $nhanhId),
            ARRAY_A
        );
        return is_array($row) ? $row : null;
    }

    /**
     * Update the WooCommerce-side link after a product is created/updated.
     */
    public function linkWoo(int $mapId, int $wcProductId, int $wcVariationId = 0, ?string $wcSku = null): bool
    {
        global $wpdb;
        return (bool) $wpdb->update($this->table(), [
            'wc_product_id' => $wcProductId,
            'wc_variation_id' => $wcVariationId,
            'wc_sku' => $wcSku,
            'sync_status' => 'synced',
            'last_synced_at' => current_time('mysql', 1),
        ], ['id' => $mapId]);
    }

    /**
     * All product mappings for the admin list screen, newest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public function allForAdmin(int $limit = 5000): array
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$this->table()} ORDER BY id DESC LIMIT %d", $limit),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Aggregate counters for the KPI row.
     *
     * @return array{total:int,linked:int,with_image:int}
     */
    public function counts(): array
    {
        global $wpdb;
        $table = $this->table();

        return [
            'total' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}"),
            'linked' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE wc_product_id > 0"),
            'with_image' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE image_url IS NOT NULL AND image_url <> ''"),
        ];
    }

    /**
     * Mark a mapping row as failed with an error message.
     */
    public function markError(int $mapId, string $error): void
    {
        global $wpdb;
        $wpdb->update($this->table(), [
            'sync_status' => 'error',
            'last_error' => substr($error, 0, 255),
            'last_synced_at' => current_time('mysql', 1),
        ], ['id' => $mapId]);
    }
}