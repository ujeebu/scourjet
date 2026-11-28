<?php
namespace App\Test\Store;

use App\DataStores\RowDataStore;
use App\Test\Support\StoreTestCase;

class SchemaTest extends StoreTestCase
{
    public function test_rows_table_round_trips_a_record(): void
    {
        $ds = new RowDataStore();
        $id = $ds->save([
            'job' => 'dentists', 'run_id' => 1, 'dedup_key' => 'phone:212522000000',
            'data' => json_encode(['name' => 'Cabinet A']), 'status' => 'new',
            'score' => 0.5, 'credits_cost' => 25,
        ]);
        $this->assertNotEmpty($id);
        $row = RowDataStore::findById($id);
        $this->assertSame('dentists', $row['job']);
        $this->assertSame('phone:212522000000', $row['dedup_key']);
    }
}
