<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\ActionLoop;
use App\Lib\Engine\Run\ActionModel;
use App\Lib\Engine\Run\PlanPriors;
use App\Lib\Engine\Run\SourceSamples;
use App\Lib\Engine\Run\StopRules;
use App\Lib\Engine\Run\V2Pass;
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Judge\KindCheck;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\LlmMeter;
use PHPUnit\Framework\TestCase;

/**
 * Judged samples per source (source_samples): each source's first rows are checked by the row-kind check before more is
 * spent on it; a source whose rows are another kind is left before its next pages, one partly right is read later, one the
 * person named is never left; the checks' AI is the pass's, measured and said with its cost.
 */
final class SourceSamplesTest extends TestCase
{
    private string|false $parked;

    protected function setUp(): void
    {
        $this->parked = getenv('SJ_PARKED_ON');
    }

    protected function tearDown(): void
    {
        putenv($this->parked === false ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $this->parked);
    }

    /** A made-up web: one search, a dentists' directory and a pharmacies' directory with three listing pages each. */
    private static function rig(): LoopRig
    {
        $pages = [];
        foreach ([1, 2, 3] as $n) {
            $pages['https://dentists.example/list' . $n] = array_map(static fn(int $i): array => ['name' => "Dental practice $n-$i", 'phone' => "05220$n$i"], range(1, 3));
            $pages['https://pharmacies.example/list' . $n] = array_map(static fn(int $i): array => ['name' => "Pharmacy $n-$i", 'phone' => "05221$n$i"], range(1, 3));
        }
        $rig = LoopRig::make(['dentists casablanca' => array_keys($pages)], $pages);
        $rig->frontier->add(Cursor::forInput(new DiscoveryInput('query', 'dentists casablanca'), [], Cursor::FROM_PLAN));
        return $rig;
    }

    private static function samples(KindJudge $judge, LlmMeter $meter): SourceSamples
    {
        return new SourceSamples(new KindCheck($judge), ['entity_type' => 'dentist practice'], 'Dentist practices in Casablanca',
            static fn(): float => $meter->usdSpent(), null, false);
    }

    public function test_a_source_whose_sample_is_another_kind_is_left_before_its_next_pages(): void
    {
        $rig = self::rig();
        $meter = new LlmMeter();
        $judge = new KindJudge($meter, ['Pharmacy' => 'pharmacy']);
        $samples = self::samples($judge, $meter);
        $loop = new ActionLoop(new ActionModel(new PlanPriors()), new StopRules(), null, [], null, $samples);
        $loop->run($rig->parts(static fn(): float => $meter->usdSpent()));

        $this->assertSame(['https://pharmacies.example/list1'], array_values(array_filter($rig->read, static fn(string $u): bool => str_contains($u, 'pharmacies'))),
            'its first page was read and checked; the next two never were');
        $this->assertCount(3, array_filter($rig->read, static fn(string $u): bool => str_contains($u, 'dentists')), 'the right source is read on');
        $this->assertContains('Stopped reading pharmacies.example\'s pages: 3 of the 3 rows checked are another kind of thing (pharmacy)', $rig->notices);
        $checked = array_values(array_filter($rig->notices, static fn(string $n): bool => str_starts_with($n, 'Checked 3 rows')));
        $this->assertNotEmpty($checked);
        $this->assertMatchesRegularExpression('/^Checked 3 rows from (a source|each of \d sources) for (under )?\$0\.\d\d of AI: /', $checked[0], 'said with its cost');
        $trace = $loop->trace()['samples'];
        $this->assertSame(['dentists.example' => 'kept', 'pharmacies.example' => 'left'], array_column(array_map(static fn(array $s): array =>
            ['host' => substr($s['family'], 5), 'action' => $s['action']], $trace['sources']), 'action', 'host'));
        $this->assertSame(round($meter->usdSpent(), 6), $trace['usd'], 'its AI is the pass\'s, measured on its meter');
        $this->assertGreaterThan(0.0, $trace['usd']);
        $this->assertLessThanOrEqual(2, $judge->calls, 'one call for each source due');
        $left = array_values(array_filter($loop->trace()['families'], static fn(array $f): bool => $f['family'] === 'page:pharmacies.example'))[0];
        $this->assertSame('sample', $left['left']);
    }

