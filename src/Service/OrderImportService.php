<?php

namespace Puleeno\NhanhVn\Syncer\Service;

use Puleeno\NhanhVn\Syncer\Database\JobRepository;
use Puleeno\NhanhVn\Syncer\Database\OrderMapRepository;
use Puleeno\NhanhVn\Syncer\Service\NhanhClientFactory;
use Puleeno\NhanhVn\Syncer\Sync\OrderSyncOrchestrator;

class OrderImportService
{
    private const JOB_TYPE_ORDER_IMPORT = 'order_import';

    /** @var JobRepository */
    private $jobs;
    /** @var OrderMapRepository */
    private $orderMaps;
    /** @var array<string,mixed>|null */
    private $settings;
    /** @var object|null */
    private $client;
    /** @var float */
    private $deadline = 0.0;
    /** @var int */
    private $maxOrders = 50;
    /** @var int */
    private $currentJobId = 0;
    /** @var bool */
    private $detailedLogging = false;
    /** @var array<string,string> */
    private $lastSectionErrors = [];

    public function __construct(
        JobRepository $jobs,
        OrderMapRepository $orderMaps,
        ?array $settings = null,
        $client = null
    ) {
        $this->jobs = $jobs;
        $this->orderMaps = $orderMaps;
        $this->settings = $settings;
        $this->client = $client;
    }

    /** @return array<string,mixed> */
    public function run(array $context = []): array
    {
        $jobId = $this->jobs->create(self::JOB_TYPE_ORDER_IMPORT, ['trigger' => $context['trigger'] ?? 'cron']);
        if ($jobId <= 0) {
            return ['ok' => false, 'job_id' => 0, 'error' => 'cannot_create_job'];
        }
        $this->currentJobId = $jobId;
        $this->jobs->start($jobId);

        $started = microtime(true);
        $scanned = 0;
        $updated = 0;
        $failed = 0;
        $failures = [];
        $errorDetail = '';
        $deferred = 0;

        $maxSeconds = isset($this->settings()['order_import_max_seconds']) ? max(10, (int) $this->settings()['order_import_max_seconds']) : 300;
        $rawMax = isset($this->settings()['order_import_max_per_run']) ? (int) $this->settings()['order_import_max_per_run'] : 0;
        $this->maxOrders = $rawMax > 0 ? $rawMax : PHP_INT_MAX;
        $this->deadline = $started + $maxSeconds;
        $this->detailedLogging = !empty($this->settings()['detailed_import_logging']);

        $this->jobs->log(
            $jobId,
            'order_import_start',
            'info',
            'Bắt đầu đồng bộ đơn hàng Nhanh → WooCommerce',
            sprintf(
                'Trigger: %s | max_orders=%d | max_seconds=%d | detailed_logging=%s',
                (string) ($context['trigger'] ?? 'cron'),
                $this->maxOrders,
                $maxSeconds,
                $this->detailedLogging ? 'on' : 'off'
            ),
            null,
            null,
            ['source' => (string) ($context['trigger'] ?? 'cron')]
        );

        try {
            $client = $this->client();
            if ($client === null) {
                throw new \RuntimeException('missing_credentials');
            }

            // Get last synced timestamp to fetch only new/updated orders
            $lastSynced = $this->getLastSyncedTimestamp();

            $orderResult = $this->safeSection('orders', function () use ($client, $lastSynced) {
                return $this->importOrdersPaged($client, $lastSynced);
            }, ['scanned' => 0, 'updated' => 0, 'failed' => 0, 'skipped' => 0, 'deferred' => 0]);

            $scanned += $orderResult['scanned'];
            $updated += $orderResult['updated'];
            $failed += $orderResult['failed'];
            $deferred = (int) ($orderResult['deferred'] ?? 0);

            if ($orderResult['failed'] > 0) {
                $failures[] = 'orders';
            }

            $status = ($failed > 0) ? 'partial' : 'success';
            $sectionErrors = $this->sectionErrorSummary();
            if ($sectionErrors !== '') {
                $errorDetail = $sectionErrors;
                if ($status === 'success') $status = 'partial';
            }
            if ($deferred > 0 && $status === 'success') $status = 'partial';

            if ($status === 'partial' && $errorDetail === '' && $failures) {
                $errorDetail = 'sections_failed:' . implode(',', $failures);
            }
        } catch (\Throwable $e) {
            $status = 'failed';
            $errorDetail = $e->getMessage();
            $this->jobs->log($jobId, 'order_import_error', 'error', 'Lỗi đồng bộ đơn hàng Nhanh → WooCommerce', $errorDetail);
        }

        $this->jobs->finish($jobId, $status, $scanned, $updated, $failed, [
            'trigger' => $context['trigger'] ?? 'cron',
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'error' => $errorDetail,
            'sections_failed' => $failures,
            'section_errors' => $this->lastSectionErrors,
            'deferred' => $deferred,
            'orders' => $orderResult ?? [],
        ]);

        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $this->jobs->log(
            $jobId,
            self::JOB_TYPE_ORDER_IMPORT,
            $status,
            self::logTitle($status),
            $this->buildLogDetail($scanned, $updated, $failed, $orderResult ?? [], $errorDetail),
            $durationMs
        );

        $this->currentJobId = 0;

        return [
            'ok' => $status === 'success',
            'job_id' => $jobId,
            'status' => $status,
            'scanned' => $scanned,
            'updated' => $updated,
            'failed' => $failed,
            'deferred' => $deferred,
            'duration_ms' => $durationMs,
            'error' => $errorDetail ?: null,
        ];
    }

