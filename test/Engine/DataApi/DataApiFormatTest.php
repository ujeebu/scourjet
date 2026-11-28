<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, ApiTerms, DataApis, DataUse, Filters, RecordMapper, ShareAlike};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * The small, generic additions to format 1 the second batch of APIs needs (docs/data-apis.md, "Format additions"), each on a
 * description made for the test:
 * - phone and email fields, only an organisation's published business contact (`contact: organisation`), an email only a role
 *   mailbox (info@, contact@: never a person's), each left out when the record's opt-out flag says so (`suppress_when`);
 * - records the description drops (`record.drop`: a masked person, a unit that opposes prospecting), with the reason;
 * - a share-alike licence (`terms.share_alike`), shown with its attribution in the cell and the exports, and a column whose
 *   values mix it with other sources' marked;
 * - an age limit in hours (`terms.max_age_hours`) beside days;
 * - an answer that holds all its records (`paging.style: none`), a token the first page sends (`paging.first_token`);
 * - a multi-line query template (`request.templates`, a SPARQL query: its braces are the query's own), a filter's group
 *   written where it says and left out where none filled it;
 * - countries written in English (`code: english`, with the API's own names), codes upper-cased and rewritten;
 * - an API offered only to a search that names a place it covers (`coverage.place_required`);
 * - a field a sold dataset may not carry (`no_resale`), HTML text read as its words (`html`).
 */
final class DataApiFormatTest extends TestCase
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

    /** A small description of an organisations API, with what a test adds. @param array<string, mixed> $with */
    private static function desc(array $with = []): array
    {
        $d = [
            'format' => 1, 'id' => 'orgs', 'version' => '1.0.0', 'owner' => 'tests', 'name' => 'Orgs', 'title' => 'a test registry',
            'record' => ['kind' => 'an organisation', 'id' => 'id', 'page' => 'https://orgs.example.test/{id}', 'identity' => 'name'],
            'fits' => ['words' => ['organisations']],
            'request' => ['method' => 'GET', 'url' => 'https://api.orgs.example.test/search', 'params' => ['q' => '{query}', 'page' => '{page}'], 'query' => ['join' => ' ']],
            'response' => ['records' => 'items'],
            'filters' => ['text' => ['type' => 'text', 'clause' => '{value}']],
            'fields' => [
                'name' => ['from' => ['name'], 'type' => 'text', 'columns' => ['name', 'organisation']],
                'phone' => ['from' => ['phone'], 'type' => 'phone', 'contact' => 'organisation', 'columns' => ['phone', 'telephone'], 'suppress_when' => ['no_marketing' => [true]]],
                'email' => ['from' => ['email'], 'type' => 'email', 'contact' => 'organisation', 'columns' => ['email', 'e-mail'], 'suppress_when' => ['no_marketing' => [true]]],
            ],
            'terms' => ['checked' => 'test', 'max_age_days' => null, 'attribution' => null, 'no_resale' => false],
        ];
        return array_replace_recursive($d, $with);
    }

    private static function refused(array $d, string $why): void
    {
        try {
            ApiDescription::fromArray($d);
            self::fail('refused: ' . $why);
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($why, $e->getMessage());
        }
    }

    /** @param array<string, mixed> $fields @param array<string, mixed> $sources */
    private static function row(string $id, array $fields, array $sources): DatasetRow
    {
        return new DatasetRow(id: $id, datasetId: 'd', cycle: 1, fields: $fields, source: [], validation: [], qualityScore: 0, reviewState: 'kept', reviewReason: null,
            dedupKey: $id, fieldSources: $sources);
    }

    private const ORGS = [['name' => 'Organisation', 'type' => 'string', 'role' => 'identity'], ['name' => 'Phone', 'type' => 'phone'], ['name' => 'Email', 'type' => 'email']];

    public function test_phone_and_email_columns_take_an_organisation_s_published_contact_and_never_a_person_s_mailbox(): void
    {
        $api = ApiDescription::fromArray(self::desc());
        $m = new RecordMapper($api, self::ORGS);
        $this->assertSame(['Organisation' => 'name', 'Phone' => 'phone', 'Email' => 'email'], $m->columns(), 'a phone column the phone field, an email column the email field');
        $c = $m->candidate(['id' => '1', 'name' => 'Acme', 'phone' => '+33 4 72 00 00 00', 'email' => 'mailto:Contact@Acme.example'], 'q', 1);
        $this->assertSame(['Organisation' => 'Acme', 'Phone' => '+33 4 72 00 00 00', 'Email' => 'contact@acme.example'], $c['data']);
        $this->assertSame('mailto:Contact@Acme.example', $c['provenance']['raw']['Email'], 'the record\'s own writing kept');
        $this->assertArrayNotHasKey('Email', $m->candidate(['id' => '2', 'name' => 'Acme', 'email' => 'jane.doe@acme.example'], 'q', 1)['data'], 'a person\'s mailbox is never a value');
        $this->assertArrayNotHasKey('Phone', $m->candidate(['id' => '3', 'name' => 'Acme', 'phone' => 'n/a'], 'q', 1)['data'], 'no number, no phone');
        $flagged = $m->candidate(['id' => '4', 'name' => 'Acme', 'phone' => '+45 33 00 00 00', 'email' => 'info@acme.example', 'no_marketing' => true], 'q', 1);
        $this->assertSame(['Organisation' => 'Acme'], $flagged['data'], 'its opt-out flag: neither contact is given');

        // A phone or email field must say it is an organisation's published contact; a phone field fills no other typed column.
        $d = self::desc();
        unset($d['fields']['phone']['contact']);
        self::refused($d, 'field phone: a phone or email field is only an organisation\'s published contact (contact: organisation)');
        $this->assertSame(['Organisation' => 'name'], (new RecordMapper($api, [['name' => 'Organisation', 'type' => 'string', 'role' => 'identity'], ['name' => 'Phone link', 'type' => 'url']]))->columns());
        // TED's description has none: its email-less columns are as before.
        $this->assertSame([], array_filter(DataApis::installed()->get('ted')->fields(), static fn(array $f): bool => in_array($f['type'], ['phone', 'email'], true)));
    }

    public function test_a_record_the_description_drops_gives_no_row_and_says_why(): void
    {
        $api = ApiDescription::fromArray(self::desc(['record' => ['drop' => [
            ['when' => ['status' => ['P']], 'why' => 'a person whose data is masked'],
            ['when' => ['no_prospecting' => [true]], 'why' => 'its unit opposes commercial prospecting'],
        ]]]));
        $m = new RecordMapper($api, self::ORGS);
        $this->assertSame('a person whose data is masked', $m->dropped(['id' => '1', 'name' => '[ND]', 'status' => 'P']));
        $this->assertNull($m->candidate(['id' => '1', 'name' => '[ND]', 'status' => 'P'], 'q', 1));
        $this->assertSame('its unit opposes commercial prospecting', $m->dropped(['id' => '2', 'name' => 'Acme', 'status' => 'O', 'no_prospecting' => true]));
        $this->assertNull($m->dropped(['id' => '3', 'name' => 'Acme', 'status' => 'O', 'no_prospecting' => false]));
        $this->assertNull($m->dropped(['id' => '4', 'name' => 'Acme', 'no_prospecting' => null]), 'not said: kept');
        $this->assertNotNull($m->candidate(['id' => '3', 'name' => 'Acme', 'status' => 'O', 'no_prospecting' => false], 'q', 1));
        self::refused(self::desc(['record' => ['drop' => [['when' => [], 'why' => 'x']]]]), 'record.drop');
        self::refused(self::desc(['record' => ['drop' => [['when' => ['a' => [1]], 'why' => 'x', 'use' => ['marketing']]]]]), 'record.drop 0: use is a list of the searches\' uses');

        // A rule for some uses only (a unit that opposes prospecting, left out of sold rows): with data_api_terms on and the search's ask.
        $api = ApiDescription::fromArray(self::desc(['record' => ['drop' => [['when' => ['no_prospecting' => [true]], 'use' => ['resale'], 'why' => 'opposes prospecting, and the rows are sold']]]]));
        $flagged = ['id' => '5', 'name' => 'Acme', 'no_prospecting' => true];
        $sold = DataUse::with(DataUse::RESALE);
        $this->assertNull((new RecordMapper($api, self::ORGS, 'en', $sold))->dropped($flagged), 'the switch off: kept');
        putenv('SJ_PARKED_ON=' . ApiTerms::SWITCH);
        $this->assertSame('opposes prospecting, and the rows are sold', (new RecordMapper($api, self::ORGS, 'en', $sold))->dropped($flagged));
        $this->assertNull((new RecordMapper($api, self::ORGS, 'en', $sold))->candidate($flagged, 'q', 1));
        $this->assertNull((new RecordMapper($api, self::ORGS, 'en', DataUse::with(DataUse::OWN)))->dropped($flagged), 'for the person\'s own use: kept');
        $this->assertNull((new RecordMapper($api, self::ORGS))->dropped($flagged), 'no ask given: kept');
    }

    public function test_a_share_alike_licence_travels_with_its_attribution_and_a_mixed_column_is_marked(): void
    {
        $t = ApiTerms::fromArray(['checked' => 'test', 'share_alike' => 'ODbL-1.0', 'attribution' => ['text' => '© OpenStreetMap contributors', 'where' => ['cell', 'export']]]);
        $this->assertSame('ODbL-1.0', $t->shareAlike());
        $this->assertSame('© OpenStreetMap contributors (ODbL-1.0)', $t->credit('export'));
        $this->assertSame('© OpenStreetMap contributors (ODbL-1.0)', $t->credit('cell'));
        $this->assertFalse($t->restricts(), 'selling is allowed: the buyer gets the same licence');
        $this->assertNull($t->conflict(DataUse::with(DataUse::RESALE)));
        $plain = ApiTerms::fromArray(['checked' => 'test', 'attribution' => ['text' => 'YouTube', 'where' => ['cell']]]);
        $this->assertSame(['', 'YouTube', ''], [$plain->shareAlike(), $plain->credit('cell'), $plain->credit('export')]);
        foreach ([
            'terms.share_alike is one of ODbL-1.0, CC-BY-SA-4.0' => ['share_alike' => 'GPL', 'attribution' => ['text' => 'x', 'where' => ['export']]],
            'terms.share_alike needs an attribution shown in the exports' => ['share_alike' => 'CC-BY-SA-4.0', 'attribution' => ['text' => 'x', 'where' => ['cell']]],
        ] as $why => $bad) {
            try { ApiTerms::fromArray(['checked' => 'test'] + $bad); $this->fail($why); } catch (\InvalidArgumentException $e) { $this->assertSame($why, $e->getMessage()); }
        }

        // A column whose values come from a share-alike API in some rows and from other sources in others is marked.
        $osm = ApiDescription::fromArray(self::desc(['id' => 'osm', 'name' => 'OSM', 'terms' => ['share_alike' => 'ODbL-1.0', 'attribution' => ['text' => '© OpenStreetMap contributors', 'where' => ['cell', 'export']]]]));
        $apis = new DataApis(['osm' => $osm]);
        $fromOsm = ['value' => '+1 555 0100', 'url' => 'https://orgs.example.test/1', 'record' => ['api' => 'osm', 'version' => '1.0.0', 'id' => '1']];
        $fromWeb = ['value' => '+1 555 0199', 'url' => 'https://acme.example/contact'];
        $a = self::row('r1', ['Organisation' => 'A', 'Phone' => '+1 555 0100', 'Website' => 'https://a.example'], ['Phone' => [$fromOsm], 'Website' => [['value' => 'https://a.example', 'url' => 'https://a.example']]]);
        $b = self::row('r2', ['Organisation' => 'B', 'Phone' => '+1 555 0199'], ['Phone' => [$fromWeb]]);
        $this->assertSame(['Phone' => ['licences' => ['ODbL-1.0'], 'apis' => ['OSM'], 'mixed' => true]], ShareAlike::columns([$a, $b], ['Organisation', 'Phone', 'Website'], $apis));
        $this->assertSame(['Phone' => ['licences' => ['ODbL-1.0'], 'apis' => ['OSM'], 'mixed' => false]], ShareAlike::columns([$a], ['Organisation', 'Phone', 'Website'], $apis));
        $this->assertSame(['Phone' => 'ODbL-1.0'], ShareAlike::mixed([$a, $b], ['Organisation', 'Phone', 'Website'], $apis));
        $this->assertSame('ODbL-1.0 covers the column Phone (it mixes OSM\'s values with other sources\')', ShareAlike::note($b, ['Phone' => 'ODbL-1.0'], ['Phone' => 'OSM']));
        $this->assertSame('', ShareAlike::note($b, [], []));
        $this->assertSame([], ShareAlike::columns([$b], ['Organisation', 'Phone'], $apis), 'no share-alike value: nothing to mark');

        // An export says it on each row with a value in the mixed column (the parked data_api_terms; off, nothing).
        $marks = ['mixed' => ['Phone' => 'ODbL-1.0'], 'from' => ['Phone' => 'OSM']];
        $schema = [['name' => 'Organisation', 'type' => 'string', 'role' => 'identity'], ['name' => 'Phone', 'type' => 'phone']];
        $this->assertSame(['mixed' => [], 'from' => []], ShareAlike::marks([$a, $b], ['Organisation', 'Phone'], $apis), 'off: no mark');
        $this->assertSame('', \App\Lib\Harvester\Service\Workbook::exportRow($b, ['Organisation', 'Phone'], $schema, false, $marks)['attribution']);
        putenv('SJ_PARKED_ON=' . ApiTerms::SWITCH);
        $this->assertSame($marks, ShareAlike::marks([$a, $b], ['Organisation', 'Phone', 'Website'], $apis));
        $this->assertSame("ODbL-1.0 covers the column Phone (it mixes OSM's values with other sources')",
            \App\Lib\Harvester\Service\Workbook::exportRow($b, ['Organisation', 'Phone'], $schema, false, $marks)['attribution']);
        $this->assertSame('', \App\Lib\Harvester\Service\Workbook::exportRow($b, ['Organisation', 'Phone'], $schema)['attribution'], 'no mixed column: as before');
    }

    public function test_an_age_limit_in_hours_expires_values_and_conflicts_with_a_daily_repeat(): void
    {
        $t = ApiTerms::fromArray(['checked' => 'test', 'max_age_hours' => 6]);
        $this->assertSame([null, 6, 21600], [$t->maxAgeDays(), $t->maxAgeHours(), $t->maxAgeSeconds()]);
        $this->assertSame('6 hours', $t->ageWords());
        $this->assertSame('2026-01-01T06:00:00Z', $t->expiresAt((int) strtotime('2026-01-01T00:00:00Z')));
        $this->assertTrue($t->restricts());
        $this->assertNull($t->conflict(DataUse::with(DataUse::OWN)), 'a one-off for own use: its values expire after 6 hours');
        $this->assertSame('its data must be refreshed within 6 hours, and this search repeats daily', $t->conflict(DataUse::with(DataUse::REFRESHED, 'daily')));
        $this->assertSame('its data must be refreshed within 6 hours, and this search keeps it as it is', $t->conflict(DataUse::with(DataUse::KEPT)));
        $days = ApiTerms::fromArray(['checked' => 'test', 'max_age_days' => 30]);
        $this->assertSame([30, null, 2592000, '30 days'], [$days->maxAgeDays(), $days->maxAgeHours(), $days->maxAgeSeconds(), $days->ageWords()]);
        foreach ([['max_age_hours' => 0], ['max_age_hours' => '6'], ['max_age_days' => 1, 'max_age_hours' => 6]] as $bad) {
            try { ApiTerms::fromArray(['checked' => 'test'] + $bad); $this->fail(json_encode($bad)); } catch (\InvalidArgumentException $e) { $this->assertStringContainsString('max_age', $e->getMessage()); }
        }
    }

    public function test_an_answer_that_holds_everything_and_a_first_page_token(): void
    {
        $none = ApiDescription::fromArray(self::desc(['paging' => ['style' => 'none', 'page_size' => 200]]));
        $this->assertSame('none', $none->pagingStyle());
        $tok = ApiDescription::fromArray(self::desc(['request' => ['params' => ['cursor' => '{token}']], 'response' => ['next' => 'next'], 'paging' => ['style' => 'token', 'first_token' => '*']]));
        $this->assertSame('*', $tok->request(['text' => 'x'], 1)['params']['cursor'], 'the first page sends its first token');
        $this->assertSame('AoE', $tok->request(['text' => 'x'], 2, 'AoE')['params']['cursor']);
        self::refused(self::desc(['paging' => ['style' => 'scroll']]), 'paging style is one of page_number, offset, token, none');
    }

    public function test_a_query_template_writes_each_filter_where_it_says_braces_and_all(): void
    {
        $d = self::desc([
            'request' => [
                'params' => ['query' => '{template:sparql}', 'format' => 'json'],
                'templates' => ['sparql' => [
                    'SELECT ?item WHERE {',
                    '  {query:kind}',
                    '  {query:country}',
                    '  FILTER NOT EXISTS { ?item wdt:P31 wd:Q5 }',
                    '}',
                    'LIMIT {limit} OFFSET {offset}',
                ]],
            ],
            'paging' => ['style' => 'offset', 'page_size' => 50],
            'filters' => [
                'kind' => ['type' => 'choice', 'in' => 'kind', 'choices' => ['university' => ['values' => ['wd:Q3918']], 'museum' => ['values' => ['wd:Q33506']]], 'clause' => 'VALUES ?class { {values} } ?item wdt:P31/wdt:P279* ?class .'],
                'country' => ['type' => 'countries', 'in' => 'country', 'code' => 'alpha2', 'join' => '" "', 'clause' => 'VALUES ?cc { "{values}" } ?item wdt:P17/wdt:P297 ?cc .'],
            ],
        ]);
        unset($d['request']['params']['q'], $d['request']['params']['page']);
        $api = ApiDescription::fromArray($d);
        [$f] = Filters::check($api, ['kind' => ['university', 'museum'], 'country' => ['Netherlands', 'Belgium']]);
        $this->assertSame("SELECT ?item WHERE {\n  VALUES ?class { wd:Q3918 wd:Q33506 } ?item wdt:P31/wdt:P279* ?class .\n  VALUES ?cc { \"BE\" \"NL\" } ?item wdt:P17/wdt:P297 ?cc .\n"
            . "  FILTER NOT EXISTS { ?item wdt:P31 wd:Q5 }\n}\nLIMIT 50 OFFSET 50", $api->request($f, 2)['params']['query']);
        [$f] = Filters::check($api, ['kind' => 'museum']);
        $this->assertSame("SELECT ?item WHERE {\n  VALUES ?class { wd:Q33506 } ?item wdt:P31/wdt:P279* ?class .\n  FILTER NOT EXISTS { ?item wdt:P31 wd:Q5 }\n}\nLIMIT 50 OFFSET 0",
            $api->request($f, 1)['params']['query'], 'a group no filter filled leaves no line');
        $bad = $d;
        $bad['request']['params']['query'] = '{template:nothing}';
        self::refused($bad, 'request names a template it has not (nothing)');
        $loose = $d;
        $loose['filters']['word'] = ['type' => 'terms', 'in' => 'kind', 'clause' => '"{values}"'];
        self::refused($loose, 'filter word is written into a query template: it needs a pattern');
        // A group placeholder no filter filled is never left in a param's text.
        $plain = ApiDescription::fromArray(self::desc(['request' => ['params' => ['q' => '{query} {query:extra}']]]));
        $this->assertSame('x', $plain->request(['text' => 'x'], 1)['params']['q']);
    }

    public function test_countries_written_in_english_with_the_api_s_own_names_and_codes_upper_cased_and_rewritten(): void
    {
        $api = ApiDescription::fromArray(self::desc([
            'filters' => [
                'country' => ['type' => 'countries', 'code' => 'english', 'names' => ['KR' => 'Korea, Republic of'], 'join' => '" OR "', 'clause' => 'AREA[LocationCountry]("{values}")'],
                'naf' => ['type' => 'codes', 'upper' => true, 'rewrite' => ['^(\\d{2})\\.?(\\d{2}[A-Z])$', '$1.$2'], 'pattern' => '^\\d{2}\\.\\d{2}[A-Z]$', 'join' => ',', 'clause' => '{values}'],
            ],
        ]));
        [$f, $notes] = Filters::check($api, ['country' => ['Deutschland', 'South Korea', 'United States'], 'naf' => '6920z, 62.01Z, 69.2']);
        $this->assertSame(['country' => ['DE', 'KR', 'US'], 'naf' => ['69.20Z', '62.01Z']], $f);
        $this->assertSame(['Orgs: naf: left out "69.2" (no code)'], $notes);
        $this->assertSame('AREA[LocationCountry]("Germany" OR "Korea, Republic of" OR "United States") 69.20Z,62.01Z', $api->request($f, 1)['params']['q']);
    }

    public function test_an_api_that_needs_a_place_is_offered_only_to_a_search_that_names_one_it_covers(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $fr = ApiDescription::fromArray(self::desc(['id' => 'fr_orgs', 'fits' => ['words' => ['accounting firms', 'cabinets']], 'coverage' => ['countries' => ['FR'], 'place_required' => true]]));
        $any = ApiDescription::fromArray(self::desc(['id' => 'any_orgs', 'fits' => ['words' => ['accounting firms']], 'coverage' => ['countries' => ['FR']]]));
        $apis = new DataApis(['fr_orgs' => $fr, 'any_orgs' => $any]);
        $ids = static fn(string $request): array => array_map(static fn(ApiDescription $a): string => $a->id(), $apis->relevant(CasePass::dataset($request, [], []), 3));
        $this->assertSame(['any_orgs', 'fr_orgs'], $ids('Accounting firms in France with their head office'));
        $this->assertSame(['any_orgs'], $ids('Accounting firms with more than 50 employees'), 'no place said: only the API that needs none');
        $this->assertSame([], $ids('Accounting firms in Spain'));
        $this->assertSame(['any_orgs'], $ids('Accounting firms in Europe'), 'a region beyond it: only the API that needs no place');
        $located = CasePass::dataset('Accounting firms in Lyon', [], ['location' => 'Lyon, France']);
        $this->assertSame(['any_orgs', 'fr_orgs'], array_map(static fn(ApiDescription $a): string => $a->id(), $apis->relevant($located, 3)), 'the search\'s place, as its setup says it');
    }

    public function test_a_field_a_sold_dataset_may_not_carry_and_html_text_read_as_its_words(): void
    {
        putenv('SJ_PARKED_ON=' . ApiTerms::SWITCH);
        $api = ApiDescription::fromArray(self::desc(['fields' => [
            'abstract' => ['from' => ['abstract'], 'type' => 'text', 'no_resale' => true, 'columns' => ['abstract', 'summary']],
            'name' => ['html' => true],
        ]]));
        $schema = [['name' => 'Organisation', 'type' => 'string', 'role' => 'identity'], ['name' => 'Abstract', 'type' => 'string']];
        $record = ['id' => '1', 'name' => 'Acme &amp; <b>Sons</b>', 'abstract' => 'What it does.'];
        $own = (new RecordMapper($api, $schema))->candidate($record, 'q', 1);
        $this->assertSame(['Organisation' => 'Acme & Sons', 'Abstract' => 'What it does.'], $own['data']);
        $this->assertSame('Acme &amp; <b>Sons</b>', $own['provenance']['raw']['Organisation']);
        $sold = new RecordMapper($api, $schema, 'en', DataUse::with(DataUse::RESALE));
        $this->assertSame(['Organisation' => 'name'], $sold->columns(), 'a sold dataset: the field fills no column');
        $this->assertSame(['abstract'], $api->noResalePaths());
        putenv('SJ_PARKED_ON');
        $this->assertSame(['Organisation' => 'name', 'Abstract' => 'abstract'], (new RecordMapper($api, $schema, 'en', DataUse::with(DataUse::RESALE)))->columns(), 'the switch off: as before');
    }
}