    public function test_hosted_a_check_s_cost_is_said_in_credits_at_the_account_s_own_rate_and_in_dollars_without_one(): void
    {
        // One check's AI: 600 tokens in, 150 out on the fast model. Two example plans, Starter's credit ($0.0002) and Pro's
        // ($0.0001), the AI margin 50%: the same dollars are more credits on the plan whose credit is cheaper (AiCredits).
        $said = static function (?\App\Lib\Harvester\Money\CreditRate $rate): array {
            $rig = self::rig();
            $meter = new LlmMeter();
            $judge = new KindJudge($meter, ['Pharmacy' => 'pharmacy']);
            $samples = new SourceSamples(new KindCheck($judge), ['entity_type' => 'dentist practice'], 'Dentist practices in Casablanca',
                static fn(): float => $meter->usdSpent(), null, true, [], \App\Lib\Harvester\Money\AccountRate::known($rate));
            (new ActionLoop(new ActionModel(new PlanPriors()), new StopRules(), null, [], null, $samples))->run($rig->parts(static fn(): float => $meter->usdSpent()));
            $checked = array_values(array_filter($rig->notices, static fn(string $n): bool => str_starts_with($n, 'Checked 3 rows')));
            return [$checked[0] ?? '', $meter->usdSpent() / max(1, $judge->calls)];
        };
        $starter = new \App\Lib\Harvester\Money\CreditRate(0.0002, 0.5);
        $pro = new \App\Lib\Harvester\Money\CreditRate(0.0001, 0.5);
        [$onStarter, $usd] = $said($starter);
        [$onPro] = $said($pro);
        $this->assertGreaterThan(0.0, $usd);
        $this->assertSame([14, 27], [$starter->credits($usd), $pro->credits($usd)], 'the check\'s dollars at each plan\'s price');
        $this->assertMatchesRegularExpression('/ for 14 credits of AI: /', $onStarter);
        $this->assertMatchesRegularExpression('/ for 27 credits of AI: /', $onPro);
        // Hosted with no rate read (it could not be): dollars of AI, never credits at a guessed figure.
        [$unread] = $said(null);
        $this->assertMatchesRegularExpression('/ for (under )?\$0\.\d\d of AI: /', $unread);
    }

    public function test_a_source_partly_right_is_read_later_and_a_named_one_is_never_left(): void
    {
        $m = new ActionModel(new PlanPriors([['tool' => 'read_listing', 'url' => 'https://pharmacies.example/list1', 'pinned' => true]]));
        $rig = self::rig();
        $m->next($rig->frontier, static fn(): bool => true);
        $named = Cursor::forInput(new DiscoveryInput('url', 'https://pharmacies.example/list1'), [], Cursor::FROM_PLAN);
        $rig->frontier->add($named);
        $m->next($rig->frontier, static fn(): bool => true);   // the model sees the named page: its family is the person's
        $meter = new LlmMeter();
        $samples = self::samples(new KindJudge($meter, ['Pharmacy' => 'pharmacy', 'Clinic' => 'clinic']), $meter);
        $rows = array_map(static fn(string $n): \App\Lib\Harvester\Domain\DatasetRow => new \App\Lib\Harvester\Domain\DatasetRow(md5($n), 'ds', 1, ['name' => $n],
            ['url' => 'https://pharmacies.example/list1'], [], 0, 'kept', null, $n), ['Pharmacy one', 'Pharmacy two', 'Pharmacy three']);
        $m->observe($named, $rig->frontier, new \App\Lib\Engine\Run\StepOutcome(10.0, 3, 1, 0, true, true));
        $samples->afterStep($named, $rows, $m);
        $this->assertFalse($m->families()['page:pharmacies.example']->left(), 'a source the person named is never left by its sample');
        $this->assertSame('lowered', $samples->trace()['sources'][0]['action']);

        $c = Cursor::forInput(new DiscoveryInput('url', 'https://mixed.example/list'), [], Cursor::FROM_PLAN);
        $rig->frontier->add($c);
        $m->observe($c, $rig->frontier, new \App\Lib\Engine\Run\StepOutcome(10.0, 3, 1, 0, true, true));
        $before = $this->score($m, $rig, $c);
        $mixed = array_map(static fn(string $n): \App\Lib\Harvester\Domain\DatasetRow => new \App\Lib\Harvester\Domain\DatasetRow(md5($n), 'ds', 1, ['name' => $n],
            ['url' => 'https://mixed.example/list'], [], 0, 'kept', null, $n), ['Dental practice one', 'Dental practice two', 'Clinic three']);
        $samples->afterStep($c, $mixed, $m);
        $this->assertSame('lowered', $samples->trace()['sources'][1]['action']);
        $this->assertFalse($m->families()['page:mixed.example']->left());
        $this->assertEqualsWithDelta($before * 2 / 3, $this->score($m, $rig, $c), 1e-5, 'its rows weighed by the share of its sample that was right');
    }