    private function importOrdersPaged($client, ?string $lastSynced): array
    {
        $http = (new NhanhClientFactory($this->settings()))->httpService();

        $state = get_option('nhan_syncer_order_import_cursor');
        $next = (is_array($state) && !empty($state['next'])) ? $state['next'] : null;

        $total = ['scanned' => 0, 'updated' => 0, 'failed' => 0, 'skipped' => 0, 'deferred' => 0];
        $processed = 0;
        $guard = 0;
        $pageNo = 0;

        $orchestrator = new OrderSyncOrchestrator($client, $this->settings());

        while ($guard < 50) {
            $guard++;
            $pageNo++;

            $searchParams = ['paginator' => ['size' => 100]];
            if ($lastSynced) {
                $searchParams['updatedDateTimeFrom'] = $lastSynced;
            }
            if (!empty($next)) {
                $searchParams['paginator']['next'] = $next;
            }

            $this->jobs->log(
                $this->currentJobId,
                'order_page',
                'info',
                'Tải trang đơn hàng #' . $pageNo,
                sprintf('Từ Nhanh (cursor_next=%s, from=%s)', $next ? 'yes' : 'no', $lastSynced ?? 'all'),
                null,
                null,
                ['payload_json' => function_exists('wp_json_encode') ? wp_json_encode(['page' => $pageNo, 'params' => $searchParams]) : null]
            );

            try {
                $response = $client->orders()->search($searchParams);
                $orders = $response->getOrders();
                $next = null;
                if (is_object($response)) {
                    if (method_exists($response, 'getNext')) {
                        $next = $response->getNext();
                    } elseif (method_exists($response, 'getNextCursor')) {
                        $next = $response->getNextCursor();
                    } elseif (method_exists($response, 'hasNextPage') && method_exists($response, 'getNextPage') && $response->hasNextPage()) {
                        $next = $response->getNextPage();
                    } elseif (method_exists($response, 'toArray')) {
                        $arr = $response->toArray();
                        $next = $arr['paginator']['next'] ?? $arr['next'] ?? null;
                        if (empty($next) && !empty($arr['page']) && !empty($arr['totalPages']) && (int)$arr['page'] < (int)$arr['totalPages']) {
                            $next = (int)$arr['page'] + 1;
                        }
                    }
                }
                if ($next === '' || $next === false) {
                    $next = null;
                }
            } catch (\Throwable $e) {
                $this->jobs->log($this->currentJobId, 'order_page', 'error', 'Lỗi gọi API Nhanh', $e->getMessage());
                $total['failed']++;
                break;
            }

            $batch = is_array($orders) ? $orders : ($orders instanceof \Illuminate\Support\Collection ? $orders->all() : []);

            $this->jobs->log(
                $this->currentJobId,
                'order_page',
                'info',
                'Nhận đơn hàng từ Nhanh',
                sprintf('%d đơn hàng', count($batch)),
                null,
                null,
                ['payload_json' => function_exists('wp_json_encode') ? wp_json_encode(['page' => $pageNo, 'count' => count($batch), 'has_next' => !empty($next)]) : null]
            );

            $pageResult = $this->processOrderBatch($orchestrator, $batch);
            $total['scanned'] += (int) $pageResult['scanned'];
            $total['updated'] += (int) $pageResult['updated'];
            $total['failed'] += (int) $pageResult['failed'];
            $total['skipped'] += (int) ($pageResult['skipped'] ?? 0);
            $processed += (int) $pageResult['scanned'];

            $hitBudget = ($pageResult['deferred'] ?? 0) > 0
                || $processed >= $this->maxOrders
                || microtime(true) >= $this->deadline;

            if (empty($next)) {
                delete_option('nhan_syncer_order_import_cursor');
                break;
            }

            update_option('nhan_syncer_order_import_cursor', [
                'next' => $next,
                'updated_at' => time(),
            ]);

            if ($hitBudget) {
                $total['deferred'] = 1;
                $this->jobs->log($this->currentJobId, 'order_page', 'warning', 'Tạm dừng import đơn hàng (đạt giới hạn), sẽ tiếp tục lần sau', sprintf('Đã xử lý %d đơn hàng trong run này, còn lại sẽ tiếp tục từ cursor.', $processed));
                break;
            }
        }

        return $total;
    }

