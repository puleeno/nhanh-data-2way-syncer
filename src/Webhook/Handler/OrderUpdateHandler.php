<?php

namespace Puleeno\NhanhVn\Syncer\Webhook\Handler;

use Puleeno\NhanhVn\Syncer\Database\JobRepository;
use Puleeno\NhanhVn\Syncer\Service\NhanhClientFactory;
use Puleeno\NhanhVn\Syncer\Sync\OrderSyncOrchestrator;

class OrderUpdateHandler implements WebhookHandlerInterface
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
        $orderId = 0;
        if (is_array($payload)) {
            $orderId = (int) ($payload['id'] ?? $payload['orderId'] ?? ($payload['info']['id'] ?? 0));
        }
        $orderCode = is_array($payload) ? (string) ($payload['code'] ?? ($payload['info']['code'] ?? ($payload['channel']['appOrderId'] ?? ''))) : '';

        if ($orderId <= 0) {
            return ['ok' => false, 'error' => 'missing_order_id'];
        }

        try {
            $factory = new NhanhClientFactory($this->settings);
            $client = $factory->make();
            if ($client === null) {
                return ['ok' => false, 'error' => 'missing_credentials'];
            }

            $orchestrator = new OrderSyncOrchestrator($client, $this->settings);
            $result = $orchestrator->syncOrderFromNhanh($orderId, 'webhook_update');

            return ['ok' => true, 'synced' => $result['success'], 'wc_order_id' => $result['wc_order_id'] ?? 0];
        } catch (\Throwable $e) {
            $this->logError($orderId, $orderCode, $e);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function logError(int $orderId, string $orderCode, \Throwable $e): void
    {
        $repo = new JobRepository();
        $repo->log(
            0,
            'webhook_order_update',
            'error',
            'Webhook order update failed',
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