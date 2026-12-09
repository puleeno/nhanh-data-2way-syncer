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
                if ($attachedFile !== '' && preg_match('#^https?://#i', $attachedFile)) {
                    delete_post_meta($existingId, '_wp_attached_file');
                }
                // Ensure metadata exists for WooCommerce display (fix old attachments)
                $metadata = get_post_meta($existingId, '_wp_attachment_metadata', true);
                if (empty($metadata)) {
                    $this->setAttachmentMetadata($existingId, $url);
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

        // Set attachment metadata so WooCommerce can display the image as featured/gallery.
        // wp_get_attachment_image_src() requires width/height/file in metadata.
        // Without this, WooCommerce shows placeholder image even though attachment exists.
        $this->setAttachmentMetadata((int) $attachId, $url);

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

    /**
     * Set attachment metadata so WooCommerce can display external images.
     *
     * wp_get_attachment_image_src() requires 'file', 'width', 'height' in metadata.
     * For external URLs, we set file=URL and use default dimensions (800x800).
     * The actual dimensions don't matter for display - WooCommerce uses the URL directly
     * when sizes are not generated (external file).
     */
    private function setAttachmentMetadata(int $attachId, string $url): void
    {
        $metadata = [
            'width'    => 800,
            'height'   => 800,
            'file'     => $url, // External URL - WordPress will use this for src
            'sizes'    => [],
            'image_meta' => [
                'aperture'      => 0,
                'credit'        => '',
                'camera'        => '',
                'caption'       => '',
                'created_timestamp' => 0,
                'copyright'     => '',
                'focal_length'  => 0,
                'iso'           => 0,
                'shutter_speed' => 0,
                'title'         => '',
                'orientation'   => 0,
            ],
        ];
        update_post_meta($attachId, '_wp_attachment_metadata', $metadata);
    }
}