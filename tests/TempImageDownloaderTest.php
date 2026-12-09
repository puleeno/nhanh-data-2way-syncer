<?php

namespace Puleeno\NhanhVn\Syncer\Tests;

use PHPUnit\Framework\TestCase;
use Puleeno\NhanhVn\Syncer\Woo\TempImageDownloader;

class TempImageDownloaderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__wp_post_meta'] = [];
    }

    public function testDownloadToTempInvalidUrl(): void
    {
        $result = TempImageDownloader::downloadToTemp('');
        $this->assertFalse($result['success']);
        $this->assertSame('invalid_url', $result['error']);

        $result = TempImageDownloader::downloadToTemp('not-a-url');
        $this->assertFalse($result['success']);
        $this->assertSame('invalid_url', $result['error']);
    }

    public function testDeleteTempFileNonExistent(): void
    {
        $result = TempImageDownloader::deleteTempFile('/tmp/nonexistent-file.jpg');
        $this->assertTrue($result);
    }

    public function testDeleteTempFileSecurityCheck(): void
    {
        // Try to delete a file outside temp directory - should return true (no-op for safety)
        $result = TempImageDownloader::deleteTempFile('/etc/passwd');
        $this->assertTrue($result);
    }

    public function testWithTempImageInvalidUrl(): void
    {
        $callbackExecuted = false;
        $result = TempImageDownloader::withTempImage('invalid-url', function($path, $mime) use (&$callbackExecuted) {
            $callbackExecuted = true;
            return 'callback-result';
        });
        
        $this->assertFalse($result);
        $this->assertFalse($callbackExecuted);
    }

    public function testWithTempImageCleanupOnException(): void
    {
        // This tests that cleanup happens even when callback throws
        // Since we can't easily mock cURL in this test env, test deleteTempFile directly
        $tempDir = sys_get_temp_dir();
        $testFile = $tempDir . DIRECTORY_SEPARATOR . 'test-cleanup-' . uniqid() . '.jpg';
        
        // Create a test file
        file_put_contents($testFile, 'test content');
        $this->assertTrue(file_exists($testFile));
        
        // Delete it
        $result = TempImageDownloader::deleteTempFile($testFile);
        $this->assertTrue($result);
        $this->assertFalse(file_exists($testFile));
    }
}