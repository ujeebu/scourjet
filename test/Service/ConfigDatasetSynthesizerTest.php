<?php
namespace App\Test\Service;

use App\Lib\Harvester\ConfigSynthesizer;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Service\ConfigDatasetSynthesizer;
use App\Lib\Harvester\Validators\RequestRanges;
use PHPUnit\Framework\TestCase;

class ConfigDatasetSynthesizerTest extends TestCase
{
    private function synthesized(array $config): array
    {
        $llm = (new FakeLlm())->pushExtract($config);
        return (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('Things in a place with phone and website', null);
    }

    private function config(array $schema, array $sources = []): array
    {
        return [
            'objective' => 'Things in a place', 'schema' => $schema,
            'sources' => array_replace(['mode' => 'search', 'search_terms' => ['things place']], $sources),
            'dedup_key' => ['name'],
        ];
    }

    /**
     * A row missing a wanted contact field (e.g. website) must be kept and shown as incomplete,
     * not dropped: only identity fields gate a row. "with phone and website" means wanted columns.
     */
    public function test_only_identity_fields_stay_required(): void
    {
        $out = $this->synthesized($this->config([
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'required' => true, 'role' => 'contact'],
            ['name' => 'website', 'type' => 'url', 'required' => true, 'role' => 'contact'],
        ]));
        $req = array_column($out['schema'], 'required', 'name');
        $this->assertTrue($req['name'] ?? false);
        $this->assertFalse($req['phone'] ?? false);
        $this->assertFalse($req['website'] ?? false);
    }

    public function test_what_one_row_is_and_the_words_sources_use_for_it_are_kept_in_the_sources(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->config([['name' => 'name', 'type' => 'string', 'role' => 'identity']],
            ['entity_type' => 'video channel', 'entity_plural' => 'channels', 'entity_synonyms' => ['creators', 'shows', 'hosts', 'more']]));
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('Things in a place', null);

