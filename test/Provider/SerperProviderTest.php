<?php
namespace App\Test\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Provider\SerperProvider;
use PHPUnit\Framework\TestCase;

class SerperProviderTest extends TestCase
{
    public function test_maps_organic_results_and_records_flat_cost(): void
    {
        $body = '{"organic":[{"title":"Dir","link":"https://dir.test/d","snippet":"desc","position":1}]}';
        $http = (new ArrayHttpTransport())->on('/search', new HttpResponse(200, $body));
        $m = new CostMeter();
        $rows = (new SerperProvider($http, $m, 'serper', 'KEY', 1.0))->search('dentist Austin', ['location' => 'us', 'lang' => 'en']);

        $this->assertSame('https://dir.test/d', $rows[0]['link']);
        $this->assertSame('desc', $rows[0]['description']);
        $this->assertSame(0.001, round($m->totalUsd(), 4));
        $this->assertSame('https://google.serper.dev/search', $http->requested[0]);
        $sent = json_decode($http->postedBodies[0], true);
        $this->assertSame('dentist Austin', $sent['q']);
        $this->assertSame('us', $sent['gl']);
        $this->assertSame('en', $sent['hl']);
    }

    public function test_non_2xx_throws(): void
    {
        $http = (new ArrayHttpTransport())->on('/search', new HttpResponse(403, 'forbidden'));
        $this->expectException(\RuntimeException::class);
        (new SerperProvider($http, new CostMeter(), 'serper', 'KEY', 1.0))->search('x');
    }
}
