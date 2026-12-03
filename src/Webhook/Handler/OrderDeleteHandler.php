<?php

namespace Puleeno\NhanhVn\Syncer\Webhook\Handler;

use Puleeno\NhanhVn\Syncer\Database\JobRepository;
use Puleeno\NhanhVn\Syncer\Database\Schema;

class OrderDeleteHandler implements WebhookHandlerInterface
{
    /** @var array<string,mixed> */
    private $settings;

    public function __construct(array $settings = [])
    {
        $this->settings = $settings;
    }

    /** @param array<string,mixed> $event */
    public function handle(array $event): array
    {
        $payload = $event['data'] ?? [];
        $orderId = isset($payload['id']) ? (int) $payload['id'] : 0;
        $orderCode = isset($payload['code']) ? (string) $payload['code'] : '';

        if ($orderId <= 0) {
            return ['ok' => false, 'error' => 'missing_order_id'];
        }

        try {
            global $wpdb;
            $table = Schema::table('order_map');
            $deleted = $wpdb->delete($table, ['nhanh_order_id' => (string) $orderId], ['%s']);

            if ($deleted) {
                $this->logSuccess($orderId, $orderCode);
                return ['ok' => true, 'deleted' => true];
            }

            return ['ok' => true, 'deleted' => false, 'message' => 'order_map_not_found'];
        } catch (\Throwable $e) {
            $this->logError($orderId, $orderCode, $e);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function logSuccess(int $orderId, string $orderCode): void
    {
        $repo = new JobRepository();
        $repo->log(
            0,
            'webhook_order_delete',
            'success',
            'Webhook order deleted, mapping removed',
            'Order mapping removed from nhanh_sync_order_map',
            null,
            $orderCode ?: "ID:$orderId",
            [
                'direction' => 'nhanh_to_wc',
                'nhanh_order_id' => (string) $orderId,
                'source' => 'webhook',
            ]
        );
    }

    private function logError(int $orderId, string $orderCode, \Throwable $e): void
    {
        $repo = new JobRepository();
        $repo->log(
            0,
            'webhook_order_delete',
            'error',
            'Webhook order delete failed',
            $e->getMessage(),
            null,
            $orderCode ?: "ID:$orderId",
            [
                'direction' => 'nhanh_to_wc',
                'nhanh_order_id' => (string) $orderId,
                'source' => 'webhook',
            ]
        );
    }
}