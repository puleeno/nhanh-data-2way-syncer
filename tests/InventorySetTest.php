<?php

namespace Puleeno\NhanhVn\Syncer\Tests;

use PHPUnit\Framework\TestCase;
use Puleeno\NhanhVn\Syncer\Domain\Product\InventorySet;

class InventorySetTest extends TestCase
{
    public function testTotalForSyncPrefersAvailableThenRemain(): void
    {
        $inv = new InventorySet();
        $inv->available = 5.0;
        $inv->remain = 9.0;
        $this->assertSame(5, $inv->totalForSync());

        $inv2 = new InventorySet();
        $inv2->remain = 7.0;
        $this->assertSame(7, $inv2->totalForSync());
    }

    public function testEffectiveStockKeepsRealZeroForActiveProduct(): void
    {
        $inv = new InventorySet();
        $inv->available = 0.0;

        $this->assertSame(0, $inv->totalForSync());
        $this->assertSame(0, $inv->effectiveStockForSync(1));
        $this->assertSame(0, $inv->effectiveStockForSync('1'));
        $this->assertSame(0, $inv->effectiveStockForSync(true));
    }

    public function testEffectiveStockKeepsRealZeroForInactiveProduct(): void
    {
        $inv = new InventorySet();
        $inv->available = 0.0;

        $this->assertSame(0, $inv->effectiveStockForSync(0));
        $this->assertSame(0, $inv->effectiveStockForSync('0'));
        $this->assertSame(0, $inv->effectiveStockForSync(null));
        $this->assertSame(0, $inv->effectiveStockForSync(false));
    }

    public function testEffectiveStockKeepsPositiveQuantity(): void
    {
        $inv = new InventorySet();
        $inv->remain = 3.0;

        $this->assertSame(3, $inv->effectiveStockForSync(1));
        $this->assertSame(3, $inv->effectiveStockForSync(0));
    }
}