        $this->assertSame('video channel', $out['sources']['entity_type'] ?? null);
        $this->assertSame(['channels', 'creators', 'shows', 'hosts'], $out['sources']['entity_terms'] ?? null);
        $this->assertArrayNotHasKey('entity_plural', $out['sources']);
        $this->assertStringContainsString('never one whose results are another kind of item than entity_type', $llm->promptText(0));
    }

    /** A recorded draft (test/fixtures/drafts): the drafter's config as a stored search kept it. */
    private static function recorded(string $name): array
    {
        return (array) json_decode((string) file_get_contents(dirname(__DIR__) . "/fixtures/drafts/$name.json"), true)['draft'];
    }

    public function test_the_drafters_schema_declares_what_one_row_is_and_its_words_per_language_as_required_in_the_sources(): void
    {
        $llm = (new FakeLlm())->pushExtract(self::recorded('dentists-with-entity-type'));
        (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('Collect dentists operating in Morocco', null);
        $sources = $llm->calls[0]['schema']['properties']['sources'];
        $this->assertSame(['entity_type', 'terms'], $sources['required'] ?? null);
        $this->assertSame(['entity_type', 'entity_plural', 'entity_synonyms', 'terms'], array_keys($sources['properties'] ?? []));
        $this->assertSame(['language', 'subject', 'entity'], $sources['properties']['terms']['items']['required'] ?? null);
    }

    public function test_a_recorded_draft_that_says_what_one_row_is_is_kept_as_it_was_with_no_second_call(): void
    {
        $llm = (new FakeLlm())->pushExtract(self::recorded('dentists-with-entity-type'));
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('Collect dentists operating in Morocco', null);
        $this->assertCount(1, $llm->calls);
        $this->assertSame('dentist', $out['sources']['entity_type'] ?? null);
        $this->assertSame(['dentists', 'dental practitioner', 'dentiste', 'dental clinic'], $out['sources']['entity_terms'] ?? null);
        $this->assertArrayNotHasKey('entity_type_repair', $out['sources']);
    }

    public function test_a_recorded_draft_with_no_entity_type_has_it_asked_alone_and_gets_every_languages_entity_words(): void
    {
        // The dentists canary's draft (ff509f01737cc7b5, en fr ar): terms per language, no entity_type.
        $llm = (new FakeLlm())->pushExtract(self::recorded('dentists-three-languages-no-entity-type'))
            ->pushExtract(['entity_type' => 'dentist', 'entity_plural' => 'dentists', 'entity_synonyms' => ['dental clinic']]);
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('Collect dentists operating in Morocco', null);

        $this->assertCount(2, $llm->calls, 'asked once more, for what one row is alone');
        $this->assertSame(['entity_type'], $llm->calls[1]['schema']['required'] ?? null);
        $this->assertStringContainsString('Collect dentists operating in Morocco', $llm->lastUserMessage());
        $this->assertSame(['dentist', 'asked'], [$out['sources']['entity_type'] ?? null, $out['sources']['entity_type_repair'] ?? null]);
        $this->assertSame(['dentists', 'dental clinic', 'dentist', 'dentiste', 'طبيب أسنان'], $out['sources']['entity_terms'] ?? null,
            "the French and Arabic nouns reach the kind matching (before: none, the plan's English terms only)");
    }

    public function test_a_draft_that_puts_what_one_row_is_beside_its_sources_has_it_lifted_in(): void
    {
        $draft = self::recorded('iphone-no-entity-type');
        $draft['entity_type'] = 'iPhone 17 Pro price listing';
        $draft['entity_plural'] = 'price listings';
        $llm = (new FakeLlm())->pushExtract($draft);
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('Collect prices of the iPhone 17 Pro 256 GB', null);
        $this->assertCount(1, $llm->calls);
        $this->assertSame(['iPhone 17 Pro price listing', ['price listings'], 'lifted'],
            [$out['sources']['entity_type'] ?? null, $out['sources']['entity_terms'] ?? null, $out['sources']['entity_type_repair'] ?? null]);
    }

    public function test_a_draft_that_says_what_one_row_is_nowhere_is_marked_so_and_runs_on_the_planners_type(): void
    {
        $llm = (new FakeLlm())->pushExtract(self::recorded('iphone-no-entity-type'));   // the repair call answers nothing
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('Collect prices of the iPhone 17 Pro 256 GB', null);
        $this->assertSame('missing', $out['sources']['entity_type_repair'] ?? null);
        $this->assertArrayNotHasKey('entity_type', $out['sources']);
    }

    public function test_a_drafted_site_search_on_a_host_with_no_known_site_search_is_searched_on_the_web_and_said(): void
    {
        // The papers canary's draft on f5e62b9: pubmed, scholar and arxiv site searches, each "no site search for <host>" when it ran.
        $k = \App\Lib\Harvester\Knowledge\UjeebuKnowledge::fromDir(dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu');
        $draft = self::recorded('papers-site-searches-unknown-hosts');
        $draft['sources']['entity_type'] = 'peer-reviewed paper';
        $llm = (new FakeLlm())->pushExtract($draft);
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm'), null, $k))->synthesize('Collect peer-reviewed papers on solid-state batteries', null);

        $this->assertArrayNotHasKey('site_searches', $out['sources'], 'none would run');
        $this->assertSame(['site:pubmed.ncbi.nlm.nih.gov solid-state batteries 2025 2026', 'site:scholar.google.com solid-state batteries 2025 2026',
            'site:arxiv.org solid-state batteries year:2025 OR year:2026'], array_slice($out['sources']['search_terms'], -3));
        $this->assertSame(['pubmed.ncbi.nlm.nih.gov', 'scholar.google.com', 'arxiv.org'], array_column($out['sources']['site_searches_as_queries'] ?? [], 'site'));
        $this->assertSame('no known site search for arxiv.org', $out['sources']['site_searches_as_queries'][2]['why']);
    }

    /** A drafted board search on a word of the subject (company=php for remote PHP jobs) is searched on the web, and said. */
    public function test_a_drafted_board_search_on_a_word_of_the_subject_is_searched_on_the_web_and_said(): void
    {
        $k = \App\Lib\Harvester\Knowledge\UjeebuKnowledge::fromDir(dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu');
        $llm = (new FakeLlm())->pushExtract(['objective' => 'Remote PHP jobs', 'schema' => [['name' => 'job_title', 'type' => 'string', 'role' => 'identity']],
            'sources' => ['entity_type' => 'remote PHP job', 'search_terms' => ['remote PHP jobs'], 'site_searches' => [
                ['site' => 'greenhouse.io', 'search' => ['company' => 'php']],
                ['site' => 'remoteok.com', 'search' => ['tag' => 'php']],
            ]]]);
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm'), null, $k))->synthesize("Remote PHP jobs that require a master's degree", null);

        $this->assertSame([['site' => 'remoteok.com', 'search' => ['tag' => 'php']]], $out['sources']['site_searches']);
        $this->assertSame(['remote PHP jobs', 'site:greenhouse.io php'], $out['sources']['search_terms']);
        $this->assertSame([['site' => 'greenhouse.io', 'query' => 'site:greenhouse.io php',
            'why' => 'site search greenhouse.io: company=php names one specific company the request does not name (a word of what it is about is no such name): searched on the web instead']],
            $out['sources']['site_searches_as_queries']);
    }

    public function test_the_constraints_stated_in_words_are_kept_on_the_schemas_own_columns(): void
    {
        $config = $this->config([['name' => 'tender_title', 'type' => 'string', 'role' => 'identity'], ['name' => 'closing_date', 'type' => 'date', 'role' => 'value']]);
        $config['constraints'] = [
            ['column' => 'closing_date', 'comparison' => 'at_least', 'bound' => 'run_date'],
            ['column' => 'closing_date', 'comparison' => 'sometime', 'bound' => 'run_date'],
            ['column' => 'deadline', 'comparison' => 'at_least', 'bound' => 'run_date'],
        ];
        $llm = (new FakeLlm())->pushExtract($config);
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('Open tenders', null);
        $this->assertSame([['column' => 'closing_date', 'comparison' => 'at_least', 'bound' => 'run_date']], $out['sources']['constraints'] ?? null);
        $this->assertStringContainsString('constraints', $llm->promptText(0));
        $this->assertStringContainsString('run_date-30d', $llm->promptText(0));
    }

    public function test_two_user_columns_written_in_arabic_stay_two_columns_with_their_types(): void
    {
        // Before, every Arabic or Japanese column name keyed to "": all of them took the first drafted column.
        $llm = (new FakeLlm())->pushExtract($this->config([
            ['name' => 'الاسم', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'الهاتف', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'العنوان', 'type' => 'string', 'role' => 'contact'],
        ]));
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('أطباء الأسنان في الرباط', null, ['الاسم', 'الهاتف', 'العنوان']);

        $this->assertSame(['الاسم' => 'string', 'الهاتف' => 'phone', 'العنوان' => 'string'], array_column($out['schema'], 'type', 'name'));
        $this->assertSame('identity', array_column($out['schema'], 'role', 'name')['الاسم']);
    }

    public function test_the_request_and_sources_languages_are_data_on_the_search(): void
    {
        $run = function (array $sources, string $request): array {
            $llm = (new FakeLlm())->pushExtract($this->config([['name' => 'name', 'type' => 'string', 'role' => 'identity']], $sources));
            return [(new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize($request, null)['sources'], $llm];
        };
        // As the drafter gives them, the search language among them.
        [$src, $llm] = $run(['request_language' => 'fr', 'languages' => ['fr', 'ar'], 'serp_lang' => 'fr'], 'Dentistes au Maroc');
        $this->assertSame(['fr', ['fr', 'ar']], [$src['request_language'], $src['languages']]);
        $this->assertStringContainsString('request_language', $llm->promptText(0));
        $this->assertStringContainsString('languages (array of BCP-47 codes', $llm->promptText(0));
        // None given: the request's script tells, the search language joins.
        [$src] = $run(['serp_lang' => 'fr'], 'أطباء الأسنان في المغرب');
        $this->assertSame(['ar', ['ar', 'fr']], [$src['request_language'], $src['languages']]);
        [$src] = $run(['serp_lang' => 'ja'], '東京の歯医者');
        $this->assertSame(['ja', ['ja']], [$src['request_language'], $src['languages']]);
        // An English request: English, as its search was.
        [$src] = $run([], 'Dentists in Morocco with phone');
        $this->assertSame(['en', ['en']], [$src['request_language'], $src['languages']]);
    }

    /**
     * The operator's search 52a7da2e03f4deb1 (IT tenders "issued by public buyers in EU countries"): drafted with the place
     * "European Union" and English only, its sources were searched and read in English. A place that is a group of countries
     * is read in its countries' main languages after the request's own (parked: multi_country_reading); the request's
     * language stays the search language.
     */
    public function test_a_place_that_is_a_group_of_countries_is_read_in_its_countries_languages_behind_its_switch(): void
    {
        $run = function (array $sources, string $request): array {
            $llm = (new FakeLlm())->pushExtract($this->config([['name' => 'tender_title', 'type' => 'string', 'role' => 'identity']], $sources));
            return [(new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize($request, null)['sources'], $llm];
        };
        $eu = ['serp_location' => ['European Union'], 'serp_lang' => 'en', 'request_language' => 'en', 'languages' => ['en']];
        $request = 'Open public tenders for IT services issued by public buyers in EU countries';
        $was = getenv('SJ_PARKED_ON');
        $wasOff = getenv('SJ_PARKED_OFF');
        try {
            putenv('SJ_PARKED_ON');
            putenv('SJ_PARKED_OFF=multi_country_reading');   // on as committed: off here first
            [$src, $llm] = $run($eu, $request);
            $this->assertSame(['en'], $src['languages'], 'off: as the draft gave them');
            $this->assertStringNotContainsString(ConfigSynthesizer::GROUP_LANGUAGES, $llm->promptText(0), 'off: the prompt as it was');

            putenv('SJ_PARKED_OFF');
            putenv('SJ_PARKED_ON=multi_country_reading');
            [$src, $llm] = $run($eu, $request);
            $this->assertSame(['en', 'de', 'fr', 'it', 'es', 'pl', 'nl', 'ro'], $src['languages'], 'the request\'s own, then the group\'s, the most written first, eight in all');
            $this->assertSame(['en', 'en'], [$src['serp_lang'], $src['request_language']], 'the search language is the request\'s');
            $this->assertStringContainsString(ConfigSynthesizer::GROUP_LANGUAGES, $llm->promptText(0), 'the drafter is told, so its terms come in each');
            [$src] = $run(['serp_location' => 'Nordics', 'serp_lang' => 'de', 'request_language' => 'de', 'languages' => ['de', 'en']], 'Saunahersteller in den nordischen Ländern');
            $this->assertSame(['de', 'sv', 'no', 'da', 'fi', 'is'], $src['languages'], 'a group of the data\'s own; the draft\'s English is no language of its countries');
            [$src] = $run(['serp_location' => 'EU countries', 'serp_lang' => 'fr', 'request_language' => 'en', 'languages' => ['en']], $request);
            $this->assertSame(['en', 'de', 'fr', 'it', 'es', 'pl', 'nl', 'ro'], $src['languages']);
            [$src] = $run(['serp_location' => 'EU', 'serp_lang' => 'sl', 'request_language' => 'en', 'languages' => ['en']], $request);
            $this->assertSame(['en', 'de', 'fr', 'it', 'es', 'pl', 'nl', 'sl'], $src['languages'], 'the search language kept among them, in the last place');
            // One country, a city or no place: the draft's languages stand.
            [$src] = $run(['serp_location' => 'Lisbon, Portugal', 'serp_lang' => 'pt', 'request_language' => 'en', 'languages' => ['en', 'pt']], 'Coworking spaces in Lisbon');
            $this->assertSame(['en', 'pt'], $src['languages']);
            [$src] = $run(['request_language' => 'en', 'languages' => ['en']], 'Personal finance YouTube channels');
            $this->assertSame(['en'], $src['languages']);
        } finally {
            putenv($was === false ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $was);
            putenv($wasOff === false ? 'SJ_PARKED_OFF' : 'SJ_PARKED_OFF=' . $wasOff);
        }
    }

    public function test_the_subject_and_entity_terms_per_language_are_data_and_reach_the_entity_terms_of_a_search_not_in_english(): void
    {
        $run = function (array $sources, string $request): array {
            $llm = (new FakeLlm())->pushExtract($this->config([['name' => 'nom', 'type' => 'string', 'role' => 'identity']], $sources));
            return [(new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize($request, null)['sources'], $llm];
        };
        $terms = [['language' => 'fr', 'subject' => ['chaîne', 'finances personnelles'], 'entity' => ['chaîne YouTube', 'chaînes YouTube']],
            ['language' => 'en', 'subject' => ['personal finance'], 'entity' => ['channel', 'channels']], ['language' => '', 'subject' => ['x']], 'not a term'];
        [$src, $llm] = $run(['request_language' => 'fr', 'languages' => ['fr', 'en'], 'entity_type' => 'chaîne YouTube', 'entity_plural' => 'chaînes', 'terms' => $terms],
            'Chaînes YouTube de finances personnelles');
        $this->assertSame([['language' => 'fr', 'subject' => ['chaîne', 'finances personnelles'], 'entity' => ['chaîne YouTube', 'chaînes YouTube']],
            ['language' => 'en', 'subject' => ['personal finance'], 'entity' => ['channel', 'channels']]], $src['terms'], 'a term with no language, or no term, is left out');
        $this->assertSame(['chaînes', 'chaîne YouTube', 'chaînes YouTube', 'channel', 'channels'], $src['entity_terms'], 'the entity\'s words in every language');
        $this->assertStringContainsString('terms (array of {language, subject, entity}', $llm->promptText(0));
        // A search wholly in English keeps its entity terms as before.
        [$src] = $run(['request_language' => 'en', 'languages' => ['en'], 'entity_type' => 'channel', 'entity_plural' => 'channels',
            'terms' => [['language' => 'en', 'subject' => ['finance'], 'entity' => ['creator']]]], 'Personal finance YouTube channels');
        $this->assertSame(['channels'], $src['entity_terms']);
    }

    public function test_a_stated_condition_with_no_column_is_refused_and_said_never_dropped_unseen(): void
    {
        // "65-inch OLED TVs released in 2026" drafted with no release year column: the condition has nothing to apply to.
        $config = $this->config([['name' => 'model', 'type' => 'string', 'role' => 'identity'], ['name' => 'screen_size', 'type' => 'string']]);
        $config['constraints'] = [['column' => 'release_year', 'comparison' => 'at_least', 'bound' => '2026'], ['column' => 'release_year', 'comparison' => 'at_most', 'bound' => '2026']];
        $llm = (new FakeLlm())->pushExtract($config);
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('65-inch OLED TVs released in 2026', null);

        $this->assertArrayNotHasKey('constraints', $out['sources']);
        $this->assertSame([
            ['column' => 'release_year', 'comparison' => 'at_least', 'bound' => '2026', 'why' => RequestRanges::NO_COLUMN],
            ['column' => 'release_year', 'comparison' => 'at_most', 'bound' => '2026', 'why' => RequestRanges::NO_COLUMN],
        ], $out['sources']['constraints_refused'] ?? null);
        $this->assertStringContainsString('needs a column of the schema to apply to', $llm->promptText(0), 'the drafter is told to give every stated condition its column');
        $this->assertStringContainsString('add that column to the schema', $llm->promptText(0));
    }

    public function test_a_condition_given_its_own_column_is_a_range_of_the_search(): void
    {
        $config = $this->config([['name' => 'model', 'type' => 'string', 'role' => 'identity'], ['name' => 'release_year', 'type' => 'number']]);
        $config['constraints'] = [['column' => 'release_year', 'comparison' => 'at_least', 'bound' => '2026'], ['column' => 'release_year', 'comparison' => 'at_most', 'bound' => '2026']];
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer((new FakeLlm())->pushExtract($config), 'm')))->synthesize('65-inch OLED TVs released in 2026', null);

        $this->assertArrayNotHasKey('constraints_refused', $out['sources']);
        $this->assertSame(['release_year' => ['min' => 2026, 'max' => 2026]], array_map(static fn(array $r): array => array_map('intval', array_intersect_key($r, ['min' => 1, 'max' => 1])),
            RequestRanges::of($out['objective'], $out['schema'], $out['sources']['constraints'])));
    }

    public function test_a_drafted_rule_its_own_examples_fail_is_set_aside_before_any_search(): void
    {
        // A rule that would empty the column it was written for ("must contain 'store'" on retailer
        // names) is caught at plan time, by the column's own example values.
        $llm = (new FakeLlm())->pushExtract($this->config([
            ['name' => 'retailer_name', 'type' => 'string', 'role' => 'identity', 'rules' => ['contains' => 'store'], 'examples' => ['Alpha Outlet', 'Beta Store']],
            ['name' => 'price', 'type' => 'price', 'rules' => ['min' => 0], 'examples' => ['$999', '£1,049']],
        ]));
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('Prices at retailers', null);

        $byName = array_column($out['schema'], null, 'name');
        $this->assertArrayNotHasKey('rules', $byName['retailer_name']);
        $this->assertSame([['rules' => ['contains' => 'store'], 'why' => 'the column\'s own example "Alpha Outlet" fails it']], $byName['retailer_name']['rules_off'] ?? null);
        $this->assertSame(['min' => 0], $byName['price']['rules'] ?? null);
        $this->assertStringContainsString('every rule must accept both', $llm->promptText(0));
    }

    public function test_the_item_a_request_names_gives_its_qualifiers_as_wanted_columns(): void
    {
        $config = $this->config([['name' => 'retailer', 'type' => 'string', 'role' => 'identity'], ['name' => 'price', 'type' => 'price']]);
        $config['item'] = ['name' => 'Phone X Pro', 'qualifiers' => [['name' => 'capacity', 'value' => '256 GB'], ['name' => 'condition', 'value' => 'new']]];
        $out = $this->synthesized($config);

        $this->assertSame(['name' => 'Phone X Pro', 'qualifiers' => ['capacity' => '256 GB', 'condition' => 'new']], $out['sources']['item'] ?? null);
        $this->assertSame(['retailer', 'price', 'capacity', 'condition'], array_column($out['schema'], 'name'));
        $this->assertFalse(array_column($out['schema'], 'required', 'name')['capacity'], 'wanted, not required');
    }

    public function test_first_field_stays_required_when_no_identity_role_is_set(): void
    {
        $out = $this->synthesized($this->config([
            ['name' => 'title', 'type' => 'string', 'required' => true],
            ['name' => 'price', 'type' => 'price', 'required' => true],
        ]));
        $req = array_column($out['schema'], 'required', 'name');
        $this->assertTrue($req['title'] ?? false);
        $this->assertFalse($req['price'] ?? false);
    }

    /** Maps joins web search at discovery time (SerpQueriesStrategy); the synthesizer keeps the type as chosen. */
    public function test_maps_search_type_is_kept_as_an_additional_input(): void
    {
        $out = $this->synthesized($this->config(
            [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            ['serp_search_type' => 'maps'],
        ));
        $this->assertSame('maps', $out['sources']['serp_search_type'] ?? null);
    }

    public function test_hosts_blocked_for_scraping_are_never_planned(): void
    {
        $k = \App\Lib\Harvester\Knowledge\UjeebuKnowledge::fromDir(__DIR__ . '/../fixtures/knowledge/bundle');
        $llm = (new FakeLlm())->pushExtract($this->config(
            [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity']],
            ['seed_urls' => ['https://www.ebay.com/b/x', 'https://ok.test/list'],
             'search_terms' => ['phones site:ebay.com', 'phones'],
             'site_searches' => [['site' => 'ebay.com', 'search' => ['q' => 'x']], ['site' => 'linkedin.com', 'search' => ['query' => 'x']]]],
        ));
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm'), null, $k))->synthesize('Things', null);
        $this->assertSame(['https://ok.test/list'], $out['sources']['seed_urls']);
        $this->assertSame(['phones'], $out['sources']['search_terms']);
        $this->assertSame([['site' => 'linkedin.com', 'search' => ['query' => 'x']]], $out['sources']['site_searches']);
    }

    public function test_synthesized_enum_rules_become_a_soft_hint(): void
    {
        $out = $this->synthesized($this->config([
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'location', 'type' => 'string', 'rules' => ['in' => ['United States', 'Canada', 'Remote'], 'contains' => ',']],
        ]));
        $loc = $out['schema'][1];
        $this->assertArrayNotHasKey('in', $loc['rules']);
        $this->assertSame(['United States', 'Canada', 'Remote'], $loc['rules']['hint']);
        $this->assertSame(',', $loc['rules']['contains']);
        // a value outside the hinted set is kept
        $v = (new \App\Lib\Harvester\Validators\RuleValidator($loc['rules']))->validate('Austin, TX');
        $this->assertTrue($v->valid);
    }

    public function test_required_columns_keep_their_names_and_order_and_the_first_is_the_identity(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->config([
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'validator' => 'phone:PT'],
            ['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true],
            ['name' => 'city', 'type' => 'string', 'role' => 'value'],
            ['name' => 'rating', 'type' => 'number', 'role' => 'value'],
        ]));
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))
            ->synthesize('Things in a place', null, ['Venue', 'City', 'Phone']);

        $this->assertSame(['Venue', 'City', 'Phone', 'rating'], array_column($out['schema'], 'name'), 'the user columns first, in order; the extra after');
        $by = array_column($out['schema'], null, 'name');
        $this->assertTrue($by['Venue']['required']);
        $this->assertSame('identity', $by['Venue']['role']);
        $this->assertSame('string', $by['Venue']['type'], 'a column the LLM did not match is a string');
        $this->assertSame('phone', $by['Phone']['type'], 'types come from the LLM for the columns it matched (case and spacing ignored)');
        $this->assertSame('phone:PT', $by['Phone']['validator']);
        $this->assertFalse($by['Phone']['required']);
        $this->assertSame('value', $by['City']['role']);
        $this->assertSame(['Venue'], $out['dedupKey'], 'the dedup key follows the identity');
        $this->assertStringContainsString('REQUIRED COLUMNS', $llm->lastUserMessage());
        $this->assertStringContainsString('"Venue","City","Phone"', $llm->lastUserMessage());
    }

    public function test_another_identity_from_the_llm_is_demoted_so_only_the_first_user_column_gates_rows(): void
    {
        $llm = (new FakeLlm())->pushExtract($this->config([
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'title', 'type' => 'string', 'role' => 'identity'],
        ]));
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('Things', null, ['Title', 'Name']);

        $req = array_column($out['schema'], 'required', 'name');
        $this->assertSame(['Title' => true, 'Name' => false], $req);
    }
}
