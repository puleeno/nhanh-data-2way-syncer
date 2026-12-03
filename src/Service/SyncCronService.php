<?php

namespace Puleeno\NhanhVn\Syncer\Service;

use Puleeno\NhanhVn\Syncer\Database\JobRepository;
use Puleeno\NhanhVn\Syncer\Service\OrderImportService;

/**
 * WP Cron glue for Nhanh Data 2-Way Syncer imports.
 *
 * Mirrors how WooCommerce schedules its own recurring jobs:
 *   - register a custom recurrence interval (`nhanh_syncer_15min`, ...)
 *   - `wp_schedule_event()` with that interval on plugin activation / settings save
 *   - `wp_clear_scheduled_hook()` on deactivation or when auto sync is disabled
 *
 * A WP-cron-driven job means no long-running background worker is required —
 * wp-cron.php picks the event up on the next scheduled tick.
 */
class SyncCronService
{
    public const HOOK = 'nhanh_syncer_run_import';
    public const ORDER_HOOK = 'nhanh_syncer_run_order_import';

    /** A running job older than this is treated as crashed and reclaimed. */
    public const STALE_JOB_SECONDS = 900;

    /** @var JobRepository */
    private $jobs;

    public function __construct(JobRepository $jobs)
    {
        $this->jobs = $jobs;
    }

    /**
     * Activate plugin: schedule recurring import event if auto sync is enabled.
     */
    public function activate(): void
    {
        $settings = $this->settings();
        $interval = $this->resolveInterval($settings);
        if ($interval <= 0 || empty($settings['auto_sync_enabled'])) {
            $this->clearCron();
            return;
        }
        $this->scheduleRecurring($interval);

        // Also schedule order import if enabled
        $orderInterval = $this->resolveOrderInterval($settings);
        if ($orderInterval > 0 && !empty($settings['auto_order_sync_enabled'])) {
            $this->scheduleOrderRecurring($orderInterval);
        } else {
            $this->clearOrderCron();
        }
    }

    /**
     * Deactivate plugin: clear the scheduled event.
     */
    public function deactivate(): void
    {
        $this->clearCron();
        $this->clearOrderCron();
    }

    /**
     * Settings save hook: reschedule based on new auto_sync_enabled + interval.
     */
    public function onSettingsSave(array $settings): void
    {
        $interval = $this->resolveInterval($settings);
        if ($interval <= 0 || empty($settings['auto_sync_enabled'])) {
            $this->clearCron();
        } else {
            $this->scheduleRecurring($interval);
        }

        $orderInterval = $this->resolveOrderInterval($settings);
        if ($orderInterval > 0 && !empty($settings['auto_order_sync_enabled'])) {
            $this->scheduleOrderRecurring($orderInterval);
        } else {
            $this->clearOrderCron();
        }
    }

    /**
     * Schedule an immediate one-shot import (used by admin button / manual run).
     */
    public function runImmediately(): int
    {
        $timestamp = time();
        if (function_exists('wp_schedule_single_event')) {
            wp_clear_scheduled_hook(self::HOOK . '_once');
            wp_schedule_single_event($timestamp, self::HOOK . '_once');
        }
        return $timestamp;
    }

    /**
     * Schedule an immediate one-shot order import.
     */
    public function runOrderImportImmediately(): int
    {
        $timestamp = time();
        if (function_exists('wp_schedule_single_event')) {
            wp_clear_scheduled_hook(self::ORDER_HOOK . '_once');
            wp_schedule_single_event($timestamp, self::ORDER_HOOK . '_once');
        }
        return $timestamp;
    }

    /**
     * Dispatch the import service now. Called by admin action or external cron.
     *
     * @return array<string,mixed>
     */
    public function dispatchNow(array $settings = []): array
    {
        $settings = $settings ?: $this->settings();
        $interval = $this->resolveInterval($settings);
        if ($interval <= 0) {
            return ['ok' => false, 'error' => 'auto_sync_disabled'];
        }

        // Prevent duplicate concurrent runs. A job whose started_at is older than
        // the stale threshold is considered crashed and reclaimed, otherwise a
        // single killed run would block every future import forever.
        $staleBefore = gmdate('Y-m-d H:i:s', time() - self::STALE_JOB_SECONDS);
        foreach ($this->jobs->recent(5) as $job) {
            if ($job['job_type'] !== 'import' || $job['status'] !== 'running') {
                continue;
            }
            $startedAt = (string) ($job['started_at'] ?? '');
            if ($startedAt !== '' && $startedAt < $staleBefore) {
                $this->jobs->finish((int) $job['id'], 'failed', 0, 0, 0, ['error' => 'stale_running_job_reclaimed']);
                continue;
            }
            return ['ok' => false, 'error' => 'already_running'];
        }

        $import = new ImportService(
            $this->jobs,
            new \Puleeno\NhanhVn\Syncer\Database\ProductMapRepository(),
            new \Puleeno\NhanhVn\Syncer\Database\TermMapRepository(),
            new \Puleeno\NhanhVn\Syncer\Woo\WooBridge()
        );

        return $import->run(['trigger' => 'manual']);
    }

