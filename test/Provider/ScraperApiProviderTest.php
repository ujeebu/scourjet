<?php
namespace App\Test\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Provider\{ProviderError, ProviderPrice, ScraperApiProvider};
use PHPUnit\Framework\TestCase;

class ScraperApiProviderTest extends TestCase
{
    public function test_fetches_via_api_and_meters_the_credits_it_billed(): void
    {
        $http = (new ArrayHttpTransport())->on('api.scraperapi.com', new HttpResponse(200, '<html>ok</html>', ['sa-credit-cost' => '5']));
        $m = new CostMeter();
        $html = (new ScraperApiProvider($http, $m, 'scraperapi', 'KEY-0123456789', ProviderPrice::credits(0.49)))->fetch('https://x.test/page', ['js' => 0]);

        $this->assertSame('<html>ok</html>', $html);
        $this->assertSame(round(5 * 0.49 / 1000, 4), $m->totalUsd(), 'the sa-credit-cost header, at the price of a thousand credits');
        $req = urldecode($http->requested[0]);
        $this->assertStringContainsString('api_key=KEY-0123456789', $req);
        $this->assertStringContainsString('url=https://x.test/page', $req);
        $this->assertStringContainsString('render=false', $req);
    }

    public function test_a_server_error_is_a_provider_error(): void
    {
        $http = (new ArrayHttpTransport())->on('api.scraperapi.com', new HttpResponse(500, 'err'));
        try {
            (new ScraperApiProvider($http, new CostMeter(), 'scraperapi', 'KEY-0123456789'))->fetch('https://x.test');
            $this->fail('no failure');
        } catch (ProviderError $e) {
            $this->assertSame(ProviderError::SERVER, $e->kind);
        }
    }

    public function test_premium_proxy_and_the_escalation_step_and_a_country_are_its_query_params(): void
    {
        $http = (new ArrayHttpTransport())->on('api.scraperapi.com', new HttpResponse(200, '<html>ok</html>'))->on('api.scraperapi.com', new HttpResponse(200, '<html>ok</html>'));
        $p = new ScraperApiProvider($http, new CostMeter(), 'scraperapi', 'KEY-0123456789');
        $p->fetch('https://x.test/page', ['js' => 1, 'premium_proxy' => 1, 'proxy_country' => 'pt']);
        $p->fetch('https://x.test/page', ['auto_proxy' => 1]);

        $req = urldecode($http->requested[0]);
        $this->assertStringContainsString('render=true', $req);
        $this->assertStringContainsString('premium=true', $req);
        $this->assertStringContainsString('country_code=pt', $req);
        $this->assertStringContainsString('premium=true', urldecode($http->requested[1]), 'the escalation ladder\'s step up is its premium proxies');
    }

    public function test_a_country_is_sent_as_scraperapi_writes_it_lower_case_and_uk_for_gb(): void
    {
        // One queued answer a call.
        $http = (new ArrayHttpTransport())->on('api.scraperapi.com', new HttpResponse(200, '<html>ok</html>'))->on('api.scraperapi.com', new HttpResponse(200, '<html>ok</html>'));
        $p = new ScraperApiProvider($http, new CostMeter(), 'scraperapi', 'KEY-0123456789');
        $p->fetch('https://x.test/a', ['proxy_country' => 'GB']);
        $p->fetch('https://x.test/b', ['proxy_country' => 'DE']);
        $this->assertStringContainsString('country_code=uk', urldecode($http->requested[0]));
        $this->assertStringContainsString('country_code=de', urldecode($http->requested[1]));
    }

    public function test_a_step_up_its_plan_does_not_allow_is_final_for_that_read_never_a_refused_key(): void
    {
        $http = (new ArrayHttpTransport())->on('api.scraperapi.com', new HttpResponse(403, 'Your current plan does not allow you to use our premium proxies.'));
        try {
            (new ScraperApiProvider($http, new CostMeter(), 'scraperapi', 'KEY-0123456789'))->fetch('https://x.test', ['auto_proxy' => 1]);
            $this->fail('no failure');
        } catch (ProviderError $e) {
            $this->assertSame(ProviderError::INVALID, $e->kind);
        }
    }
}
