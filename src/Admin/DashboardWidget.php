<?php

namespace Puleeno\NhanhVn\Syncer\Admin;

use Puleeno\NhanhVn\Syncer\Plugin;

class DashboardWidget
{
    public const WIDGET_ID = 'nhanh-syncer-dashboard';
    public const WIDGET_TITLE = 'Nhanh Data 2-Way Syncer — Doanh nghiệp';

    /** @var \Puleeno\NhanhVn\Syncer\Service\SettingsService */
    private $settingsService;

    public function __construct(\Puleeno\NhanhVn\Syncer\Service\SettingsService $settingsService)
    {
        $this->settingsService = $settingsService;
    }

    public function register(): void
    {
        add_action('wp_dashboard_setup', [$this, 'add_widget']);
    }

    public function add_widget(): void
    {
        wp_add_dashboard_widget(
            self::WIDGET_ID,
            self::WIDGET_TITLE,
            [$this, 'render']
        );
    }

    public function render(): void
    {
        $settings = $this->settingsService->all();
        $connected = !empty($settings['is_connected']);
        $businessName = isset($settings['business_name']) && trim((string) $settings['business_name']) !== ''
            ? (string) $settings['business_name']
            : 'Chưa đặt tên';
        $businessId = isset($settings['business_id']) && trim((string) $settings['business_id']) !== ''
            ? (string) $settings['business_id']
            : '—';
        $appId = isset($settings['app_id']) && trim((string) $settings['app_id']) !== ''
            ? $this->maskAppId((string) $settings['app_id'])
            : '—';
        $latency = isset($settings['ping_latency_ms']) ? (int) $settings['ping_latency_ms'] : 0;
        $heartbeat = isset($settings['last_heartbeat']) && $settings['last_heartbeat'] !== ''
            ? (string) $settings['last_heartbeat']
            : 'Chưa có';

        echo '<div class="nhanh-dash-widget">';
        echo '<div class="nhanh-dash-widget-head">';
        echo '<span class="dashicons dashicons-store"></span>';
        echo '<h2>' . esc_html(self::WIDGET_TITLE) . '</h2>';
        echo '</div>';

        echo '<div class="nhanh-dash-grid">';
        echo '<div class="nhanh-dash-kpi">';
        echo '<div class="nhanh-dash-kpi-label">Tên doanh nghiệp</div>';
        echo '<div class="nhanh-dash-kpi-value">' . esc_html($businessName) . '</div>';
        echo '</div>';

        echo '<div class="nhanh-dash-kpi">';
        echo '<div class="nhanh-dash-kpi-label">Business ID</div>';
        echo '<div class="nhanh-dash-kpi-value mono">' . esc_html($businessId) . '</div>';
        echo '</div>';

        echo '<div class="nhanh-dash-kpi">';
        echo '<div class="nhanh-dash-kpi-label">App ID</div>';
        echo '<div class="nhanh-dash-kpi-value mono">' . esc_html($appId) . '</div>';
        echo '</div>';

        echo '<div class="nhanh-dash-kpi">';
        echo '<div class="nhanh-dash-kpi-label">Trạng thái kết nối</div>';
        echo '<div class="nhanh-dash-kpi-value"><span class="nhanh-dash-status ' . ($connected ? 'ok' : 'bad') . '"></span> ' . esc_html($connected ? 'Đã kết nối' : 'Chưa kết nối') . '</div>';
        echo '</div>';

        echo '<div class="nhanh-dash-kpi">';
        echo '<div class="nhanh-dash-kpi-label">Độ trễ API</div>';
        echo '<div class="nhanh-dash-kpi-value">' . esc_html((string) $latency) . ' ms</div>';
        echo '</div>';

        echo '<div class="nhanh-dash-kpi">';
        echo '<div class="nhanh-dash-kpi-label">Lần heartbeat cuối</div>';
        echo '<div class="nhanh-dash-kpi-value mono">' . esc_html($heartbeat) . '</div>';
        echo '</div>';

        echo '</div>';

        echo '<div class="nhanh-dash-actions">';
        if (!$connected) {
            echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=nhanh-syncer-settings')) . '">Kết nối Nhanh.vn</a>';
        } else {
            echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=nhanh-syncer-settings')) . '">Cấu hình API</a>';
        }
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=nhanh-syncer')) . '">Xem tổng quan</a>';
        echo '</div>';

        echo '</div>';
    }

    private function maskAppId(string $appId): string
    {
        $len = strlen($appId);
        if ($len <= 4) {
            return $appId;
        }
        return substr($appId, 0, 4) . str_repeat('*', max(0, $len - 8)) . substr($appId, -4);
    }
}
