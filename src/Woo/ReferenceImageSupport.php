<?php

namespace Puleeno\NhanhVn\Syncer\Woo;

class ReferenceImageSupport
{
    public static function register(): void
    {
        add_filter('wp_get_attachment_url', [self::class, 'filterAttachmentUrl'], 10, 2);
        add_filter('image_downsize', [self::class, 'filterImageDownsize'], 10, 3);
        add_filter('wp_get_attachment_image_src', [self::class, 'filterGetAttachmentImageSrc'], 10, 4);
        add_filter('wp_get_attachment_metadata', [self::class, 'filterAttachmentMetadata'], 10, 2);
        add_filter('wp_calculate_image_srcset', [self::class, 'filterCalculateImageSrcset'], 10, 5);
        add_filter('rest_prepare_attachment', [self::class, 'filterRestPrepareAttachment'], 10, 3);
    }

    public static function getExternalUrl(int $attachmentId): ?string
    {
        if ($attachmentId <= 0 || !function_exists('get_post_meta')) {
            return null;
        }

        $url = get_post_meta($attachmentId, '_nhanh_image_url', true);
        if (is_string($url) && preg_match('#^https?://#i', $url)) {
            return $url;
        }

        $mode = get_post_meta($attachmentId, '_nhanh_storage_mode', true);
        if ($mode !== 'reference') {
            return null;
        }

        if (function_exists('get_post')) {
            $post = get_post($attachmentId);
            if ($post && isset($post->guid) && is_string($post->guid) && preg_match('#^https?://#i', $post->guid)) {
                return $post->guid;
            }
        }

        $metadata = get_post_meta($attachmentId, '_wp_attachment_metadata', true);
        if (is_array($metadata) && !empty($metadata['file']) && is_string($metadata['file']) && preg_match('#^https?://#i', $metadata['file'])) {
            return $metadata['file'];
        }

        return null;
    }

    public static function isReferenceAttachment(int $attachmentId): bool
    {
        return self::getExternalUrl($attachmentId) !== null;
    }

    public static function getDimensions(int $attachmentId): array
    {
        $width = 800;
        $height = 800;

        if (function_exists('get_post_meta')) {
            $metadata = get_post_meta($attachmentId, '_wp_attachment_metadata', true);
            if (is_array($metadata)) {
                if (!empty($metadata['width']) && (int) $metadata['width'] > 0) {
                    $width = (int) $metadata['width'];
                }
                if (!empty($metadata['height']) && (int) $metadata['height'] > 0) {
                    $height = (int) $metadata['height'];
                }
            }
        }

        return [$width, $height];
    }

    public static function basenameFromUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $filename = $path ? basename($path) : 'image.jpg';

        if ($filename === '' || $filename === '.') {
            $filename = 'image.jpg';
        }

        if (pathinfo($filename, PATHINFO_EXTENSION) === '') {
            $filename .= '.jpg';
        }

