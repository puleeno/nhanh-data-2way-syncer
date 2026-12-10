<?php

namespace Puleeno\NhanhVn\Syncer\Tests;

use PHPUnit\Framework\TestCase;
use Puleeno\NhanhVn\Syncer\Woo\ReferenceImageSupport;

class ReferenceImageSupportTest extends TestCase
{
    private string $url = 'https://pos.nvncdn.com/2af0af-230578/ps/20261201_68JP6c4ZoI.jpeg?v=1796126209';
    private int $attachId = 4242;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__wp_attachments'] = [];
        $GLOBALS['__wp_post_meta'] = [];
        $GLOBALS['__wp_filters'] = [];

        $attachment = new \stdClass();
        $attachment->ID = $this->attachId;
        $attachment->guid = $this->url;
        $attachment->post_mime_type = 'image/jpeg';
        $GLOBALS['__wp_attachments'][$this->attachId] = $attachment;

        $GLOBALS['__wp_post_meta'][$this->attachId] = [
            '_nhanh_image_url'           => $this->url,
            '_nhanh_storage_mode'        => 'reference',
            '_wp_attached_file'          => $this->url,
            '_wp_attachment_metadata'    => [
                'width'  => 800,
                'height' => 800,
                'file'   => $this->url,
                'sizes'  => [],
            ],
        ];
    }

    public function testRegisterHooksAllReferenceFilters(): void
    {
        ReferenceImageSupport::register();

        foreach ([
            'wp_get_attachment_url',
            'image_downsize',
            'wp_get_attachment_image_src',
            'wp_get_attachment_metadata',
            'wp_calculate_image_srcset',
            'rest_prepare_attachment',
        ] as $hook) {
            $this->assertArrayHasKey($hook, $GLOBALS['__wp_filters'], $hook);
            $this->assertNotEmpty($GLOBALS['__wp_filters'][$hook], $hook);
        }
    }

    public function testGetExternalUrlPrefersNhanhImageUrlMeta(): void
    {
        $this->assertSame($this->url, ReferenceImageSupport::getExternalUrl($this->attachId));
        $this->assertTrue(ReferenceImageSupport::isReferenceAttachment($this->attachId));
    }

    public function testGetExternalUrlFallsBackToGuidForReferenceMode(): void
    {
        unset($GLOBALS['__wp_post_meta'][$this->attachId]['_nhanh_image_url']);

        $this->assertSame($this->url, ReferenceImageSupport::getExternalUrl($this->attachId));
    }

    public function testGetExternalUrlReturnsNullForLocalAttachment(): void
    {
        $localId = 7777;
        $attachment = new \stdClass();
        $attachment->ID = $localId;
        $attachment->guid = 'http://example.com/wp-content/uploads/local.jpg';
        $GLOBALS['__wp_attachments'][$localId] = $attachment;
        $GLOBALS['__wp_post_meta'][$localId] = ['_nhanh_storage_mode' => 'local'];

        $this->assertNull(ReferenceImageSupport::getExternalUrl($localId));
        $this->assertFalse(ReferenceImageSupport::isReferenceAttachment($localId));
    }

    public function testFilterAttachmentUrlReturnsExternalUrlDespiteBrokenAttachedFile(): void
    {
        $broken = 'https://nghesachxua.vn/wp-content/uploads/' . $this->url;

        $this->assertSame($this->url, ReferenceImageSupport::filterAttachmentUrl($broken, $this->attachId));
    }

    public function testFilterAttachmentUrlLeavesLocalUrlUnchanged(): void
    {
        $localUrl = 'http://example.com/wp-content/uploads/local.jpg';

        $this->assertSame($localUrl, ReferenceImageSupport::filterAttachmentUrl($localUrl, 7777));
    }

    public function testFilterImageDownsizeReturnsExternalUrl(): void
    {
        $result = ReferenceImageSupport::filterImageDownsize(false, $this->attachId, 'woocommerce_thumbnail');

        $this->assertSame([$this->url, 800, 800, false], $result);
    }

    public function testFilterGetAttachmentImageSrcReturnsExternalUrlForAnySize(): void
    {
        $result = ReferenceImageSupport::filterGetAttachmentImageSrc(false, $this->attachId, 'shop_catalog', false);

        $this->assertSame([$this->url, 800, 800, false], $result);
    }

    public function testFilterGetAttachmentImageSrcLeavesIconAlone(): void
    {
        $this->assertFalse(ReferenceImageSupport::filterGetAttachmentImageSrc(false, $this->attachId, 'thumbnail', true));
    }

    public function testFilterAttachmentMetadataFixesLegacyMetadata(): void
    {
        $data = ReferenceImageSupport::filterAttachmentMetadata(
            $GLOBALS['__wp_post_meta'][$this->attachId]['_wp_attachment_metadata'],
            $this->attachId
        );

        $this->assertSame('20261201_68JP6c4ZoI.jpeg', $data['file']);
        $this->assertSame('20261201_68JP6c4ZoI.jpeg', $data['sizes']['full']['file']);
        $this->assertSame(800, $data['sizes']['full']['width']);
        $this->assertSame('image/jpeg', $data['sizes']['full']['mime-type']);
    }

    public function testFilterCalculateImageSrcsetSuppressesBrokenSrcsetForReference(): void
    {
        $sources = [800 => ['url' => 'http://example.com/broken.jpg', 'descriptor' => 'w', 'value' => 800]];

        $this->assertSame([], ReferenceImageSupport::filterCalculateImageSrcset($sources, [800, 800], $this->url, [], $this->attachId));
    }

    public function testBuildMetadataUsesBasenameAndFullSize(): void
    {
        $metadata = ReferenceImageSupport::buildMetadata($this->url, 'image/jpeg');

        $this->assertSame('20261201_68JP6c4ZoI.jpeg', $metadata['file']);
        $this->assertSame('20261201_68JP6c4ZoI.jpeg', $metadata['sizes']['full']['file']);
        $this->assertSame(800, $metadata['width']);
        $this->assertSame(800, $metadata['height']);
    }

    public function testFilterRestPrepareAttachmentFixesSourceAndSizesUrls(): void
    {
        $response = new FakeRestResponse([
            'source_url'     => 'https://nghesachxua.vn/wp-content/uploads/' . $this->url,
            'media_details'  => [
                'sizes' => [
                    'thumbnail' => ['source_url' => 'http://example.com/wp-content/uploads/thumb.jpg', 'width' => 150],
                ],
            ],
        ]);

        $post = $GLOBALS['__wp_attachments'][$this->attachId];
        $result = ReferenceImageSupport::filterRestPrepareAttachment($response, $post, null);
        $data = $result->get_data();

        $this->assertSame($this->url, $data['source_url']);
        $this->assertSame($this->url, $data['media_details']['sizes']['thumbnail']['source_url']);
        $this->assertSame($this->url, $data['media_details']['sizes']['full']['source_url']);
    }
}

class FakeRestResponse
{
    private array $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function get_data()
    {
        return $this->data;
    }

    public function set_data($data)
    {
        $this->data = $data;
    }
}