    public function test_a_row_merged_into_a_source_from_another_host_is_not_its_sample(): void
    {
        $meter = new LlmMeter();
        $judge = new KindJudge($meter, []);
        $samples = self::samples($judge, $meter);
        $m = new ActionModel(new PlanPriors());
        $rig = self::rig();
        $c = Cursor::forInput(new DiscoveryInput('url', 'https://dentists.example/list1'), [], Cursor::FROM_PLAN);
        $rig->frontier->add($c);
        $m->observe($c, $rig->frontier, new \App\Lib\Engine\Run\StepOutcome(10.0, 3, 1, 0, true, true));
        $row = static fn(string $n, string $url): \App\Lib\Harvester\Domain\DatasetRow => new \App\Lib\Harvester\Domain\DatasetRow(md5($n), 'ds', 1, ['name' => $n], ['url' => $url], [], 0, 'kept', null, $n);
        $samples->afterStep($c, [$row('A', 'https://dentists.example/list1'), $row('B', 'https://other.example/x'), $row('C', 'https://www.dentists.example/list1')], $m);
        $this->assertSame(0, $judge->calls, 'two of its own rows: not enough yet');
        $samples->afterStep($c, [$row('D', 'https://dentists.example/list1')], $m);
        $this->assertSame(1, $judge->calls);
        $this->assertSame(['A', 'C', 'D'], $judge->lastNames);
    }