        return $filename;
    }

    public static function mimeTypeFromUrl(string $url): string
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

    public static function buildMetadata(string $url, ?string $mimeType = null): array
    {
        $mimeType = $mimeType ?: self::mimeTypeFromUrl($url);
        $basename = self::basenameFromUrl($url);

        return [
            'width'    => 800,
            'height'   => 800,
            'file'     => $basename,
            'sizes'    => [
                'full' => [
                    'file'      => $basename,
                    'width'     => 800,
                    'height'    => 800,
                    'mime-type' => $mimeType,
                ],
            ],
            'image_meta' => [
                'aperture'          => 0,
                'credit'            => '',
                'camera'            => '',
                'caption'           => '',
                'created_timestamp' => 0,
                'copyright'         => '',
                'focal_length'      => 0,
                'iso'               => 0,
                'shutter_speed'     => 0,
                'title'             => '',
                'orientation'       => 0,
            ],
        ];
    }

    public static function filterAttachmentUrl($url, $attachmentId)
    {
        $externalUrl = self::getExternalUrl((int) $attachmentId);

        return $externalUrl !== null ? $externalUrl : $url;
    }

    public static function filterImageDownsize($out, $attachmentId, $size)
    {
        if ($out) {
            return $out;
        }

        $externalUrl = self::getExternalUrl((int) $attachmentId);
        if ($externalUrl === null) {
            return $out;
        }

        [$width, $height] = self::getDimensions((int) $attachmentId);

        return [$externalUrl, $width, $height, false];
    }

    public static function filterGetAttachmentImageSrc($image, $attachmentId, $size, $icon)
    {
        if ($icon) {
            return $image;
        }

        $externalUrl = self::getExternalUrl((int) $attachmentId);
        if ($externalUrl === null) {
            return $image;
        }

        [$width, $height] = self::getDimensions((int) $attachmentId);

        return [$externalUrl, $width, $height, false];
    }

    public static function filterAttachmentMetadata($data, $attachmentId)
    {
        if (!is_array($data)) {
            return $data;
        }

        $externalUrl = self::getExternalUrl((int) $attachmentId);
        if ($externalUrl === null) {
            return $data;
        }

        $basename = self::basenameFromUrl($externalUrl);

        if (empty($data['file']) || (is_string($data['file']) && preg_match('#^https?://#i', $data['file']))) {
            $data['file'] = $basename;
        }

        if (empty($data['width']) || (int) $data['width'] < 1) {
            $data['width'] = 800;
        }
        if (empty($data['height']) || (int) $data['height'] < 1) {
            $data['height'] = 800;
        }

        if (!isset($data['sizes']) || !is_array($data['sizes'])) {
            $data['sizes'] = [];
        }

        if (empty($data['sizes']['full']) || !is_array($data['sizes']['full'])) {
            $data['sizes']['full'] = [
                'file'      => $basename,
                'width'     => (int) $data['width'],
                'height'    => (int) $data['height'],
                'mime-type' => self::mimeTypeFromUrl($externalUrl),
            ];
        } elseif (empty($data['sizes']['full']['file']) || preg_match('#^https?://#i', (string) $data['sizes']['full']['file'])) {
            $data['sizes']['full']['file'] = $basename;
        }

        return $data;
    }

    public static function filterCalculateImageSrcset($sources, $sizeArray, $imageSrc, $imageMeta, $attachmentId)
    {
        if (self::isReferenceAttachment((int) $attachmentId)) {
            return [];
        }

        return $sources;
    }

    public static function filterRestPrepareAttachment($response, $post, $request)
    {
        if (!is_object($response) || !method_exists($response, 'get_data') || !method_exists($response, 'set_data')) {
            return $response;
        }

        $attachmentId = 0;
        if (is_object($post) && isset($post->ID)) {
            $attachmentId = (int) $post->ID;
        } elseif (is_numeric($post)) {
            $attachmentId = (int) $post;
        }

        $externalUrl = self::getExternalUrl($attachmentId);
        if ($externalUrl === null) {
            return $response;
        }

        $data = $response->get_data();
        if (!is_array($data)) {
            return $response;
        }

        $data['source_url'] = $externalUrl;

        if (isset($data['media_details']['sizes']) && is_array($data['media_details']['sizes'])) {
            foreach ($data['media_details']['sizes'] as $sizeName => $sizeData) {
                if (is_array($sizeData)) {
                    $data['media_details']['sizes'][$sizeName]['source_url'] = $externalUrl;
                }
            }
            if (!isset($data['media_details']['sizes']['full']) || !is_array($data['media_details']['sizes']['full'])) {
                [$width, $height] = self::getDimensions($attachmentId);
                $data['media_details']['sizes']['full'] = [
                    'file'       => self::basenameFromUrl($externalUrl),
                    'width'      => $width,
                    'height'     => $height,
                    'mime-type'  => self::mimeTypeFromUrl($externalUrl),
                    'source_url' => $externalUrl,
                ];
            }
        }

        $response->set_data($data);

        return $response;
    }
}
