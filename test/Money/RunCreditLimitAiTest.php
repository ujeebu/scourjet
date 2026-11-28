<?php
namespace App\Test\Money;

use App\Lib\Harvester\Campaign\{CampaignScheduler, PassTally};
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmAnswer, LlmCall, LlmTape, TaphraLlm, Usage};
use App\Lib\Harvester\LlmMeter;
use App\Lib\Harvester\Money\{CreditRate, SpendRefused, WorstCost};
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Service\EngineRunExecutor;
use PHPUnit\Framework\TestCase;

/**
 * Hosted, a run's credit limit holds its pages and its AI together: the pass's credit cap counts the pass's AI in credits at the
 * account's rate (CostMeter::countAi, EngineRunExecutor::shareCreditCap), a page request's worst must fit what pages and AI
 * leave, and so must an AI call's (LlmMeter::hold) before it is made. Before (production, 2026-11-24, the operator's example
 * searches): the pass's page cap was the limit and its AI came on top, so a run with a 1,100-credit limit billed 1,371 to
 * 1,734 credits (Berlin's Find more: 1,090 page credits and 546 of AI; Lisbon's: 310 and 1,061).
 *
 * The rate is an example plan's: $0.0002 a credit with a 50% AI margin, so one AI credit is $0.0001 (10,000 credits a dollar),
 * the AI weighing about as much beside the pages as on the recorded passes. A page is read for 25 credits and then read by
 * the reading model for $0.00115 (12 credits), as the recorded passes' detail pages were.
 */
final class RunCreditLimitAiTest extends TestCase
{
    private CreditRate $rate;

    protected function setUp(): void
    {
        $this->rate = new CreditRate(0.0002, 0.5);
        // The committed models, whatever a test before set: the calls are sent to and priced at the reading model.
        \App\Lib\Harvester\Llm\Models::use(null);
        \App\Lib\Harvester\HarvesterFactory::configureAi(\App\Lib\Harvester\HarvesterConfig::defaults());
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
    }

    /** A transport that bills every request $credits (Ujb-credits) and counts them. */
    private static function billing(int $credits): object
    {
        return new class($credits) implements HttpTransport {
            public int $sent = 0;
            public function __construct(private int $credits) {}
            public function get(string $url, array $headers = []): HttpResponse { $this->sent++; return new HttpResponse(200, '<html>a page</html>', ['Ujb-credits' => (string) $this->credits]); }
            public function post(string $url, array $headers = [], string $body = ''): HttpResponse { return $this->get($url, $headers); }
        };
    }

    /** A tape answering every AI call with $usage, counting the calls made (a call held back never reaches it). */
    private static function model(Usage $usage): object
    {
        $tape = new class($usage) implements LlmTape {
            public int $calls = 0;
            public function __construct(private Usage $usage) {}
            public function play(LlmCall $call, callable $live): LlmAnswer { $this->calls++; return LlmAnswer::of('{}', ['rows' => []], $this->usage); }
        };
        ActiveLlmTape::swap($tape);
        return $tape;
    }

    /** A pass of $cap credits: its meters, its scheduler, and (with $rate) its cap holding its AI. @return array{0: CostMeter, 1: LlmMeter, 2: CampaignScheduler} */
    private function pass(int $cap, ?CreditRate $rate): array
    {
        $meter = new CostMeter();
        $llm = new LlmMeter();
        $s = CampaignScheduler::forBudget(['max_credits' => $cap, 'max_iterations' => 50, 'target_rows' => 0], $meter, new PassTally([new Field('name', 'string')]), null, null, null, null);
        if ($rate !== null) { EngineRunExecutor::shareCreditCap($meter, $llm, $rate, $cap, WorstCost::installed()->readingCall()); }
        return [$meter, $llm, $s];
    }

    /** Page steps until the pass ends on its cap: each reads a page and has the reading model read it. */
    private static function readUntilSpent(CostMeter $meter, LlmMeter $llm, CampaignScheduler $s): void
    {
        $provider = new UjeebuProvider(self::billing(25), $meter, 'ujeebu-test', 'https://api.ujeebu.test', 'ApiKey', 'k');
        $reader = new TaphraLlm('claude-haiku-5-5', $llm, 'extract');
        for ($i = 0; $i < 200 && !$s->creditsSpent(); $i++) {
            try { $provider->fetch("https://list.example/p/$i"); } catch (SpendRefused) { break; }
            $reader->extract(['type' => 'object'], [['role' => 'user', 'content' => str_repeat('A roaster on a page. ', 200)]]);
        }
    }

