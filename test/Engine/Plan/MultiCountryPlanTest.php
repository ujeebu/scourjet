<?php

declare(strict_types=1);

namespace App\Test\Engine\Plan;

use App\Lib\Engine\Plan\{Arsenal, SiteLanguage, SourcePlanDrafter, SourcePlanPrompt};
use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Service\PlanDrafter;
use PHPUnit\Framework\TestCase;

/**
 * The operator's search 52a7da2e03f4deb1: open public tenders for IT services issued by public buyers in EU countries. Its
 * setup stored the place "European Union" and English only, so its plan searched the web in English with no country (answered
 * from the US) and searched national sites in English words. With multi_country_reading on, the plan's prompt names the
 * group's countries and their languages and asks for searches per country in its language, and a site of one country in its
 * language; the check notes a site searched in another language. The planner's answer here is faked (no live call).
 */
final class MultiCountryPlanTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    /** multi_country_reading is on as committed: each test starts with it off and turns it on (on()). */
    protected function setUp(): void { $this->clearSwitches(); $this->parked([], ['multi_country_reading']); }

    protected function tearDown(): void { $this->restoreSwitches(); }

    private function on(): void { $this->parked(['multi_country_reading']); }

    private static function model(array ...$answers): Llm
    {
        return new class ($answers) implements Llm {
            /** @var list<array> */
            public array $asked = [];
            public function __construct(private array $answers) {}
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                $this->asked[] = ['messages' => $messages, 'opts' => $opts];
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

    private const REQUEST = 'Open public tenders for IT services (CPV 72: software development, IT consulting, hosting/cloud, support, maintenance and systems '
        . 'integration) issued by public buyers in EU countries, with submission deadline on or after 1 February 2027; collect buyer, estimated value '
        . '(as stated in the notice, in the given currency, excluding VAT), deadline and link to the notice.';

    /** The search as its setup stored it (the place and languages of 52a7da2e03f4deb1). */
    private static function dataset(array $sources = []): Dataset
    {
        return Dataset::fromArray([
            'id' => 'ds-eu', 'workspaceId' => 'w1', 'name' => 'x', 'templateKey' => 'custom', 'objective' => self::REQUEST, 'providers' => [], 'dedupKey' => [],
            'output' => [], 'status' => \App\Lib\Harvester\Domain\DatasetStatus::cases()[0]->value, 'stats' => [],
            'schema' => [['name' => 'tender_title', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'buyer', 'type' => 'string'],
                ['name' => 'estimated_value', 'type' => 'price'], ['name' => 'deadline', 'type' => 'date'], ['name' => 'link', 'type' => 'url']],
            'sources' => $sources + ['entity_type' => 'tender notice', 'serp_location' => ['European Union'], 'serp_lang' => 'en', 'request_language' => 'en',
                'languages' => ['en'], 'constraints' => [['column' => 'deadline', 'comparison' => 'at_least', 'bound' => '2027-02-01']], 'engine' => 'v2'],
            'budget' => ['max_credits' => 800, 'max_rows' => 30],
        ]);
    }

    /** A plan as the prompt with the switch on asks for it: per country in its language, sites in theirs, one site left in English. */
    private const ANSWER = [
        'one_row' => 'an open public tender notice for IT services from a public buyer in an EU country',
        'named' => [],
        'actions' => [
            ['tool' => 'web_search', 'query' => 'Ausschreibung IT-Dienstleistungen Softwareentwicklung Angebotsfrist 2027', 'language' => 'de', 'place' => 'DE', 'why' => 'German buyers'],
            ['tool' => 'web_search', 'query' => 'appel d\'offres marché public prestations informatiques 2027', 'language' => 'fr', 'place' => 'FR', 'why' => 'French buyers'],
            ['tool' => 'web_search', 'query' => 'gara d\'appalto servizi informatici scadenza 2027', 'language' => 'it', 'place' => 'IT', 'why' => 'Italian buyers'],
            ['tool' => 'web_search', 'query' => 'licitación servicios informáticos plazo 2027', 'language' => 'es', 'place' => 'ES', 'why' => 'Spanish buyers'],
            ['tool' => 'web_search', 'query' => 'przetarg usługi informatyczne termin składania ofert 2027', 'language' => 'pl', 'place' => 'PL', 'why' => 'Polish buyers'],
            ['tool' => 'web_search', 'query' => 'EU public tender IT services CPV 72 deadline 2027', 'why' => 'notices in English'],
            ['tool' => 'site_web_search', 'site' => 'vergabe.example.de', 'query' => 'IT-Dienstleistungen Ausschreibung', 'language' => 'de', 'role' => 'lists_rows', 'fallback' => 'web_search', 'why' => 'a national platform'],
            ['tool' => 'site_web_search', 'site' => 'aanbesteding.example.nl', 'query' => 'IT services tender', 'role' => 'lists_rows', 'fallback' => 'web_search', 'why' => 'a national platform'],
        ],
        'notes' => ['open notices only'],
    ];

    public function test_off_the_prompt_and_the_plan_are_as_they_were(): void
    {
        $llm = self::model(self::ANSWER);
        $body = (new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal()))->draft(self::dataset());
        [$system, $user] = [$llm->asked[0]['messages'][0]['content'], $llm->asked[0]['messages'][1]['content']];
        $this->assertStringNotContainsString(SourcePlanPrompt::GROUP_HEADING, $user);
        $this->assertStringNotContainsString(SourcePlanPrompt::PLACE_RULES, $system);
        $this->assertStringContainsString("PLACE: European Union\nLANGUAGE OF THE SEARCH: en; languages of its sources: en", $user, 'what search 52a7da2e03f4deb1\'s planner was told');
        $this->assertSame([], array_filter($body['v2']['notes'], static fn(string $n): bool => str_contains($n, 'serves')));
    }

    public function test_on_the_planner_is_told_the_groups_countries_and_languages_and_asked_for_searches_per_country(): void
    {
        $this->on();
        $llm = self::model(self::ANSWER);
        (new SourcePlanDrafter($llm, 'm', self::fallback(), self::arsenal()))->draft(self::dataset());
        [$system, $user] = [$llm->asked[0]['messages'][0]['content'], $llm->asked[0]['messages'][1]['content']];
        $this->assertStringContainsString(SourcePlanPrompt::PLACE_RULES, $system);
        $this->assertStringContainsString("PLACE: European Union\n" . SourcePlanPrompt::GROUP_HEADING
            . ' Germany (DE: de); France (FR: fr); Italy (IT: it); Spain (ES: es); Poland (PL: pl); Romania (RO: ro); Netherlands (NL: nl); Belgium (BE: nl, fr, de);', $user);
        $this->assertStringContainsString('; and 15 more', $user, 'the twelve most populous named');
        $this->assertStringContainsString('Finland (FI: fi, sv)', SourcePlanPrompt::groupLine(['serp_location' => 'Nordics']));
        $this->assertNull(SourcePlanPrompt::groupLine(['serp_location' => 'Lisbon, Portugal']), 'one country: no group line');
    }

    public function test_on_the_plan_searches_each_country_in_its_place_and_language_and_notes_a_site_searched_in_another_language(): void
    {
        $this->on();
        $body = (new SourcePlanDrafter(self::model(self::ANSWER), 'm', self::fallback(), self::arsenal()))->draft(self::dataset());
        $this->assertContains(['query' => 'Ausschreibung IT-Dienstleistungen Softwareentwicklung Angebotsfrist 2027', 'params' => ['lang' => 'de', 'location' => 'DE']], $body['inputs']);
        $this->assertContains(['query' => 'przetarg usługi informatyczne termin składania ofert 2027', 'params' => ['lang' => 'pl', 'location' => 'PL']], $body['inputs']);
        $this->assertContains('EU public tender IT services CPV 72 deadline 2027', $body['queries'], 'in the request\'s language with no place: the pass runs it in the group\'s English-writing member');
        $this->assertContains('site:vergabe.example.de IT-Dienstleistungen Ausschreibung', $body['queries']);
        $this->assertContains('site:aanbesteding.example.nl IT services tender', $body['queries'], 'a preference: noted, never dropped');
        $this->assertContains('aanbesteding.example.nl serves NL: its search words are in en, its pages in nl (words in its language would find more)', $body['v2']['notes']);
        $this->assertSame([], array_filter($body['v2']['notes'], static fn(string $n): bool => str_contains($n, 'vergabe.example.de')), 'in its language: nothing to note');
    }

    public function test_a_site_of_one_country_is_searched_in_its_countrys_languages(): void
    {
        $this->assertSame(['country' => 'DE', 'languages' => ['de']], SiteLanguage::of('www.vergabe.example.de'));
        $this->assertSame(['country' => 'BE', 'languages' => ['nl', 'fr', 'de']], SiteLanguage::of('publicprocurement.example.be'));
        $this->assertNull(SiteLanguage::of('tenders.example.com'), 'a generic domain serves no one country');
        $this->assertNull(SiteLanguage::of('notices.example.eu'));
        $web = ['tool' => 'site_web_search', 'site' => 'example.be', 'query' => 'marchés publics informatique', 'language' => 'fr'];
        $this->assertNull(SiteLanguage::mismatch($web, 'en'), 'French on a Belgian site');
        $this->assertSame('en', SiteLanguage::mismatch(['language' => ''] + $web, 'en')['used'], 'no language of its own: the search\'s');
        $this->assertSame('example.de', SiteLanguage::mismatch(['tool' => 'site_search:example.de', 'site' => 'example.de', 'query' => 'IT'], 'en')['site'], 'a site\'s own search as the plan ranks it');
        $this->assertSame('example.nl', SiteLanguage::mismatch(['tool' => 'site_web_search', 'query' => 'site:example.nl IT services'], 'en')['site'], 'the site from its query');
        $this->assertNull(SiteLanguage::mismatch(['tool' => 'web_search', 'query' => 'IT services', 'place' => 'NL'], 'en'), 'a plain web search is no site\'s');
    }
}