    private function processOrderBatch(OrderSyncOrchestrator $orchestrator, array $orders): array
    {
        $scanned = 0;
        $updated = 0;
        $failed = 0;
        $skipped = 0;
        $deferred = 0;

        foreach ($orders as $order) {
            if ($scanned >= $this->maxOrders || microtime(true) >= $this->deadline) {
                $deferred = 1;
                break;
            }

            $orderId = $this->extractOrderId($order);
            if ($orderId <= 0) {
                $failed++;
                $this->logDetail('order_sync', 'error', 'Lỗi đồng bộ đơn hàng', 'Không xác định được ID đơn hàng Nhanh', '');
                continue;
            }

            $scanned++;

            try {
                // Check if already synced recently
                $mapped = $this->orderMaps->findByNhanhOrderId((string) $orderId);
                if ($mapped && !empty($mapped['last_synced_at'])) {
                    $lastSynced = strtotime($mapped['last_synced_at']);
                    $orderUpdated = $this->extractOrderUpdatedAt($order);
                    if ($orderUpdated && $lastSynced >= $orderUpdated) {
                        $skipped++;
                        continue;
                    }
                }

                $result = $orchestrator->syncOrderFromNhanh($orderId, 'cron');

                if ($result['success']) {
                    $updated++;
                } else {
                    $failed++;
                    $this->logDetail('order_sync', 'error', 'Đơn hàng đồng bộ thất bại', sprintf('Nhanh ID: %d - %s', $orderId, $result['message']), (string) $orderId);
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->logDetail('order_sync', 'error', 'Lỗi đồng bộ đơn hàng', sprintf('Nhanh ID: %d - %s', $orderId, $e->getMessage()), (string) $orderId);
            }
        }

        return ['scanned' => $scanned, 'updated' => $updated, 'failed' => $failed, 'skipped' => $skipped, 'deferred' => $deferred];
    }

    /**
     * @param mixed $order
     */
    private function extractOrderId($order): int
    {
        if (is_array($order)) {
            $id = $order['id'] ?? $order['orderId'] ?? ($order['info']['id'] ?? 0);
            return (int) $id;
        }
        if (is_object($order)) {
            if (method_exists($order, 'getId')) {
                $id = $order->getId();
                if (!empty($id)) return (int) $id;
            }
            if (method_exists($order, 'getAttribute')) {
                $id = $order->getAttribute('id');
                if (!empty($id)) return (int) $id;
                $info = $order->getAttribute('info');
                if (is_array($info) && !empty($info['id'])) return (int) $info['id'];
            }
            if (method_exists($order, 'toArray')) {
                $arr = $order->toArray();
                if (is_array($arr)) {
                    $id = $arr['id'] ?? $arr['orderId'] ?? ($arr['info']['id'] ?? 0);
                    if (!empty($id)) return (int) $id;
                }
            }
        }
        return 0;
    }

    /**
     * @param mixed $order
     */
    private function extractOrderUpdatedAt($order): int
    {
        if (is_array($order)) {
            $v = $order['updatedAt'] ?? ($order['info']['updatedAt'] ?? 0);
            return (int) $v;
        }
        if (is_object($order)) {
            if (method_exists($order, 'getUpdatedAt')) {
                $v = $order->getUpdatedAt();
                if (!empty($v)) return (int) $v;
            }
            if (method_exists($order, 'getAttribute')) {
                $v = $order->getAttribute('updatedAt');
                if (!empty($v)) return (int) $v;
                $info = $order->getAttribute('info');
                if (is_array($info) && !empty($info['updatedAt'])) return (int) $info['updatedAt'];
            }
        }
        return 0;
    }

    private function getLastSyncedTimestamp(): ?string
    {
        $lastSynced = get_option('nhan_syncer_last_order_sync');
        if (!empty($lastSynced) && is_numeric($lastSynced)) {
            // Subtract 5 minutes to avoid missing edge cases
            return date('Y-m-d H:i:s', (int) $lastSynced - 300);
        }
        return null;
    }

    /** @return array<string,mixed> */
    private function settings(): array
    {
        $defaults = class_exists('Puleeno\\NhanhVn\\Syncer\\Config\\Defaults')
            ? \Puleeno\NhanhVn\Syncer\Config\Defaults::settings()
            : [];

        if (is_array($this->settings)) {
            return array_merge($defaults, $this->settings);
        }
        if (class_exists('Puleeno\\NhanhVn\\Syncer\\Plugin')) {
            return array_merge($defaults, (array) \Puleeno\NhanhVn\Syncer\Plugin::get_settings());
        }
        return $defaults;
    }

    private function client()
    {
        if ($this->client) return $this->client;
        $factory = new NhanhClientFactory($this->settings());
        $this->client = $factory->make();
        return $this->client;
    }

    private function safeSection(string $name, callable $fn, array $fallback): array
    {
        try {
            $result = $fn();
            return is_array($result) ? $result : $fallback;
        } catch (\Throwable $e) {
            $this->lastSectionErrors[$name] = $e->getMessage();
            $this->jobs->log($this->currentJobId, $name . '_sync', 'error', 'Lỗi section ' . $name, $e->getMessage());
            return $fallback;
        }
    }

    private function sectionErrorSummary(): string
    {
        if (!$this->lastSectionErrors) return '';
        $parts = [];
        foreach ($this->lastSectionErrors as $name => $msg) $parts[] = $name . ': ' . $msg;
        return 'sections=' . implode('; ', $parts);
    }

    private static function logTitle(string $status): string
    {
        switch ($status) {
            case 'success': return 'Đồng bộ đơn hàng Nhanh → WooCommerce thành công';
            case 'partial': return 'Đồng bộ đơn hàng Nhanh → WooCommerce hoàn tất (một phần)';
            case 'failed': return 'Đồng bộ đơn hàng Nhanh → WooCommerce thất bại';
            default: return 'Đồng bộ đơn hàng Nhanh → WooCommerce';
        }
    }

    private function buildLogDetail(int $scanned, int $updated, int $failed, array $orders, string $errorDetail): string
    {
        $parts = [];
        $parts[] = sprintf('Đơn hàng: quét %d, cập nhật %d, bỏ qua %d, lỗi %d', $scanned, $updated, $orders['skipped'] ?? 0, $failed);
        $parts[] = sprintf('Tổng: quét %d, cập nhật %d, lỗi %d', $scanned, $updated, $failed);
        $sections = $this->sectionErrorSummary();
        if ($sections !== '') $parts[] = $sections;
        if ($errorDetail !== '') $parts[] = 'Lỗi: ' . $errorDetail;
        return implode(' | ', $parts);
    }

    private function logDetail(string $type, string $status, string $title, string $detail = '', ?string $ref = null): void
    {
        if (!$this->detailedLogging || $this->currentJobId <= 0) {
            return;
        }
        $this->jobs->log($this->currentJobId, $type, $status, $title, $detail, null, $ref);
    }
}