    public function test_a_sample_is_checked_against_the_requests_range_and_place_in_code_before_its_kind(): void
    {
        // Dentist practices in Morocco in 2027's directory: a source whose rows are dated 2026 or placed in France fails in code
        // (no AI asked for those rows); one partly outside the range is read later; the AI checks the kind of the rest.
        $meter = new LlmMeter();
        $judge = new KindJudge($meter, ['Pharmacy' => 'pharmacy']);
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'opened', 'type' => 'date', 'role' => 'value']];
        $samples = new SourceSamples(new KindCheck($judge), ['entity_type' => 'dentist practice', 'serp_location' => 'Morocco'], 'Dentist practices in Morocco opened in 2027',
            static fn(): float => $meter->usdSpent(), null, false, $schema);
        $m = new ActionModel(new PlanPriors());
        $f = new \App\Lib\Harvester\Frontier\Frontier();
        $row = static fn(string $host, string $n, array $fields): \App\Lib\Harvester\Domain\DatasetRow => new \App\Lib\Harvester\Domain\DatasetRow(md5($host . $n), 'ds', 1,
            ['name' => $n] + $fields, ['url' => "https://$host/list"], [], 0, 'kept', null, $n);
        $source = function (string $host) use ($f, $m): Cursor {
            $c = Cursor::forInput(new DiscoveryInput('url', "https://$host/list"), [], Cursor::FROM_PLAN);
            $f->add($c);
            $m->observe($c, $f, new \App\Lib\Engine\Run\StepOutcome(10.0, 3, 1, 0, true, true));
            return $c;
        };

        $old = $source('old.example');
        $this->assertSame([(int) \App\Lib\Engine\Thresholds::get('samples.pages_before'), (int) \App\Lib\Engine\Thresholds::get('samples.rows')], $samples->beforeJudged($old),
            'before its sample is judged, a step reads a page and its sample\'s detail pages');
        // A row whose date is still unknown is sampled last: the three dated ones are the sample.
        $samples->afterStep($old, [$row('old.example', 'Undated', []), ...array_map(static fn(int $i) => $row('old.example', "Cabinet $i", ['opened' => "2026-0$i-01"]), [1, 2, 3])], $m);
        $this->assertSame('left', $samples->trace()['sources'][0]['action']);
        $this->assertSame(['range' => 3], $samples->trace()['sources'][0]['wrong_by']);
        $this->assertSame(0, $judge->calls, 'every row failed in code: no AI asked');
        $this->assertNull($samples->beforeJudged($old), 'judged: read as before (it is left)');
        $this->assertTrue($m->families()['page:old.example']->left());
        $this->assertContains("Stopped reading old.example's pages: 3 of the 3 rows checked are outside the requested range (opened 2026-01-01)", $samples->drainNotices());

        $fr = $source('fr.example');
        $samples->afterStep($fr, array_map(static fn(int $i) => $row('fr.example', "Cabinet Paris $i", ['phone' => "+33 1 45 67 8$i 0$i", 'opened' => '2027-02-01']), [1, 2, 3]), $m);
        $this->assertSame(['place' => 3], $samples->trace()['sources'][1]['wrong_by'], 'placed in France by their phones');
        $this->assertSame('left', $samples->trace()['sources'][1]['action']);

        $mixed = $source('mixed.example');
        $samples->afterStep($mixed, [$row('mixed.example', 'Cabinet A', ['opened' => '2026-05-01']), $row('mixed.example', 'Cabinet B', ['opened' => '2027-05-01']),
            $row('mixed.example', 'Pharmacy C', ['opened' => '2027-06-01'])], $m);
        $this->assertSame(['Cabinet B', 'Pharmacy C'], $judge->lastNames, 'the AI checks the kind of the rows the code passed');
        $this->assertSame(['range' => 1, 'kind' => 1], $samples->trace()['sources'][2]['wrong_by']);
        $this->assertContains("Stopped reading mixed.example's pages: 2 of the 3 rows checked fail the request: 1 outside the requested range (opened 2026-05-01), 1 another kind of thing (pharmacy)",
            $samples->drainNotices());
        $this->assertNull($samples->beforeJudged(Cursor::forInput(new DiscoveryInput('query', 'dentists'), [], Cursor::FROM_PLAN)), 'a web search is no source a sample is taken of');
    }

    public function test_v2_builds_the_samples_only_with_the_switch_on(): void
    {
        $meter = new LlmMeter();
        $pass = new V2Pass(null, null, '', null, null, static fn(?LlmMeter $m): Llm => new KindJudge($meter, []));
        $d = Dataset::fromArray(['id' => 'ds1', 'workspaceId' => 'w', 'name' => 'x', 'templateKey' => 'custom', 'objective' => 'Dentists', 'schema' => [],
            'sources' => ['entity_type' => 'dentist practice'], 'providers' => [], 'budget' => [], 'dedupKey' => [], 'output' => [],
            'status' => \App\Lib\Harvester\Domain\DatasetStatus::Draft->value, 'stats' => []]);
        putenv('SJ_PARKED_ON');
        $this->assertArrayNotHasKey('samples', $pass->loop([], $d)->trace());
        putenv('SJ_PARKED_ON=source_samples');
        $this->assertSame(['checks' => 0, 'usd' => 0.0, 'sources' => []], $pass->loop([], $d)->trace()['samples']);
    }

    private function score(ActionModel $m, LoopRig $rig, Cursor $c): float
    {
        $m->recordDecisions(40);
        $m->next($rig->frontier, static fn(Cursor $x): bool => $x === $c);
        return (float) $m->lastDecision()['candidates'][0]['score'];
    }
}

/** The row-kind check's model, scripted: a row whose name holds a word of $other is that kind of thing, any other the search's. */
final class KindJudge implements Llm
{
    public int $calls = 0;
    /** @var list<string> */
    public array $lastNames = [];

    /** @param array<string, string> $other a word in a row's name => the kind it shows */
    public function __construct(private readonly LlmMeter $meter, private readonly array $other) {}

    public function complete(array $messages, array $opts = []): string { return ''; }

    public function extract(array $schema, array $messages, array $opts = []): array
    {
        $this->calls++;
        $this->meter->record(SourceSamples::PURPOSE, 'claude-haiku-4-5-20251001', 600, 150, false);
        $user = (string) ($messages[1]['content'] ?? '');
        $rows = preg_match('/^ROWS: (.*)$/m', $user, $m) ? (array) json_decode($m[1], true) : [];
        $this->lastNames = array_map(static fn(array $r): string => (string) ($r['data']['name'] ?? ''), $rows);
        $out = [];
        foreach ($rows as $r) {
            $name = (string) ($r['data']['name'] ?? '');
            $kind = null;
            foreach ($this->other as $word => $k) { if (str_contains($name, $word)) { $kind = $k; } }
            $out[] = $kind !== null
                ? ['index' => $r['index'], 'row_kind' => $kind, 'same_kind' => 'no', 'quote' => $name, 'confidence' => 0.95]
                : ['index' => $r['index'], 'row_kind' => 'dentist practice', 'same_kind' => 'yes', 'quote' => $name, 'confidence' => 0.9];
        }
        return ['verdicts' => $out];
    }
}
