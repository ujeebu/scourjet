<?php
namespace App\Test\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Provider\ScraperApiProvider;
use PHPUnit\Framework\TestCase;

class ScraperApiProviderTest extends TestCase
{
    public function test_fetches_via_api_and_records_flat_cost(): void
    {
        $http = (new ArrayHttpTransport())->on('api.scraperapi.com', new HttpResponse(200, '<html>ok</html>'));
        $m = new CostMeter();
        $html = (new ScraperApiProvider($http, $m, 'scraperapi', 'KEY', 3.0))->fetch('https://x.test/page', ['js' => 0]);

        $this->assertSame('<html>ok</html>', $html);
        $this->assertSame(0.003, round($m->totalUsd(), 4));
        $req = urldecode($http->requested[0]);
        $this->assertStringContainsString('api_key=KEY', $req);
        $this->assertStringContainsString('url=https://x.test/page', $req);
        $this->assertStringContainsString('render=false', $req);
    }

    public function test_non_2xx_throws(): void
    {
        $http = (new ArrayHttpTransport())->on('api.scraperapi.com', new HttpResponse(500, 'err'));
        $this->expectException(\RuntimeException::class);
        (new ScraperApiProvider($http, new CostMeter(), 'scraperapi', 'KEY', 3.0))->fetch('https://x.test');
    }

    public function test_premium_proxy_and_country_mapped_to_query_params(): void
    {
        $http = (new ArrayHttpTransport())->on('api.scraperapi.com', new HttpResponse(200, '<html>ok</html>'));
        $m = new CostMeter();
        (new ScraperApiProvider($http, $m, 'scraperapi', 'KEY', 3.0))->fetch(
            'https://x.test/page',
            ['js' => 1, 'premium_proxy' => 1, 'proxy_country' => 'pt'],
        );

        $req = urldecode($http->requested[0]);
        $this->assertStringContainsString('render=true', $req);
        $this->assertStringContainsString('premium=true', $req);
        $this->assertStringContainsString('country_code=pt', $req);
    }

    public function test_a_country_is_sent_as_scraperapi_writes_it_lower_case_and_uk_for_gb(): void
    {
        // One queued answer a call.
        $http = (new ArrayHttpTransport())->on('api.scraperapi.com', new HttpResponse(200, '<html>ok</html>'))->on('api.scraperapi.com', new HttpResponse(200, '<html>ok</html>'));
        $p = new ScraperApiProvider($http, new CostMeter(), 'scraperapi', 'KEY', 3.0);
        $p->fetch('https://x.test/a', ['proxy_country' => 'GB']);
        $p->fetch('https://x.test/b', ['proxy_country' => 'DE']);
        $this->assertStringContainsString('country_code=uk', urldecode($http->requested[0]));
        $this->assertStringContainsString('country_code=de', urldecode($http->requested[1]));
    }
}