    public function test_the_recorded_find_more_pass_ends_with_its_pages_and_its_ai_at_or_under_the_run_limit(): void
    {
        // Before: the page cap alone. The pass reads 44 pages (1,100 page credits) and its AI comes on top: 1,606 billed.
        self::model(new Usage(8000, 700));
        [$meter, $llm, $s] = $this->pass(1100, null);
        self::readUntilSpent($meter, $llm, $s);
        $this->assertSame(1100, $meter->total());
        $this->assertSame(1606, $meter->total() + $this->rate->credits($llm->usdSpent()), 'pages and AI past the limit, as on production');

        // Now: the cap holds both, and the pass ends at or under it.
        $tape = self::model(new Usage(8000, 700));
        [$meter, $llm, $s] = $this->pass(1100, $this->rate);
        self::readUntilSpent($meter, $llm, $s);
        $billed = $meter->total() + $this->rate->credits($llm->usdSpent());
        $this->assertLessThanOrEqual(1100, $billed, 'pages and AI within the run limit');
        $this->assertGreaterThan(900, $billed, 'it reads on until what is left cannot hold the next step at its worst');
        $this->assertTrue($s->creditsSpent());
        $this->assertSame('max_credits', $s->stopBeforeRound(), "this pass's credits are spent");
        $this->assertSame(0, $meter->held());
        $this->assertSame(0.0, $llm->heldUsd(), 'nothing is held once the calls are answered');
        $this->assertSame((int) round($llm->usdSpent() / 0.00115), $tape->calls);
    }

    public function test_a_page_request_must_fit_what_pages_and_ai_leave(): void
    {
        self::model(new Usage(8000, 700));
        [$meter, $llm, $s] = $this->pass(1100, $this->rate);
        $llm->recordUsage('extract', 'claude-haiku-5-5', new Usage(0, 80000, approx: false));   // $0.04: 400 credits
        $meter->record('ujeebu-test', 'scrape', 676, 0.0);
        $this->assertSame([400, 1076, 24], [$meter->aiCredits(), $meter->capSpent(), $meter->left()]);
        $provider = new UjeebuProvider($http = self::billing(25), $meter, 'ujeebu-test', 'https://api.ujeebu.test', 'ApiKey', 'k');
        try {
            $provider->fetch('https://list.example/p/1');   // its worst (25) does not fit the 24 left
            $this->fail('the read was sent');
        } catch (SpendRefused) {}
        $this->assertSame(0, $http->sent);
        $this->assertTrue($s->creditsSpent());
    }

    public function test_a_reading_call_that_does_not_fit_is_not_made_and_the_pass_ends_on_its_cap(): void
    {
        $tape = self::model(new Usage(8000, 700));
        [$meter, $llm, $s] = $this->pass(1100, $this->rate);
        $meter->record('ujeebu-test', 'scrape', 1000, 0.0);   // 100 left: a reading call's worst (about 190 credits) does not fit
        $this->assertSame([], (new TaphraLlm('claude-haiku-5-5', $llm, 'extract'))->extract(['type' => 'object'], [['role' => 'user', 'content' => 'a page']]));
        $this->assertSame(0, $tape->calls, 'never made');
        $this->assertSame(0.0, $llm->usdSpent());
        $this->assertTrue($meter->capRefused());
        $this->assertSame('max_credits', $s->stopBeforeRound());
    }

    public function test_a_dearer_call_that_does_not_fit_is_not_made_and_the_pass_reads_on(): void
    {
        // A reconsideration on the deciding model holds about $0.6 at its worst (6,000+ credits): never within a 1,100 limit.
        $tape = self::model(new Usage(8000, 700));
        [$meter, $llm, $s] = $this->pass(1100, $this->rate);
        $this->assertSame([], (new TaphraLlm('claude-fable-5-2', $llm, 'reconsider'))->extract(['type' => 'object'], [['role' => 'user', 'content' => 'the plan so far']], ['max_tokens' => 8000]));
        $this->assertSame(0, $tape->calls);
        $this->assertFalse($meter->capRefused(), 'only that call is not made');
        $this->assertFalse($s->creditsSpent());
        (new TaphraLlm('claude-haiku-5-5', $llm, 'extract'))->extract(['type' => 'object'], [['role' => 'user', 'content' => 'a page']]);
        $this->assertSame(1, $tape->calls, 'the pass still reads with its reading model');
    }

    public function test_the_room_the_pass_keeps_for_its_end_is_its_ends(): void
    {
        self::model(new Usage(8000, 700));
        [$meter, $llm, $s] = $this->pass(1100, $this->rate);
        $llm->setCapUsd(3.0);
        $llm->reserveUsd(EngineRunExecutor::passEndRoom($llm->capUsd()));   // $0.08: 800 credits, kept at a fifth of the cap: 220
        $this->assertSame([220, 880], [$meter->aiCredits(), $meter->left()]);
        $llm->releaseReserve();
        $this->assertSame([0, 1100], [$meter->aiCredits(), $meter->left()]);
    }

    public function test_a_pass_is_handed_at_most_what_the_run_limit_leaves(): void
    {
        $this->assertSame(['max_credits' => 830], EngineRunExecutor::withinRunLimit(['max_credits' => 1100], 830.6));
        $this->assertSame(['max_credits' => 1100], EngineRunExecutor::withinRunLimit(['max_credits' => 1100], 4000.0));
        $this->assertSame(['max_credits' => 1], EngineRunExecutor::withinRunLimit(['max_credits' => 1100], -20.0));
        $this->assertSame(['max_credits' => 1100], EngineRunExecutor::withinRunLimit(['max_credits' => 1100], null), 'pages alone: as before');
    }
}
