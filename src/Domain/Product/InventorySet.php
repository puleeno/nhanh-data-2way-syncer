<?php

namespace Puleeno\NhanhVn\Syncer\Domain\Product;

class InventorySet
{
    /** @var float|null */
    public $remain = null;
    /** @var float|null */
    public $available = null;
    /** @var float|null */
    public $shipping = null;
    /** @var float|null */
    public $damaged = null;
    /** @var float|null */
    public $holding = null;
    /** @var float|null */
    public $transfering = null;
    /** @var array<string,mixed> */
    public $warranty = [];
    /** @var array<int,DepotStock> */
    public $depots = [];

    public function totalForSync(): int
    {
        if ($this->available !== null) return (int) $this->available;
        if ($this->remain !== null) return (int) $this->remain;
        return 0;
    }

    /**
     * Effective stock used for sync.
     *
     * When the source product is active (Nhanh status = 1) but has zero stock,
     * force the quantity to 1 so the product stays purchasable (in stock) in Woo.
     *
     * @param mixed $status Nhanh product status
     */
    public function effectiveStockForSync($status): int
    {
        $qty = $this->totalForSync();
        if ($qty === 0 && $this->isActiveStatus($status)) {
            return 1;
        }
        return $qty;
    }

    /**
     * @param mixed $status
     */
    private function isActiveStatus($status): bool
    {
        if (is_bool($status)) return $status;
        if (is_numeric($status)) return (int) $status === 1;
        return false;
    }
}
