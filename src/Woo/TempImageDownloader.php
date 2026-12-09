<?php

namespace Puleeno\NhanhVn\Syncer\Woo;

/**
 * Utility for temporarily downloading images from Nhanh.vn for external upload (e.g., Blogger).
 * Downloads to a temp file, allows use, then cleans up.
 */
class TempImageDownloader
{
    /**
     * Download an image to a temporary file.
     *
     * @param string $url Image URL from Nhanh.vn
     * @return array{success:bool, filePath:string|null, mimeType:string|null, error:string|null}
     */
    public static function downloadToTemp(string $url): array
    {
        $url = function_exists('esc_url_raw') ? esc_url_raw($url) : $url;

        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return ['success' => false, 'filePath' => null, 'mimeType' => null, 'error' => 'invalid_url'];
        }

        // Download image with cURL
        $imageData = self::downloadImageWithCurl($url);
        if (!$imageData) {
            return ['success' => false, 'filePath' => null, 'mimeType' => null, 'error' => 'download_failed'];
        }

        // Determine file extension and MIME type
        $fileInfo = self::getImageFileInfo($url, $imageData);
        if (!$fileInfo) {
            return ['success' => false, 'filePath' => null, 'mimeType' => null, 'error' => 'fileinfo_failed'];
        }

        // Create temp file
        $tempDir = sys_get_temp_dir();
        $tempFileName = 'nhanh-blogger-' . md5($url) . '.' . $fileInfo['extension'];
        $tempFilePath = $tempDir . DIRECTORY_SEPARATOR . $tempFileName;

        // Write image data to temp file
        $bytesWritten = file_put_contents($tempFilePath, $imageData);
        if ($bytesWritten === false) {
            return ['success' => false, 'filePath' => null, 'mimeType' => null, 'error' => 'write_failed'];
        }

        return [
            'success' => true,
            'filePath' => $tempFilePath,
            'mimeType' => $fileInfo['mime_type'],
            'error' => null,
        ];
    }

    /**
     * Delete a temporary file.
     *
     * @param string $filePath Path to temp file
     * @return bool True if deleted or didn't exist
     */
    public static function deleteTempFile(string $filePath): bool
    {
        if (file_exists($filePath) && is_file($filePath)) {
            // Only delete if it's in the temp directory (security)
            $tempDir = sys_get_temp_dir();
            $realTempDir = realpath($tempDir);
            $realFilePath = realpath($filePath);
            
            if ($realTempDir && $realFilePath && strpos($realFilePath, $realTempDir) === 0) {
                return @unlink($filePath);
            }
        }
        return true;
    }

    /**
     * Download image, execute callback with temp file, then cleanup.
     * 
     * @param string $url Image URL from Nhanh.vn
     * @param callable $callback Function(tempFilePath, mimeType): mixed
     * @return mixed Result of callback or false on error
     */
    public static function withTempImage(string $url, callable $callback)
    {
        $result = self::downloadToTemp($url);
        
        if (!$result['success']) {
            return false;
        }
        
        $filePath = $result['filePath'];
        $mimeType = $result['mimeType'];
        
        try {
            $callbackResult = $callback($filePath, $mimeType);
            return $callbackResult;
        } finally {
            self::deleteTempFile($filePath);
        }
    }

    /**
     * Download image using cURL with proper headers and timeout
     */
    private static function downloadImageWithCurl(string $url): ?string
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
                error_log('[nhanh-syncer] TempImageDownloader cURL download failed for ' . $url . ': ' . ($error ?: "HTTP $httpCode"));
            }
            return null;
        }

        return $data;
    }

    /**
     * Get file extension and MIME type from URL and content
     */
    private static function getImageFileInfo(string $url, string $data): ?array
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
        ];
    }
}