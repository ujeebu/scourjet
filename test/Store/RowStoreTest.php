<?php
namespace App\Test\Store;

use App\Lib\Harvester\Row;
use App\Lib\Harvester\Store\RowStore;
use App\Test\Support\StoreTestCase;

class RowStoreTest extends StoreTestCase
{
    private function row(string $name, string $dedup, string $status = 'new'): Row
    {
        return new Row(data: ['name' => $name], score: 1.0, status: $status, dedupKey: $dedup);
    }

    public function test_inserts_new_row_then_dedups_on_same_key(): void
    {
        $store = new RowStore('dentists');
        $this->assertSame('inserted', $store->upsert($this->row('A', 'phone:+15125'), 1));
        $this->assertSame('duplicate', $store->upsert($this->row('A (dup)', 'phone:+15125'), 1));
        $this->assertSame(1, $store->countForRun(1));
    }

    public function test_skips_excluded_keys(): void
    {
        $store = new RowStore('dentists');
        $store->upsert($this->row('Bad', 'phone:+999', 'excluded'), 1);
        $this->assertTrue($store->isExcluded('phone:+999'));
        $this->assertSame('excluded', $store->upsert($this->row('Bad again', 'phone:+999'), 2));
        $this->assertFalse($store->isExcluded('phone:+15125'));
    }
}