    /**
     * Dispatch the order import service now.
     *
     * @return array<string,mixed>
     */
    public function dispatchOrderImportNow(array $settings = []): array
    {
        $settings = $settings ?: $this->settings();
        $orderInterval = $this->resolveOrderInterval($settings);
        if ($orderInterval <= 0) {
            return ['ok' => false, 'error' => 'auto_order_sync_disabled'];
        }

        $staleBefore = gmdate('Y-m-d H:i:s', time() - self::STALE_JOB_SECONDS);
        foreach ($this->jobs->recent(5) as $job) {
            if ($job['job_type'] !== 'order_import' || $job['status'] !== 'running') {
                continue;
            }
            $startedAt = (string) ($job['started_at'] ?? '');
            if ($startedAt !== '' && $startedAt < $staleBefore) {
                $this->jobs->finish((int) $job['id'], 'failed', 0, 0, 0, ['error' => 'stale_running_job_reclaimed']);
                continue;
            }
            return ['ok' => false, 'error' => 'already_running'];
        }

        $import = new OrderImportService(
            $this->jobs,
            new \Puleeno\NhanhVn\Syncer\Database\OrderMapRepository()
        );

        return $import->run(['trigger' => 'manual']);
    }

    // ---------------------------------------------------------------
    // Internal helpers
    // ---------------------------------------------------------------

    /**
     * @param array<string,mixed> $settings
     */
    private function resolveInterval(array $settings): int
    {
        $interval = $settings['sync_interval_minutes'] ?? 0;
        if (!is_numeric($interval)) {
            return 0;
        }
        $interval = (int) $interval;
        return $interval >= 3 ? $interval : 0;
    }

    /**
     * @param array<string,mixed> $settings
     */
    private function resolveOrderInterval(array $settings): int
    {
        $interval = $settings['order_sync_interval_minutes'] ?? 0;
        if (!is_numeric($interval)) {
            return 0;
        }
        $interval = (int) $interval;
        return $interval >= 3 ? $interval : 0;
    }

    private function scheduleRecurring(int $intervalMinutes): void
    {
        if (!function_exists('wp_schedule_event')) {
            return;
        }
        $timestamp = time();
        wp_clear_scheduled_hook(self::HOOK);
        $recurrence = $this->recurrenceIdentifier($intervalMinutes);
        wp_schedule_event($timestamp, $recurrence, self::HOOK);
    }

    private function scheduleOrderRecurring(int $intervalMinutes): void
    {
        if (!function_exists('wp_schedule_event')) {
            return;
        }
        $timestamp = time();
        wp_clear_scheduled_hook(self::ORDER_HOOK);
        $recurrence = $this->recurrenceIdentifier($intervalMinutes);
        wp_schedule_event($timestamp, $recurrence, self::ORDER_HOOK);
    }

    private function clearCron(): void
    {
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::HOOK);
        }
    }

    private function clearOrderCron(): void
    {
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::ORDER_HOOK);
        }
    }

    /**
     * Map a minutes interval to a WP cron recurrence identifier.
     * Registered dynamically so WP cron knows the interval.
     */
    public static function recurrenceIdentifier(int $intervalMinutes): string
    {
        return 'nhanh_syncer_' . $intervalMinutes . 'min';
    }

    /**
     * Register custom recurrence intervals for WP cron (like WooCommerce does).
     * Called from Plugin::boot() via `cron_schedules` filter.
     */
    public static function registerRecurrences(array $schedules): array
    {
        $schedules['nhanh_syncer_3min'] = ['interval' => 3 * 60, 'display' => 'Nhanh Syncer 3 Minutes'];
        $schedules['nhanh_syncer_5min'] = ['interval' => 5 * 60, 'display' => 'Nhanh Syncer 5 Minutes'];
        $schedules['nhanh_syncer_15min'] = ['interval' => 15 * 60, 'display' => 'Nhanh Syncer 15 Minutes'];
        $schedules['nhanh_syncer_30min'] = ['interval' => 30 * 60, 'display' => 'Nhanh Syncer 30 Minutes'];
        $schedules['nhanh_syncer_60min'] = ['interval' => 60 * 60, 'display' => 'Nhanh Syncer 60 Minutes'];
        return $schedules;
    }

    /**
     * @return array<string,mixed>
     */
    private function settings(): array
    {
        if (class_exists('Puleeno\\NhanhVn\\Syncer\\Plugin')) {
            $s = \Puleeno\NhanhVn\Syncer\Plugin::get_settings();
            if (is_array($s)) {
                return $s;
            }
        }
        return [];
    }
}