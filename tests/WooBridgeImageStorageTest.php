<?php

namespace Puleeno\NhanhVn\Syncer\Tests;

use PHPUnit\Framework\TestCase;
use Puleeno\NhanhVn\Syncer\Woo\WooBridge;
use Puleeno\NhanhVn\Syncer\Woo\ReferenceStorageStrategy;
use Puleeno\NhanhVn\Syncer\Woo\LocalStorageStrategy;
use Puleeno\NhanhVn\Syncer\Woo\ImageStorageStrategyInterface;

class WooBridgeImageStorageTest extends TestCase
{
    private WooBridge $bridge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bridge = new WooBridge();
        $GLOBALS['__wp_options'] = [];
        $GLOBALS['__wc_products'] = [];
        $GLOBALS['__next_wc_product_id'] = 1000;
        $GLOBALS['__wp_terms'] = [];
        $GLOBALS['__next_term_id'] = 100;
        $GLOBALS['__wp_attachments'] = [];
        $GLOBALS['__wp_post_meta'] = [];
        $GLOBALS['__next_attachment_id'] = 1000;
    }

    public function testDefaultStrategyIsReference(): void
    {
        $strategy = $this->bridge->getImageStorageStrategy();
        $this->assertInstanceOf(ReferenceStorageStrategy::class, $strategy);
        $this->assertSame('reference', $strategy->getName());
    }

    public function testSetSettingsChangesStrategy(): void
    {
        $this->bridge->setSettings(['image_storage_mode' => 'local']);
        $strategy = $this->bridge->getImageStorageStrategy();
        $this->assertInstanceOf(LocalStorageStrategy::class, $strategy);
        $this->assertSame('local', $strategy->getName());

        $this->bridge->setSettings(['image_storage_mode' => 'reference']);
        $strategy = $this->bridge->getImageStorageStrategy();
        $this->assertInstanceOf(ReferenceStorageStrategy::class, $strategy);
    }

    public function testSetSettingsWithInvalidModeDefaultsToReference(): void
    {
        $this->bridge->setSettings(['image_storage_mode' => 'invalid']);
        $strategy = $this->bridge->getImageStorageStrategy();
        $this->assertInstanceOf(ReferenceStorageStrategy::class, $strategy);
    }

    public function testSetCustomStrategy(): void
    {
        $customStrategy = new class implements ImageStorageStrategyInterface {
            public function processImage(string $url, int $postId, bool $isFeatured = false): array
            {
                return ['id' => 9999, 'status' => 'custom', 'url' => $url];
            }
            public function getName(): string { return 'custom'; }
            public function getDescription(): string { return 'Custom test strategy'; }
        };

        $this->bridge->setImageStorageStrategy($customStrategy);
        $strategy = $this->bridge->getImageStorageStrategy();
        $this->assertSame($customStrategy, $strategy);
        $this->assertSame('custom', $strategy->getName());
    }

    public function testUpsertProductWithReferenceStrategyCreatesAttachments(): void
    {
        $this->bridge->setSettings([
            'import_images' => 1,
            'image_storage_mode' => 'reference',
        ]);

        $productId = $this->bridge->upsertProduct([
            'sku' => 'SKU-IMG-001',
            'name' => 'Product with Images',
            'price' => 100000,
            'stock' => 10,
            'images' => [
                'https://cdn.nhanh.vn/img1.jpg',
                'https://cdn.nhanh.vn/img2.png',
            ],
        ]);

        $this->assertGreaterThan(0, $productId);

        $product = \wc_get_product($productId);
        $imageId = $product->get_image_id();
        $this->assertGreaterThan(0, $imageId);

        // Verify attachment was created with GUID = URL
        $attachment = $GLOBALS['__wp_attachments'][$imageId];
        $this->assertSame('https://cdn.nhanh.vn/img1.jpg', $attachment->guid);
        $this->assertSame('reference', $GLOBALS['__wp_post_meta'][$imageId]['_nhanh_storage_mode']);
    }

    public function testUpsertProductWithoutImagesWorks(): void
    {
        $this->bridge->setSettings(['image_storage_mode' => 'reference']);

        $productId = $this->bridge->upsertProduct([
            'sku' => 'SKU-NO-IMG',
            'name' => 'Product without Images',
            'price' => 50000,
            'stock' => 5,
        ]);

        $this->assertGreaterThan(0, $productId);
    }

    public function testUpsertVariationWithImage(): void
    {
        $this->bridge->setSettings(['image_storage_mode' => 'reference']);

        // Create parent product first
        $parentId = $this->bridge->upsertProduct([
            'sku' => 'VAR-PARENT',
            'name' => 'Variable Product',
            'price' => 100000,
            'stock' => 10,
        ]);

        // Add variation with image
        $variationId = $this->bridge->upsertVariation($parentId, [
            'sku' => 'VAR-PARENT-RED',
            'name' => 'Red Variant',
            'price' => 120000,
            'stock' => 5,
            'image' => 'https://cdn.nhanh.vn/variation/red.jpg',
        ]);

        $this->assertGreaterThan(0, $variationId);

        $variation = \wc_get_product($variationId);
        $this->assertGreaterThan(0, $variation->get_image_id());

        // Verify variation image attachment has GUID = URL
        $attachment = $GLOBALS['__wp_attachments'][$variation->get_image_id()];
        $this->assertSame('https://cdn.nhanh.vn/variation/red.jpg', $attachment->guid);
    }

    public function testReferenceStrategyDeduplicationAcrossProducts(): void
    {
        $this->bridge->setSettings([
            'import_images' => 1,
            'image_storage_mode' => 'reference',
        ]);

        $sharedUrl = 'https://cdn.nhanh.vn/shared/image.jpg';

        // Create first product with image
        $id1 = $this->bridge->upsertProduct([
            'sku' => 'SKU-1',
            'name' => 'Product 1',
            'price' => 100000,
            'stock' => 10,
            'images' => [$sharedUrl],
        ]);

        // Create second product with same image
        $id2 = $this->bridge->upsertProduct([
            'sku' => 'SKU-2',
            'name' => 'Product 2',
            'price' => 200000,
            'stock' => 5,
            'images' => [$sharedUrl],
        ]);

        $product1 = \wc_get_product($id1);
        $product2 = \wc_get_product($id2);

        // Both should reference the same attachment ID
        $this->assertSame($product1->get_image_id(), $product2->get_image_id());
    }

    public function testGetLastImageStatsReturnsStats(): void
    {
        $this->bridge->setSettings([
            'import_images' => 1,
            'image_storage_mode' => 'reference',
        ]);

        $this->bridge->upsertProduct([
            'sku' => 'SKU-STATS',
            'name' => 'Stats Test',
            'price' => 100000,
            'stock' => 10,
            'images' => ['https://cdn.nhanh.vn/img1.jpg', 'https://cdn.nhanh.vn/img2.jpg'],
        ]);

        $stats = $this->bridge->getLastImageStats();
        $this->assertIsArray($stats);
        $this->assertSame(2, $stats['provided']);
        $this->assertSame(2, $stats['imported']);
        $this->assertSame(0, $stats['existing']);
        $this->assertSame(0, $stats['failed']);
        $this->assertCount(2, $stats['items']);
    }

    public function testHasThumbnailReturnsTrueWhenImageSet(): void
    {
        $this->bridge->setSettings(['image_storage_mode' => 'reference']);

        $productId = $this->bridge->upsertProduct([
            'sku' => 'SKU-THUMB',
            'name' => 'Thumbnail Test',
            'price' => 100000,
            'stock' => 10,
            'images' => ['https://cdn.nhanh.vn/thumb.jpg'],
        ]);

        $this->assertTrue($this->bridge->hasThumbnail($productId));
        $this->assertFalse($this->bridge->hasThumbnail(0));
        $this->assertFalse($this->bridge->hasThumbnail(999999)); // non-existent
    }

    public function testMultipleImagesSetsGallery(): void
    {
        $this->bridge->setSettings([
            'import_images' => 1,
            'image_storage_mode' => 'reference',
        ]);

        $productId = $this->bridge->upsertProduct([
            'sku' => 'SKU-GALLERY',
            'name' => 'Gallery Test',
            'price' => 100000,
            'stock' => 10,
            'images' => [
                'https://cdn.nhanh.vn/img1.jpg',
                'https://cdn.nhanh.vn/img2.jpg',
                'https://cdn.nhanh.vn/img3.jpg',
            ],
        ]);

        $product = \wc_get_product($productId);
        $gallery = $product->get_gallery_image_ids();
        
        $this->assertCount(2, $gallery); // 3 images total, 1 featured + 2 gallery
        $featuredId = $product->get_image_id();
        $this->assertNotContains($featuredId, $gallery);
    }
}