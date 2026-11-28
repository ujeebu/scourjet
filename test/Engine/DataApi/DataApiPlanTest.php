<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{DataApis, DataApiTool};
use App\Lib\Engine\Plan\{Arsenal, PlanCheck, SourcePlan, SourcePlanDrafter, SourcePlanPrompt};
use App\Lib\Engine\Run\PlanPriors;
use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Service\{PlanDrafter, PlanSources};
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * Data APIs as a choice of the v2 planner (the parked data_apis): the tool list gains a DATA APIS section listing only the
 * descriptions that fit the request (its kind of row or its words, its place in the coverage), the schema a data_api action; the
 * plan check takes an API only as listed, checks its filters against the description, ranks it first after the person's own
 * sources and keeps the web actions; the plan's `data_apis` hold it, the plan card lists it, the action model knows its rank.
 * Off, the prompt, the schema and the plans are byte for byte as they were. The planner's answers are faked: no live call.
 */
final class DataApiPlanTest extends TestCase
{
    use CommittedSwitches;

    public const REQUEST = 'Open public tenders for IT services (CPV 72: software development, IT consulting, hosting/cloud, support, maintenance and systems integration) issued by public buyers in EU countries, with submission deadline on or after 1 February 2027; collect buyer, estimated value (as stated in the notice, in the given currency, excluding VAT), deadline and link to the notice.';

    /** The planner's answer for the tenders request: a web search, then TED with its filters (one it has not), then a web search on TED. */
    public const ANSWER = ['one_row' => 'an open public tender for IT services by an EU public buyer', 'named' => [], 'actions' => [
        ['tool' => 'web_search', 'query' => 'IT services tender 2027 public buyer', 'why' => 'national platforms list them'],
        ['tool' => 'data_api', 'api' => 'ted', 'filters' => ['classification' => ['72000000'], 'buyer_country' => ['European Union'], 'deadline' => ['from' => '1 February 2027'],
            'notice_type' => ['call_for_tenders'], 'value_min' => 1000], 'why' => 'TED holds the EU\'s calls for tenders as records'],
        ['tool' => 'site_web_search', 'site' => 'ted.europa.eu', 'query' => 'IT services contract notice 2027', 'why' => 'its notices\' pages'],
    ], 'notes' => []];

    /**
     * Off in every test: they change the planner's system prompt and schema on their own (on as committed), and these tests
     * pin the prompt as data_apis alone leaves it.
     */
    private const OTHERS = ['planner_crawl', 'multi_country_reading'];

