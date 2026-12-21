<?php

namespace Puleeno\NhanhVn\Syncer\Webhook;

use Puleeno\NhanhVn\Syncer\Webhook\Handler\InventoryChangeHandler;
use Puleeno\NhanhVn\Syncer\Webhook\Handler\OrderAddHandler;
use Puleeno\NhanhVn\Syncer\Webhook\Handler\OrderDeleteHandler;
use Puleeno\NhanhVn\Syncer\Webhook\Handler\OrderUpdateHandler;
use Puleeno\NhanhVn\Syncer\Webhook\Handler\ProductAddHandler;
use Puleeno\NhanhVn\Syncer\Webhook\Handler\ProductDeleteHandler;
use Puleeno\NhanhVn\Syncer\Webhook\Handler\ProductUpdateHandler;
use Puleeno\NhanhVn\Syncer\Webhook\Handler\WebhookHandlerInterface;

class WebhookDispatcher
{
    /** @var array<string,WebhookHandlerInterface> */
    private $handlers = [];
    /** @var array<string,mixed> */
    private $settings;

    /** @param array<string,mixed> $settings */
    public function __construct(array $settings = [])
    {
        $this->settings = $settings;
        $this->handlers = [
            'productAdd' => new ProductAddHandler($settings),
            'productUpdate' => new ProductUpdateHandler($settings),
            'productDelete' => new ProductDeleteHandler($settings),
            'inventoryChange' => new InventoryChangeHandler($settings),
            'orderAdd' => new OrderAddHandler($settings),
            'orderUpdate' => new OrderUpdateHandler($settings),
            'orderDelete' => new OrderDeleteHandler($settings),
        ];
    }

    /** @param array<string,mixed> $payload */
    public function dispatch(array $payload): array
    {
        $event = isset($payload['event']) ? (string) $payload['event'] : '';
        if ($event === '') {
            return ['ok' => false, 'error' => 'missing_event'];
        }
        if (!isset($this->handlers[$event])) {
            // acknowledge unknown events to avoid webhook retries storm
            return ['ok' => true, 'ignored' => true, 'event' => $event];
        }
        $key = $this->idempotencyKey($event, $payload);
        if ($key && !$this->acquireLock($key)) {
            return ['ok' => true, 'ignored' => true, 'event' => $event, 'reason' => 'duplicate_or_in_progress'];
        }
        try {
            $result = $this->handlers[$event]->handle($payload);
            $result['event'] = $event;
            return $result;
        } catch (\Throwable $e) {
            return ['ok' => false, 'event' => $event, 'error' => $e->getMessage()];
        } finally {
            if ($key) $this->releaseLock($key);
        }
    }

    /** @param array<string,mixed> $payload */
    private function idempotencyKey(string $event, array $payload): string
    {
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : [];
        $id = $data['id'] ?? $data['orderId'] ?? $data['productId'] ?? $payload['eventId'] ?? $payload['id'] ?? '';
        $biz = $payload['businessId'] ?? '';
        $parts = array_filter([ 'nhanh_wh', $biz, $event, $id ], static function ($v) { return $v !== '' && $v !== null; });
        $raw = implode('_', array_map('strval', $parts));
        if ($raw === 'nhanh_wh') return '';
        return substr(preg_replace('/[^A-Za-z0-9_\-]/', '_', $raw), 0, 172);
    }

    /** @var array<string,string> */
    private $lockTokens = [];

    private function acquireLock(string $key, int $ttl = 60): bool
    {
        $token = uniqid('wh_', true);
        $stored = ['token' => $token, 'expires' => time() + $ttl];
        if (function_exists('set_transient') && function_exists('get_transient')) {
            $existing = get_transient($key);
            if (is_array($existing) && (int)($existing['expires'] ?? 0) > time()) return false;
            if (set_transient($key, $stored, $ttl)) {
                $cur = get_transient($key);
                if (is_array($cur) && ($cur['token'] ?? '') === $token) {
                    $this->lockTokens[$key] = $token;
                    return true;
                }
            }
        }
        $existing = get_option($key);
        if (is_array($existing) && (int)($existing['expires'] ?? 0) > time()) return false;
        update_option($key, $stored, false);
        $cur = get_option($key);
        $ok = is_array($cur) && ($cur['token'] ?? '') === $token;
        if ($ok) $this->lockTokens[$key] = $token;
        return $ok;
    }

    private function releaseLock(string $key): void
    {
        $token = $this->lockTokens[$key] ?? '';
        unset($this->lockTokens[$key]);
        $value = function_exists('get_transient') ? get_transient($key) : false;
        if (!is_array($value)) $value = get_option($key);
        if (is_array($value) && ($token === '' || ($value['token'] ?? '') === $token)) {
            if (function_exists('delete_transient')) delete_transient($key);
            delete_option($key);
        }
    }
}
