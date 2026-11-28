<?php
namespace App\Test\Money;

use App\Lib\Engine\Run\ActionLoop;
use App\Lib\Engine\Run\ActionModel;
use App\Lib\Engine\Run\PlanPriors;
use App\Lib\Harvester\Campaign\{CampaignScheduler, PassTally};
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport, ParallelTransport};
use App\Lib\Harvester\Money\{ActiveSpendGuard, SpendRefused};
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Test\Engine\Run\LoopRig;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * A pass's credit cap is checked as a spend guard checks an allowance: every Ujeebu request holds its worst cost (WorstCost)
 * inside what the cap leaves (spent and held) before it is sent; one that does not fit is never sent, and the pass ends on the
 * cap (max_credits). Before (re-canaries of 2026-11-24, engine v2): a pass stopped only once its spend had reached the cap,
 * so its last step ran whatever was left: 150 credits on a 130 cap (a 30-credit read started with 10 left), 70 on a 55 cap.
 * v1's rounds stop on the same checks, so they had the same gap.
 */
final class PassCreditCapTest extends TestCase
{
    protected function tearDown(): void
    {
        ActiveSpendGuard::set(null);
    }

    /** A transport that bills each request by its path (Ujb-credits) and counts what it was asked. */
    private static function billing(array $byPath = ['/markdown' => 5, '/scrape' => 25, '/serp' => 5]): object
    {
        return new class($byPath) implements HttpTransport {
            /** @var list<string> */
            public array $asked = [];
            public function __construct(private array $byPath) {}
            public function get(string $url, array $headers = []): HttpResponse
            {
                $path = (string) parse_url($url, PHP_URL_PATH);
                $this->asked[] = $path;
                return new HttpResponse(200, '{"markdown":"# A page","organic":[]}', ['Ujb-credits' => (string) ($this->byPath[$path] ?? 0)]);
            }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url, $headers); }
        };
    }

    private static function provider(HttpTransport $http, CostMeter $meter): UjeebuProvider
    {
        return new UjeebuProvider($http, $meter, 'ujeebu-test', 'https://api.ujeebu.test', 'ApiKey', 'k');
    }

    private static function scheduler(CostMeter $meter, int $maxCredits): CampaignScheduler
    {
        return CampaignScheduler::forBudget(['max_credits' => $maxCredits, 'max_iterations' => 5, 'target_rows' => 0], $meter, new PassTally([new Field('name', 'string')]), null, null, null, null);
    }

    public function test_a_read_whose_worst_does_not_fit_what_the_cap_leaves_is_never_sent_and_the_pass_ends_on_the_cap(): void
    {
        // The iPhone canary's last step: 120 of 130 credits spent, then a page read as markdown (5) and from its HTML (25).
        $meter = new CostMeter();
        $s = self::scheduler($meter, 130);
        $meter->record('ujeebu-test', 'serp', 120, 0.0);
        $http = self::billing();
        $p = self::provider($http, $meter);
        $p->markdown('https://www.joybuy.co.uk/dp/x');   // its worst (10) fits the 10 left
        $this->assertSame(125, $meter->total());
        $this->assertFalse($s->creditsSpent(), 'under the cap, the pass goes on');
        try {
            $p->fetch('https://www.joybuy.co.uk/dp/x');    // its worst (25) does not fit the 5 left
            $this->fail('the read was sent');
        } catch (SpendRefused $e) {
            $this->assertStringContainsString("pass's credit cap", $e->getMessage());
        }
        $this->assertSame(['/markdown'], $http->asked, 'the HTML read was never sent');
        $this->assertSame(125, $meter->total(), 'never past the cap');
        $this->assertTrue($s->creditsSpent());
        $this->assertTrue($s->discoveryStop(), 'a walk stops paginating at once');
        $this->assertSame('max_credits', $s->stopBeforeRound());
        $this->assertSame(0, $meter->held(), 'nothing is held once the requests are answered');
    }

    public function test_a_request_holds_its_worst_while_it_is_out_and_settles_what_it_was_billed(): void
    {
        $meter = new CostMeter();
        self::scheduler($meter, 100);
        $seen = [];
        $http = new class($meter, $seen) implements HttpTransport {
            public function __construct(private CostMeter $meter, private array &$seen) {}
            public function get(string $url, array $headers = []): HttpResponse
            {
                $this->seen[] = [$this->meter->held(), $this->meter->left()];
                return new HttpResponse(200, '<html></html>', ['Ujb-credits' => '5']);
            }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url, $headers); }
        };
        self::provider($http, $meter)->fetch('https://a.example/');
        $this->assertSame([[25, 75]], $seen, 'its worst held while it is out');
        $this->assertSame([5, 0, 95], [$meter->total(), $meter->held(), $meter->left()]);
    }

    public function test_a_request_that_failed_gives_its_hold_back(): void
    {
        $meter = new CostMeter();
        self::scheduler($meter, 100);
        $http = new class implements HttpTransport {
            public function get(string $url, array $headers = []): HttpResponse { throw new \RuntimeException('connection reset'); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url); }
        };
        try { self::provider($http, $meter)->markdown('https://a.example/'); } catch (\RuntimeException) {}
        $this->assertSame([0, 0, false], [$meter->total(), $meter->held(), $meter->capRefused()]);
    }

    public function test_reads_side_by_side_each_hold_their_worst_and_those_that_do_not_fit_are_not_sent(): void
    {
        $meter = new CostMeter();
        self::scheduler($meter, 60);
        $http = new class implements HttpTransport, ParallelTransport {
            public int $sent = 0;
            public function get(string $url, array $headers = []): HttpResponse { return new HttpResponse(200, '', []); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url); }
            public function getEach(array $requests, int $max, callable $gate, callable $done, ?callable $stop = null): void
            {
                // All sent at once: each request's gate before any answer.
                $go = [];
                foreach ($requests as $i => $r) { if ($gate($i) >= 0) { $go[] = $i; $this->sent++; } }
                foreach ($go as $i) { $done($i, new HttpResponse(200, '<html>x</html>', ['Ujb-credits' => '5'])); }
            }
        };
        $answers = [];
        self::provider($http, $meter)->fetchEach([['url' => 'https://a.example/1'], ['url' => 'https://a.example/2'], ['url' => 'https://a.example/3']], 3,
            static function (int $i, ?string $body, ?string $error) use (&$answers): void { $answers[$i] = $error === null; });
        $this->assertSame(2, $http->sent, 'two worsts of 25 fit 60; the third does not');
        $this->assertSame([10, 0], [$meter->total(), $meter->held()]);
        $this->assertTrue($meter->capRefused());
    }

    public function test_a_read_the_cap_refused_is_not_asked_of_a_fallback_provider_nor_stepped_up(): void
    {
        $meter = new CostMeter();
        self::scheduler($meter, 30);
        $meter->record('ujeebu-test', 'serp', 20, 0.0);
        $ujeebu = self::billing();
        $other = new class implements \App\Lib\Harvester\Provider\ScrapeProvider {
            public int $asked = 0;
            public function fetch(string $url, array $opts = []): string { $this->asked++; return '<html></html>'; }
        };
        $chain = new \App\Lib\Harvester\Provider\EscalatingScrapeProvider(new \App\Lib\Harvester\Provider\FallbackScrapeProvider([self::provider($ujeebu, $meter), $other]),
            [['proxy_type' => 'premium']]);
        try { $chain->fetch('https://a.example/'); $this->fail('the read was made'); } catch (SpendRefused) {}
        $this->assertSame([[], 0], [$ujeebu->asked, $other->asked]);
    }

    public function test_with_no_cap_nothing_is_held_and_every_request_is_sent(): void
    {
        $meter = new CostMeter();
        self::scheduler($meter, 0);
        $meter->record('ujeebu-test', 'serp', 500, 0.0);
        $http = self::billing();
        self::provider($http, $meter)->fetch('https://a.example/');
        $this->assertSame([525, null, false], [$meter->total(), $meter->left(), $meter->capRefused()]);
    }

    /**
     * The canary's pass in v2's action loop: each page step reads a page as markdown and from its HTML (30 credits). The pass
     * reads pages while their requests fit, and ends on the cap without passing it (before: 150 of 130).
     */
    public function test_a_v2_pass_ends_on_its_cap_without_passing_it(): void
    {
        $pages = [];
        foreach (range(1, 6) as $i) { $pages["https://shop$i.example/"] = [['name' => "Shop $i"]]; }
        $http = self::billing();
        $rig = LoopRig::make(['phones' => array_keys($pages)], $pages, ['max_credits' => 130], function (string $url, CostMeter $meter) use ($http): void {
            $p = self::provider($http, $meter);
            $p->markdown($url);
            $p->fetch($url);
        });
        $rig->frontier->add(Cursor::forInput(new DiscoveryInput('query', 'phones')));
        $stop = (new ActionLoop(new ActionModel(new PlanPriors())))->run($rig->parts());
        $this->assertSame('max_credits', $stop);
        $this->assertLessThanOrEqual(130, $rig->meter->total());
        $this->assertSame(120, $rig->meter->total(), 'the search (25), three pages (90) and the fourth one\'s markdown (5): its HTML read did not fit');
        $this->assertContains("Stopped: this pass's credits are spent", $rig->notices);
    }
}
