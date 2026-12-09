<?php

namespace Puleeno\NhanhVn\Syncer\Woo;

class LocalStorageStrategy implements ImageStorageStrategyInterface
{
    public function processImage(string $url, int $postId, bool $isFeatured = false): array
    {
        $url = function_exists('esc_url_raw') ? esc_url_raw($url) : $url;

        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return ['id' => 0, 'status' => 'invalid_url', 'url' => $url];
        }

        // Check if attachment already exists with this URL
        if (function_exists('attachment_url_to_postid')) {
            $existing = (int) attachment_url_to_postid($url);
            if ($existing > 0) {
                return ['id' => $existing, 'status' => 'existing', 'url' => $url];
            }
        }

        // Download image
        $imageData = $this->downloadImageWithCurl($url);
        if (!$imageData) {
            return ['id' => 0, 'status' => 'failed', 'url' => $url];
        }

        // Determine file extension and MIME type
        $fileInfo = $this->getImageFileInfo($url, $imageData);
        if (!$fileInfo) {
            return ['id' => 0, 'status' => 'failed', 'url' => $url];
        }

        // Upload to WordPress media library
        $attachId = $this->uploadImageToMediaLibrary($imageData, $fileInfo, $postId);

        if ($attachId > 0) {
            update_post_meta($attachId, '_nhanh_storage_mode', 'local');
            return ['id' => $attachId, 'status' => 'imported', 'url' => $url];
        }

        return ['id' => 0, 'status' => 'failed', 'url' => $url];
    }

    public function getName(): string
    {
        return 'local';
    }

    public function getDescription(): string
    {
        return 'Tải ảnh về server và lưu vào Media Library (tốn dung lượng disk)';
    }

    private function downloadImageWithCurl(string $url): ?string
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; NhanhSyncer/1.0)',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => [
                'Accept: image/webp,image/apng,image/*,*/*;q=0.8',
            ],
        ]);

        $data = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error || $httpCode !== 200 || empty($data)) {
            if (function_exists('error_log')) {
                error_log('[nhanh-syncer] cURL download failed for ' . $url . ': ' . ($error ?: "HTTP $httpCode"));
            }
            return null;
        }

        return $data;
    }

    private function getImageFileInfo(string $url, string $data): ?array
    {
        $path = parse_url($url, PHP_URL_PATH);
        $ext = $path ? strtolower(pathinfo($path, PATHINFO_EXTENSION)) : '';

        $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        if (!in_array($ext, $allowedExts, true)) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = finfo_buffer($finfo, $data);
            finfo_close($finfo);

            $mimeToExt = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
                'image/gif'  => 'gif',
            ];
            $ext = $mimeToExt[$mime] ?? 'jpg';
        }

        $mimeTypes = [
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
        ];

        return [
            'extension' => $ext,
            'mime_type' => $mimeTypes[$ext] ?? 'image/jpeg',
            'filename'  => 'nhanh-' . md5($url) . '.' . $ext,
        ];
    }

    private function uploadImageToMediaLibrary(string $imageData, array $fileInfo, int $postId): int
    {
        if (!function_exists('wp_upload_bits')) {
            if (defined('ABSPATH')) {
                @include_once ABSPATH . 'wp-admin/includes/file.php';
            }
        }
        if (!function_exists('wp_insert_attachment')) {
            if (defined('ABSPATH')) {
                @include_once ABSPATH . 'wp-admin/includes/media.php';
            }
        }
        if (!function_exists('wp_generate_attachment_metadata')) {
            if (defined('ABSPATH')) {
                @include_once ABSPATH . 'wp-admin/includes/image.php';
            }
        }

        if (!function_exists('wp_upload_bits') || !function_exists('wp_insert_attachment')) {
            return 0;
        }

        $upload = wp_upload_bits($fileInfo['filename'], null, $imageData);
        if (!empty($upload['error'])) {
            if (function_exists('error_log')) {
                error_log('[nhanh-syncer] wp_upload_bits failed: ' . $upload['error']);
            }
            return 0;
        }

        $filePath = $upload['file'];

        $attachment = [
            'post_mime_type' => $fileInfo['mime_type'],
            'post_title'     => sanitize_file_name(pathinfo($fileInfo['filename'], PATHINFO_FILENAME)),
            'post_content'   => '',
            'post_status'    => 'inherit',
            'post_parent'    => $postId,
        ];

        $attachId = wp_insert_attachment($attachment, $filePath, $postId);
        if (is_wp_error($attachId) || !$attachId) {
            @unlink($filePath);
            return 0;
        }

        $metadata = wp_generate_attachment_metadata($attachId, $filePath);
        if (!is_wp_error($metadata)) {
            wp_update_attachment_metadata($attachId, $metadata);
        }

        return (int) $attachId;
    }
}