    private string|false $edition = false;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->parked([], [DataApis::SWITCH, ...self::OTHERS]);   // data_apis is on as committed: each test turns it on (on())
        $this->edition = getenv('SCOURJET_EDITION');
        putenv('SCOURJET_EDITION=hosted');
    }

    protected function tearDown(): void
    {
        putenv($this->edition === false ? 'SCOURJET_EDITION' : 'SCOURJET_EDITION=' . $this->edition);
        $this->restoreSwitches();
    }

    private function on(): void
    {
        $this->parked([DataApis::SWITCH], self::OTHERS);
    }

    private static function arsenal(): Arsenal
    {
        $root = dirname(__DIR__, 3);
        $k = UjeebuKnowledge::fromDir($root . '/app/Config/knowledge/ujeebu');
        return new Arsenal($k, ToolCatalog::fromParts($k, ToolCatalog::curatedFile()), null, null, ProviderCatalog::fromFile($root . '/app/Config/providers.yml'));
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
                $this->asked[] = ['schema' => $schema, 'messages' => $messages, 'opts' => $opts];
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

    /** The operator's search 52a7da2e03f4deb1 as the setup read it (its kind, its place, its columns). */
    public static function tenders(string $objective = self::REQUEST, string $place = 'European Union', string $kind = 'public tender'): Dataset
    {
        return Dataset::fromArray([
            'id' => 'ds1', 'workspaceId' => 'w1', 'name' => 'x', 'templateKey' => 'custom', 'objective' => $objective,
            'providers' => [], 'dedupKey' => [], 'output' => [], 'status' => \App\Lib\Harvester\Domain\DatasetStatus::cases()[0]->value, 'stats' => [],
            'schema' => [['name' => 'tender_title', 'type' => 'text', 'required' => true, 'role' => 'identity'], ['name' => 'buyer', 'type' => 'text'],
                ['name' => 'estimated_value', 'type' => 'price'], ['name' => 'deadline', 'type' => 'date'], ['name' => 'link', 'type' => 'url']],
            'sources' => ['entity_type' => $kind, 'serp_lang' => 'en', 'serp_location' => $place, 'engine' => 'v2'],
            'budget' => ['max_credits' => 800, 'max_rows' => 30],
        ]);
    }

    public function test_off_the_prompt_the_schema_and_the_plan_are_byte_for_byte_as_they_were(): void
    {
        // The constants as recorded answers were asked with (their bytes before data_apis, as PlannerCrawlTest pins them).
        $this->assertSame('1586cf34f13eba4391d2d6ee7c75ba0d98c34b904ea063f01790bce2114dc15c', hash('sha256', SourcePlanPrompt::SYSTEM));
        $this->assertSame('c58fc6f4de693e402fc1b16af0a6354adada2b36483f4af78e7d72669040fdf7', hash('sha256', (string) json_encode(SourcePlanPrompt::SCHEMA)));
        $this->assertSame([], self::arsenal()->forSearch(self::tenders())->dataApis());

        $llm = self::model(self::ANSWER);
        $body = (new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal()))->draft(self::tenders());
        $asked = $llm->asked[0];
        $this->assertSame(SourcePlanPrompt::SCHEMA, $asked['schema']);
        $this->assertSame(str_replace('MAX_ACTIONS', (string) \App\Lib\Engine\Thresholds::get('plan.max_actions'), SourcePlanPrompt::SYSTEM), $asked['messages'][0]['content']);
        $this->assertStringNotContainsString('DATA APIS', $asked['messages'][1]['content']);
        $this->assertArrayNotHasKey('data_apis', $body);
        $this->assertSame(['web_search', 'site_web_search'], array_column($body['v2']['actions'], 'tool'), 'a data API in an answer is left out as an unknown tool is');

        // On, for a request no data API fits: asked exactly as off.
        $this->on();
        $again = self::model(self::ANSWER);
        $dentists = self::tenders('Dentist practices in Casablanca with name, phone and address', 'Morocco', 'dentist practice');
        (new SourcePlanDrafter($again, 'm', self::fallback(), self::arsenal()))->draft($dentists);
        $this->parked([], [DataApis::SWITCH, ...self::OTHERS]);
        $off = self::model(self::ANSWER);
        (new SourcePlanDrafter($off, 'm', self::fallback(), self::arsenal()))->draft($dentists);
        $this->assertSame([$off->asked[0]['schema'], $off->asked[0]['messages']], [$again->asked[0]['schema'], $again->asked[0]['messages']]);
    }

    public function test_on_only_the_apis_that_fit_the_request_are_listed_with_what_one_record_is_its_cost_fields_and_filters(): void
    {
        $this->on();
        $a = self::arsenal()->forSearch(self::tenders());
        $this->assertSame(['ted'], array_map(static fn($x): string => $x->id(), $a->dataApis()));
        $text = $a->promptText();
        $this->assertStringContainsString("\n\nDATA APIS (data_api: records of one kind, structured, read with no page and no AI; only these):\n- ted: TED, Tenders Electronic Daily", $text);
        $this->assertStringContainsString("  - buyer_country: the buyer's country: country names or two-letter codes, or a group of countries (European Union) (a list)", $text);
        $this->assertLessThan(strpos($text, 'SITES WITH THEIR OWN SEARCH') ?: PHP_INT_MAX, strpos($text, 'DATA APIS'), 'after the tools, before the sites');

        // The request's words fit it, in its own language, its kind of row too; a place outside its coverage does not; a kind that is no notice's does not.
        $this->assertCount(1, self::arsenal()->forSearch(self::tenders('Licitaciones públicas abiertas en España para servicios de limpieza', 'Spain', ''))->dataApis());
        $this->assertCount(1, self::arsenal()->forSearch(self::tenders('Open calls in Ireland for cloud hosting', 'Ireland', 'public procurement notice'))->dataApis());
        $this->assertSame([], self::arsenal()->forSearch(self::tenders('Open public tenders for IT services in Canada', 'Canada'))->dataApis());
        $this->assertSame([], self::arsenal()->forSearch(self::tenders('SaaS companies with a free plan in Europe', 'Europe', 'SaaS company'))->dataApis());

        $llm = self::model(self::ANSWER);
        (new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal()))->draft(self::tenders());
        [$schema, $messages] = [$llm->asked[0]['schema'], $llm->asked[0]['messages']];
        $this->assertStringContainsString("Each action is one tool on one target:\n" . SourcePlanPrompt::DATA_API_STEP . '   - web_search, maps_search', $messages[0]['content']);
        $item = $schema['properties']['actions']['items']['properties'];
        $this->assertSame([...SourcePlanPrompt::SCHEMA['properties']['actions']['items']['properties']['tool']['enum'], 'data_api'], $item['tool']['enum']);
        $this->assertSame(['tool', 'query', 'site', 'url', 'api', 'filters', 'language', 'place', 'role', 'fallback', 'named', 'why'], array_keys($item));
        $this->assertSame(['type' => 'object'], $item['filters']);
    }

    public function test_the_plan_keeps_the_api_with_its_filters_checked_ranked_first_and_the_web_actions_too(): void
    {
        $this->on();
        $body = (new SourcePlanDrafter(self::model(self::ANSWER), 'm', self::fallback(), self::arsenal()))->draft(self::tenders());
        $filters = ['classification' => ['72'], 'buyer_country' => DataApiToolTest::FILTERS['buyer_country'], 'deadline' => ['from' => '2027-02-01'], 'notice_type' => ['call_for_tenders']];
        $label = 'TED: classification 72; buyer country 27 countries; deadline from 2027-02-01; notice type call_for_tenders';
        $this->assertSame([['api' => 'ted', 'filters' => $filters, 'label' => $label, 'why' => 'TED holds the EU\'s calls for tenders as records']], $body['data_apis']);
        $this->assertSame(['data_api', 'web_search', 'site_web_search'], array_column($body['v2']['actions'], 'tool'), 'first: free and structured; the web actions kept');
        $this->assertSame(['tool' => 'data_api', 'api' => 'ted', 'filters' => $filters, 'query' => $label, 'why' => 'TED holds the EU\'s calls for tenders as records'], $body['v2']['actions'][0]);
        $this->assertContains('TED: left out the filter value_min (it has no such filter; its filters: classification, buyer_country, deadline, published, notice_type, text)', $body['v2']['notes']);
        $this->assertSame(['IT services tender 2027 public buyer', 'site:ted.europa.eu IT services contract notice 2027'], $body['queries']);

        // What the pass reads: the same action, ranked by the plan.
        $this->on();
        $planned = DataApiTool::planned($body);
        $this->assertSame([['api' => 'ted', 'filters' => $filters, 'label' => $label, 'why' => 'TED holds the EU\'s calls for tenders as records']], $planned);
        $cursor = DataApiTool::cursor(DataApis::installed()->get('ted'), $planned[0]['filters']);
        $this->assertSame(0, PlanPriors::fromPlanBody($body)->rank($cursor), 'the action model knows its rank');
        $this->assertSame(DataApiTool::actionKey('ted', $filters), PlanPriors::actionKey($body['v2']['actions'][0]));

        // The plan card lists it, its filters in words, and may remove it.
        $lines = (new PlanSources(ToolCatalog::fromParts(null, ToolCatalog::curatedFile()), 10))->of($body);
        $this->assertSame('data_api:ted', $lines[0]['tool']);
        // At its call's price as the edition says it: hosted here (5 credits a call, the overlay's), free in the public tree.
        $price = \App\Lib\Edition\Extensions::billing()->dataApiPrice(DataApis::installed()->get('ted'))->short();
        $this->assertSame(\App\Lib\Account\Edition::isHosted() ? '5 credits a call' : 'free', $price);
        $this->assertSame('TED, data API (' . $price . '): classification 72 · buyer country 27 countries · deadline from 2027-02-01 · notice type call_for_tenders', PlanSources::text($lines[0]));
        $this->assertSame(['part' => 'sites', 'fields' => ['op' => 'remove', 'kind' => 'data_api', 'value' => DataApiTool::actionKey('ted', $filters)]], $lines[0]['remove']);
    }

    public function test_an_api_not_listed_or_one_without_a_filter_it_needs_is_left_out_saying_why_and_a_plan_keeps_at_most_three(): void
    {
        $this->on();
        $check = static function (array ...$apis): array {
            $c = new PlanCheck(self::arsenal()->forSearch(self::tenders()), 40);
            $answer = self::ANSWER;
            $answer['actions'] = [$answer['actions'][0], ...array_map(static fn(array $a): array => ['tool' => 'data_api', 'why' => 'w'] + $a, $apis)];
            $plan = $c->check(SourcePlan::fromAnswer($answer), self::REQUEST);
            return [array_values(array_filter($plan->actions, static fn(array $a): bool => $a['tool'] === 'data_api')), $c->notes()];
        };
        [$kept, $notes] = $check(['api' => 'openalex', 'filters' => ['text' => 'cloud']]);
        $this->assertSame([[], ['Left out the data API openalex: not one listed for this search']], [$kept, $notes]);
        [$kept, $notes] = $check(['api' => 'ted', 'filters' => ['deadline' => ['from' => '2027-02-01']]]);
        $this->assertSame([[], ['Left out TED: a request to it needs one of its filters classification, buyer_country, text']], [$kept, $notes]);
        [$kept, $notes] = $check(['api' => 'TED', 'filters' => ['classification' => '72']], ['api' => 'ted', 'filters' => ['classification' => '48']],
            ['api' => 'ted', 'filters' => ['classification' => '30']], ['api' => 'ted', 'filters' => ['classification' => '32']], ['api' => 'ted', 'filters' => ['classification' => ['72000000']]]);
        $this->assertSame([['72'], ['48'], ['30']], array_map(static fn(array $a): array => $a['filters']['classification'], $kept), 'a duplicate goes; at most data_api.max_actions');
        $this->assertSame(['Left out TED: classification 32: at most 3 data API actions a plan'], $notes, 'a duplicate goes before it counts');

        // A plan of a data API alone still gets a plain web search, on the request's own words.
        $c = new PlanCheck(self::arsenal()->forSearch(self::tenders()), 40);
        $plan = $c->check(SourcePlan::fromAnswer(['one_row' => 'an open IT tender', 'named' => [], 'actions' => [self::ANSWER['actions'][1]]]), self::REQUEST);
        $this->assertSame(['data_api', 'web_search'], array_column($plan->actions, 'tool'));
        $this->assertSame('an open IT tender', $plan->actions[1]['query'], 'never the filters\' label as search words');
    }
}
