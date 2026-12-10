<?php

namespace Puleeno\NhanhVn\Syncer\Woo;

class ReferenceStorageStrategy implements ImageStorageStrategyInterface
{
    public function processImage(string $url, int $postId, bool $isFeatured = false): array
    {
        $url = function_exists('esc_url_raw') ? esc_url_raw($url) : $url;

        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return ['id' => 0, 'status' => 'invalid_url', 'url' => $url];
        }

        // Check if attachment already exists with this URL as GUID
        if (function_exists('get_posts')) {
            $existing = get_posts([
                'post_type'      => 'attachment',
                'post_status'    => 'any',
                'meta_key'       => '_nhanh_image_url',
                'meta_value'     => $url,
                'posts_per_page' => 1,
                'fields'         => 'ids',
            ]);

            if (!empty($existing)) {
                $existingId = isset($existing[0]->ID) ? (int) $existing[0]->ID : (int) $existing[0];
                // Fix old attachments: delete _wp_attached_file if it contains a URL
                // This ensures wp_get_attachment_url() falls back to GUID (the Nhanh.vn URL)
                // Setting _wp_attached_file to a full URL causes WordPress to prepend uploads baseurl
                $attachedFile = get_post_meta($existingId, '_wp_attached_file', true);
                if ($attachedFile !== '' && preg_match('#^https?://#i', (string) $attachedFile)) {
                    delete_post_meta($existingId, '_wp_attached_file');
                }
                $metadata = get_post_meta($existingId, '_wp_attachment_metadata', true);
                $metadataNeedsFix = empty($metadata)
                    || !is_array($metadata)
                    || empty($metadata['sizes']['full'])
                    || empty($metadata['file'])
                    || (is_string($metadata['file']) && preg_match('#^https?://#i', $metadata['file']));
                if ($metadataNeedsFix) {
                    $this->setAttachmentMetadata($existingId, $url, $this->getMimeTypeFromUrl($url));
                }
                if (get_post_meta($existingId, '_nhanh_storage_mode', true) !== 'reference') {
                    update_post_meta($existingId, '_nhanh_storage_mode', 'reference');
                }
                return ['id' => $existingId, 'status' => 'existing', 'url' => $url];
            }
        }

        // Determine MIME type from URL extension
        $mimeType = $this->getMimeTypeFromUrl($url);

        // Create attachment post with GUID = URL from Nhanh.vn
        $filename = $this->getFilenameFromUrl($url);

        $sanitizeFileName = function_exists('sanitize_file_name') ? 'sanitize_file_name' : function($s) { return basename($s); };
        $attachmentData = [
            'post_mime_type' => $mimeType,
            'post_title'     => $sanitizeFileName(pathinfo($filename, PATHINFO_FILENAME)),
            'post_content'   => '',
            'post_status'    => 'inherit',
            'post_parent'    => $postId,
            'guid'           => $url, // GUID is the Nhanh.vn URL
        ];

        if (!function_exists('wp_insert_attachment')) {
            if (defined('ABSPATH')) {
                @include_once ABSPATH . 'wp-admin/includes/media.php';
            }
        }

        if (!function_exists('wp_insert_attachment')) {
            return ['id' => 0, 'status' => 'failed', 'url' => $url];
        }

        $attachId = wp_insert_attachment($attachmentData, false, $postId);

        if (is_wp_error($attachId) || !$attachId) {
            return ['id' => 0, 'status' => 'failed', 'url' => $url];
        }

        // IMPORTANT: Do NOT set _wp_attached_file to the URL.
        // WordPress wp_get_attachment_url() prepends uploads baseurl to _wp_attached_file
        // if it doesn't start with baseurl, resulting in broken URLs like:
        // https://example.com/wp-content/uploads/https://pos.nvncdn.com/image.jpg
        // Instead, leave _wp_attached_file empty so WordPress falls back to GUID (our URL).
        // Store the original URL as meta for future lookups
        update_post_meta($attachId, '_nhanh_image_url', $url);
        update_post_meta($attachId, '_nhanh_storage_mode', 'reference');

        $this->setAttachmentMetadata((int) $attachId, $url, $mimeType);

        return ['id' => (int) $attachId, 'status' => 'imported', 'url' => $url];
    }

    public function getName(): string
    {
        return 'reference';
    }

    public function getDescription(): string
    {
        return 'Tạo attachment với GUID là URL ảnh từ Nhanh.vn (không tải về server, tiết kiệm dung lượng)';
    }

    private function getMimeTypeFromUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $ext = $path ? strtolower(pathinfo($path, PATHINFO_EXTENSION)) : '';

        $mimeTypes = [
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
        ];

        return $mimeTypes[$ext] ?? 'image/jpeg';
    }

    private function getFilenameFromUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $filename = $path ? basename($path) : 'image';

        // Ensure we have an extension
        if (pathinfo($filename, PATHINFO_EXTENSION) === '') {
            $filename .= '.jpg';
        }

        return $filename;
    }

    private function setAttachmentMetadata(int $attachId, string $url, string $mimeType = 'image/jpeg'): void
    {
        update_post_meta($attachId, '_wp_attachment_metadata', ReferenceImageSupport::buildMetadata($url, $mimeType));
    }
}