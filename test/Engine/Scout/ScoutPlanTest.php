<?php

declare(strict_types=1);

namespace App\Test\Engine\Scout;

use App\Lib\Engine\Plan\{Arsenal, SourcePlanDrafter, SourcePlanPrompt};
use App\Lib\Engine\Scout\{Scout, ScoutAnswer, ScoutPrompt, ScoutSource};
use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Service\PlanDrafter;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * The first answer in the v2 planner (the parked scout_answer): its section in the prompt after the request's lines, its cited
 * addresses verified by the plan check (an answer that searched the web; never one from memory), its cited pages in the plan's
 * v2.scout for the pass, whichever planner planned. Off, or with no answer, the prompt and the plan are byte for byte as they
 * were. The planner's answers are faked: no live call.
 */
final class ScoutPlanTest extends TestCase
{
    use CommittedSwitches;

    protected function setUp(): void
    {
        $this->clearSwitches();
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    private static function model(array ...$answers): Llm
    {
        return new class ($answers) implements Llm {
            /** @var list<array> */
            public array $asked = [];
            public function __construct(private array $answers) {}
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                $this->asked[] = ['schema' => $schema, 'messages' => $messages];
                return array_shift($this->answers) ?? [];
            }
        };
    }

    private static function fallback(): PlanDrafter
    {
        return new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array { return ['queries' => ['v1 words'], 'inputs' => [], 'sources' => []]; }
        };
    }

    private static function arsenal(): Arsenal
    {
        $k = UjeebuKnowledge::installed();
        return new Arsenal($k, ToolCatalog::installed($k));
    }

    private static function search(): Dataset
    {
        return Dataset::fromArray(['id' => 'ds1', 'workspaceId' => 'w1', 'name' => 'x', 'templateKey' => 'custom', 'objective' => ScoutFixture::REQUEST,
            'providers' => [], 'dedupKey' => [], 'output' => [], 'status' => \App\Lib\Harvester\Domain\DatasetStatus::cases()[0]->value, 'stats' => [],
            'schema' => [['name' => 'Shop', 'type' => 'text', 'required' => true], ['name' => 'Website', 'type' => 'url'], ['name' => 'City'], ['name' => 'Price']],
            'sources' => ['entity_type' => 'tea shop', 'serp_lang' => 'de', 'serp_location' => 'Germany', 'engine' => 'v2'],
            'budget' => ['max_credits' => 1000, 'max_rows' => 40]]);
    }

    private static function source(?ScoutAnswer $answer, bool $throws = false): ScoutSource
    {
        return new class ($answer, $throws) implements ScoutSource {
            public int $asked = 0;
            public function __construct(private ?ScoutAnswer $answer, private bool $throws) {}
            public function answer(Dataset $d): ?ScoutAnswer
            {
                $this->asked++;
                if ($this->throws) { throw new \RuntimeException('the answers are not there'); }
                return $this->answer;
            }
        };
    }

    private const PLAN = ['one_row' => 'a tea shop', 'named' => [], 'actions' => [
        ['tool' => 'web_search', 'query' => 'Teeladen online grüner Tee', 'why' => 'shops'],
        ['tool' => 'read_listing', 'site' => 'list.example', 'url' => 'https://list.example/best-tea-shops', 'role' => 'lists_rows', 'why' => 'the list the first answer cites'],
        ['tool' => 'read_listing', 'site' => 'guess.example', 'url' => 'https://guess.example/tea/shops', 'role' => 'lists_rows', 'why' => 'a list from memory'],
    ], 'notes' => []];

    private static function answer(bool $searched = true): ScoutAnswer
    {
        return ScoutAnswer::fromStoredSearch(ScoutFixture::teaShops(), 'chatgpt in run x', $searched);
    }

    public function test_off_or_with_no_answer_the_prompt_and_the_plan_are_byte_for_byte_as_they_were(): void
    {
        $plain = self::model(self::PLAN);
        $before = (new SourcePlanDrafter($plain, 'm', self::fallback(), self::arsenal()))->draft(self::search());

        // Off as committed: the source is never asked.
        $off = self::model(self::PLAN);
        $source = self::source(self::answer());
        $body = (new SourcePlanDrafter($off, 'm', self::fallback(), self::arsenal(), null, null, null, null, null, $source))->draft(self::search());
        $this->assertSame(0, $source->asked);
        $this->assertSame($plain->asked, $off->asked, 'the same schema and messages');
        $this->assertSame($before, $body);
        $this->assertArrayNotHasKey('scout', $body['v2']);
        $this->assertSame([], array_filter($body['v2']['actions'], static fn(array $a): bool => isset($a['cited'])));

        // On, with no answer (none for the case), or a source that failed: the same.
        putenv('SJ_PARKED_ON=' . Scout::SWITCH);
        foreach ([self::source(null), self::source(self::answer(), true), self::source(new ScoutAnswer('x', true, []))] as $s) {
            $llm = self::model(self::PLAN);
            $log = ini_set('error_log', '/dev/null');
            try {
                $again = (new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal(), null, null, null, null, null, $s))->draft(self::search());
            } finally {
                ini_set('error_log', (string) $log);
            }
            $this->assertSame($plain->asked, $llm->asked);
            $this->assertSame($before, $again);
        }
    }

    public function test_on_the_prompt_carries_the_section_after_the_requests_lines_and_the_system_prompt_is_unchanged(): void
    {
        // The scout leaves the system prompt and the schema as SourcePlanPrompt's: planner_crawl and multi_country_reading
        // (on as committed) change them on their own, so they are off here.
        $this->parked([Scout::SWITCH], ['planner_crawl', 'multi_country_reading']);
        $llm = self::model(self::PLAN);
        (new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal(), null, null, null, null, null, self::source(self::answer())))->draft(self::search());
        $asked = $llm->asked[0];
        $this->assertSame(str_replace('MAX_ACTIONS', (string) \App\Lib\Engine\Thresholds::get('plan.max_actions'), SourcePlanPrompt::SYSTEM), $asked['messages'][0]['content']);
        $this->assertSame(SourcePlanPrompt::SCHEMA, $asked['schema']);
        $user = $asked['messages'][1]['content'];
        $section = implode("\n", ScoutPrompt::lines(self::answer()));
        $this->assertStringContainsString("\n\n" . $section . "\n\n", $user);
        $this->assertGreaterThan(strpos($user, 'ROWS WANTED: 40'), strpos($user, ScoutPrompt::HEADING), "after the request's lines");
        $this->assertLessThan(strpos($user, 'WHAT PAST SEARCHES OF THIS KIND REMEMBER'), strpos($user, ScoutPrompt::HEADING), 'before the tools and the memory');
    }

    public function test_on_a_cited_address_is_verified_and_the_plan_keeps_the_cited_pages_for_the_pass(): void
    {
        putenv('SJ_PARKED_ON=' . Scout::SWITCH);
        $body = (new SourcePlanDrafter(self::model(self::PLAN), 'm', self::fallback(), self::arsenal(), null, null, null, null, null, self::source(self::answer())))
            ->draft(self::search());
        $byUrl = array_column(array_filter($body['v2']['actions'], static fn(array $a): bool => isset($a['url'])), null, 'url');
        $this->assertTrue($byUrl['https://list.example/best-tea-shops']['cited'] ?? false, 'the first answer read that page: it exists');
        $this->assertArrayNotHasKey('cited', $byUrl['https://guess.example/tea/shops'], "the planner's own guess stays a guess");
        $this->assertSame(self::answer()->toBody((int) \App\Lib\Engine\Thresholds::get('scout.max_pages')), $body['v2']['scout']);
        $this->assertSame('https://list.example/best-tea-shops', $body['v2']['scout']['pages'][0]['url']);

        // An answer from memory: its addresses are no proof, none is marked.
        $memory = (new SourcePlanDrafter(self::model(self::PLAN), 'm', self::fallback(), self::arsenal(), null, null, null, null, null, self::source(self::answer(false))))
            ->draft(self::search());
        $this->assertSame([], array_values(array_filter($memory['v2']['actions'], static fn(array $a): bool => isset($a['cited']))));
        $this->assertFalse($memory['v2']['scout']['searched']);
    }

    public function test_a_plan_by_the_earlier_planner_keeps_the_cited_pages_too(): void
    {
        putenv('SJ_PARKED_ON=' . Scout::SWITCH);
        $bad = ['one_row' => 'x', 'named' => [], 'actions' => [['tool' => 'teleport', 'why' => 'x']]];
        $body = (new SourcePlanDrafter(self::model($bad, $bad), 'm', self::fallback(), self::arsenal(), null, null, null, null, null, self::source(self::answer())))
            ->draft(self::search());
        $this->assertSame(['v1 words'], $body['queries']);
        $this->assertStringContainsString('earlier planner', $body['v2']['fallback']);
        $this->assertCount(4, $body['v2']['scout']['pages'], "its rows are candidates whichever planner planned");
    }
}
