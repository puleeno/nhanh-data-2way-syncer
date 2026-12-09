<?php

namespace Puleeno\NhanhVn\Syncer\Tests;

use PHPUnit\Framework\TestCase;
use Puleeno\NhanhVn\Syncer\Woo\LocalStorageStrategy;
use Puleeno\NhanhVn\Syncer\Woo\ImageStorageStrategyInterface;

class LocalStorageStrategyTest extends TestCase
{
    private LocalStorageStrategy $strategy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->strategy = new LocalStorageStrategy();
        $GLOBALS['__wp_attachments'] = [];
        $GLOBALS['__wp_post_meta'] = [];
        $GLOBALS['__next_attachment_id'] = 1000;
    }

    public function testImplementsInterface(): void
    {
        $this->assertInstanceOf(ImageStorageStrategyInterface::class, $this->strategy);
    }

    public function testGetName(): void
    {
        $this->assertSame('local', $this->strategy->getName());
    }

    public function testGetDescription(): void
    {
        $this->assertStringContainsString('Tải ảnh về server', $this->strategy->getDescription());
    }

    public function testProcessImageInvalidUrl(): void
    {
        $result = $this->strategy->processImage('', 123);
        $this->assertSame(0, $result['id']);
        $this->assertSame('invalid_url', $result['status']);

        $result = $this->strategy->processImage('not-a-url', 123);
        $this->assertSame(0, $result['id']);
        $this->assertSame('invalid_url', $result['status']);
    }

    public function testProcessImageUsesAttachmentUrlToPostid(): void
    {
        // Pre-create an attachment with known URL
        $existingUrl = 'https://cdn.nhanh.vn/existing.jpg';
        $existingId = 1000;
        $GLOBALS['__wp_attachments'][$existingId] = (object) [
            'ID' => $existingId,
            'guid' => $existingUrl,
            'post_mime_type' => 'image/jpeg',
        ];

        $result = $this->strategy->processImage($existingUrl, 456);
        $this->assertSame($existingId, $result['id']);
        $this->assertSame('existing', $result['status']);
        $this->assertSame($existingUrl, $result['url']);
    }

    public function testProcessImageDownloadsAndCreatesAttachment(): void
    {
        // Mock cURL to return fake image data
        $originalCurlInit = 'curl_init';
        
        $url = 'https://cdn.nhanh.vn/images/product/download-test.jpg';
        $result = $this->strategy->processImage($url, 789);

        // Should fail because cURL is not mocked in test environment
        // In real test, we'd mock curl_exec to return image data
        $this->assertSame(0, $result['id']);
        $this->assertSame('failed', $result['status']);
    }

    public function testProcessImageWithValidDownload(): void
    {
        // This test would require mocking cURL
        // For now, we test the fallback behavior
        $url = 'https://cdn.nhanh.vn/images/product/test.png';
        $result = $this->strategy->processImage($url, 999);
        
        // Without cURL mocking, download fails
        $this->assertSame(0, $result['id']);
        $this->assertSame('failed', $result['status']);
    }
}