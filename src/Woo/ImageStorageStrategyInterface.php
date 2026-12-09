<?php

namespace Puleeno\NhanhVn\Syncer\Woo;

interface ImageStorageStrategyInterface
{
    /**
     * Process an image URL and return attachment ID.
     *
     * @param string $url       Image URL from Nhanh.vn
     * @param int    $postId    Product/variation post ID to attach to
     * @param bool   $isFeatured Whether this is the featured image (first image)
     *
     * @return array{id:int, status:string, url:string} Attachment ID and status
     */
    public function processImage(string $url, int $postId, bool $isFeatured = false): array;

    /**
     * Get the name of this storage strategy.
     */
    public function getName(): string;

    /**
     * Get the description of this storage strategy.
     */
    public function getDescription(): string;
}