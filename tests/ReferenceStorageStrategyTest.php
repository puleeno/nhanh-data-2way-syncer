<?php

namespace Puleeno\NhanhVn\Syncer\Tests;

use PHPUnit\Framework\TestCase;
use Puleeno\NhanhVn\Syncer\Woo\ReferenceStorageStrategy;
use Puleeno\NhanhVn\Syncer\Woo\ImageStorageStrategyInterface;

class ReferenceStorageStrategyTest extends TestCase
{
    private ReferenceStorageStrategy $strategy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->strategy = new ReferenceStorageStrategy();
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
        $this->assertSame('reference', $this->strategy->getName());
    }

    public function testGetDescription(): void
    {
        $this->assertStringContainsString('không tải về', $this->strategy->getDescription());
    }

    public function testProcessImageInvalidUrl(): void
    {
        $result = $this->strategy->processImage('', 123);
        $this->assertSame(0, $result['id']);
        $this->assertSame('invalid_url', $result['status']);

        $result = $this->strategy->processImage('not-a-url', 123);
        $this->assertSame(0, $result['id']);
        $this->assertSame('invalid_url', $result['status']);

        $result = $this->strategy->processImage('ftp://example.com/image.jpg', 123);
        $this->assertSame(0, $result['id']);
        $this->assertSame('invalid_url', $result['status']);
    }

    public function testProcessImageCreatesNewAttachment(): void
    {
        $url = 'https://cdn.nhanh.vn/images/product/abc123.jpg';
        $result = $this->strategy->processImage($url, 456, true);

        $this->assertGreaterThan(0, $result['id']);
        $this->assertSame('imported', $result['status']);
        $this->assertSame($url, $result['url']);

        // Verify attachment was created with correct GUID
        $attachId = $result['id'];
        $this->assertArrayHasKey($attachId, $GLOBALS['__wp_attachments']);
        $attachment = $GLOBALS['__wp_attachments'][$attachId];
        $this->assertSame($url, $attachment->guid);
        $this->assertSame('image/jpeg', $attachment->post_mime_type);
        $this->assertSame(456, $attachment->post_parent);
        $this->assertSame('inherit', $attachment->post_status);
    }

    public function testProcessImageSetsCorrectMimeType(): void
    {
        $testCases = [
            'https://cdn.nhanh.vn/image.jpg'   => 'image/jpeg',
            'https://cdn.nhanh.vn/image.jpeg'  => 'image/jpeg',
            'https://cdn.nhanh.vn/image.png'   => 'image/png',
            'https://cdn.nhanh.vn/image.webp'  => 'image/webp',
            'https://cdn.nhanh.vn/image.gif'   => 'image/gif',
            'https://cdn.nhanh.vn/image'       => 'image/jpeg', // default
        ];

        foreach ($testCases as $url => $expectedMime) {
            $result = $this->strategy->processImage($url, 789);
            $this->assertGreaterThan(0, $result['id']);
            $attachment = $GLOBALS['__wp_attachments'][$result['id']];
            $this->assertSame($expectedMime, $attachment->post_mime_type, "Failed for URL: $url");
        }
    }

    public function testProcessImageStoresOriginalUrlInMeta(): void
    {
        $url = 'https://cdn.nhanh.vn/images/product/xyz789.png';
        $result = $this->strategy->processImage($url, 999);

        $attachId = $result['id'];
        $meta = $GLOBALS['__wp_post_meta'][$attachId];
        $this->assertSame($url, $meta['_nhanh_image_url']);
        $this->assertSame('reference', $meta['_nhanh_storage_mode']);
        // IMPORTANT: _wp_attached_file must NOT be set to the URL, otherwise WordPress
        // prepends uploads baseurl resulting in broken URLs like:
        // https://example.com/wp-content/uploads/https://pos.nvncdn.com/image.jpg
        // WordPress falls back to GUID (which is the URL) when _wp_attached_file is empty.
        $this->assertArrayNotHasKey('_wp_attached_file', $meta);
        // Attachment metadata must be set so WooCommerce can display featured/gallery images.
        // wp_get_attachment_image_src() requires width/height/file in metadata.
        $this->assertArrayHasKey('_wp_attachment_metadata', $meta);
        $metadata = $meta['_wp_attachment_metadata'];
        $this->assertSame('xyz789.png', $metadata['file']);
        $this->assertSame(800, $metadata['width']);
        $this->assertSame(800, $metadata['height']);
        $this->assertArrayHasKey('full', $metadata['sizes']);
        $this->assertSame('xyz789.png', $metadata['sizes']['full']['file']);
        $this->assertSame(800, $metadata['sizes']['full']['width']);
        $this->assertSame(800, $metadata['sizes']['full']['height']);
        $this->assertSame('image/png', $metadata['sizes']['full']['mime-type']);
    }

    public function testProcessImageDeduplicatesByUrl(): void
    {
        $url = 'https://cdn.nhanh.vn/images/product/duplicate.jpg';

        // First call - creates new attachment
        $result1 = $this->strategy->processImage($url, 111);
        $this->assertSame('imported', $result1['status']);

        // Second call - should find existing
        $result2 = $this->strategy->processImage($url, 222);
        $this->assertSame('existing', $result2['status']);
        $this->assertSame($result1['id'], $result2['id']);
    }

    public function testProcessImageWithDifferentUrlsCreatesDifferentAttachments(): void
    {
        $result1 = $this->strategy->processImage('https://cdn.nhanh.vn/img1.jpg', 111);
        $result2 = $this->strategy->processImage('https://cdn.nhanh.vn/img2.jpg', 111);

        $this->assertNotSame($result1['id'], $result2['id']);
        $this->assertSame('imported', $result1['status']);
        $this->assertSame('imported', $result2['status']);
    }

    public function testProcessImageSanitizesTitle(): void
    {
        $url = 'https://cdn.nhanh.vn/images/product/Áo Polo Nam.jpg';
        $result = $this->strategy->processImage($url, 333);

        $attachment = $GLOBALS['__wp_attachments'][$result['id']];
        // Title should be sanitized (no special chars, no extension)
        $this->assertStringNotContainsString('.jpg', $attachment->post_title);
        $this->assertStringNotContainsString('Á', $attachment->post_title); // accented char
    }

    public function testProcessImageFeaturedFlagIgnored(): void
    {
        // Reference strategy doesn't use $isFeatured flag differently
        $result1 = $this->strategy->processImage('https://cdn.nhanh.vn/feat.jpg', 111, true);
        $result2 = $this->strategy->processImage('https://cdn.nhanh.vn/feat.jpg', 111, false);

        // Both should return same attachment (deduplication)
        $this->assertSame($result1['id'], $result2['id']);
    }

    public function testProcessImageFixesLegacyBrokenAttachmentOnDedup(): void
    {
        $url = 'https://pos.nvncdn.com/abc/ps/legacy.jpeg?v=1796126209';
        $result1 = $this->strategy->processImage($url, 111);
        $attachId = $result1['id'];

        $GLOBALS['__wp_post_meta'][$attachId]['_wp_attached_file'] = $url;
        $GLOBALS['__wp_post_meta'][$attachId]['_wp_attachment_metadata'] = [
            'width'  => 800,
            'height' => 800,
            'file'   => $url,
            'sizes'  => [],
        ];
        unset($GLOBALS['__wp_post_meta'][$attachId]['_nhanh_storage_mode']);

        $result2 = $this->strategy->processImage($url, 222);

        $this->assertSame($attachId, $result2['id']);
        $this->assertSame('existing', $result2['status']);
        $this->assertArrayNotHasKey('_wp_attached_file', $GLOBALS['__wp_post_meta'][$attachId]);
        $metadata = $GLOBALS['__wp_post_meta'][$attachId]['_wp_attachment_metadata'];
        $this->assertSame('legacy.jpeg', $metadata['file']);
        $this->assertSame('legacy.jpeg', $metadata['sizes']['full']['file']);
        $this->assertSame('reference', $GLOBALS['__wp_post_meta'][$attachId]['_nhanh_storage_mode']);
    }
}