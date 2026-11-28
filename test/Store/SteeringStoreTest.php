<?php
namespace App\Test\Store;

use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Harvester\Store\SteeringStore;
use App\Test\Support\StoreTestCase;

class SteeringStoreTest extends StoreTestCase
{
    public function test_saves_and_loads_latest_profile(): void
    {
        $store = new SteeringStore('dentists');
        $this->assertSame('', $store->load()->guidance, 'empty when none saved');

        $store->save(new SteeringProfile(guidance: 'v1'));
        $store->save(new SteeringProfile(guidance: 'v2'));
        $this->assertSame('v2', $store->load()->guidance, 'loads the latest version');
    }
}
