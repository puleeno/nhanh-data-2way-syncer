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
     * Stock value written to WooCommerce.
     *
     * Always the real Nhanh inventory count. An active product with zero stock
     * used to be forced to 1 to stay purchasable; that hid the true stock and is
     * no longer applied. The $status argument is kept only for call compatibility.
     *
     * @param mixed $status Ignored (kept for backward compatibility).
     */
    public function effectiveStockForSync($status = null): int
    {
        return $this->totalForSync();
    }
}
