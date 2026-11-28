<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, DataApis, Filters, RecordMapper};
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * Wikidata described as data (app/Config/data_apis/wikidata.json): the planner's typed filters written into a SPARQL template
 * (its braces the query's own; a filter no one filled leaves no line; every human left out), sent to the v2 query service with
 * the contact User-Agent exactly as its tapes (free anonymous calls of 2026-11-26) were asked; a binding maps to the search's
 * columns, its phone and role mailbox as an organisation's contact (a person's mailbox never); offered for universities,
 * museums, festivals, conferences and members of an association. No network.
 */
final class WikidataTest extends TestCase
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

    private static function api(): ApiDescription
    {
        return DataApis::installed()->get('wikidata') ?? throw new \LogicException('wikidata');
    }

    /** @param array<string, mixed> $given */
    private static function filters(array $given): array
    {
        [$f, $notes] = Filters::check(self::api(), $given);
        self::assertSame([], $notes);
        return $f;
    }

    /** @return list<array<string, mixed>> */
    private static function records(string $tape): array
    {
        return self::api()->records(TapeTransport::answer($tape, 'wikidata'));
    }

    public function test_the_filters_are_written_into_its_sparql_template_exactly_as_the_tapes_were_asked(): void
    {
        $api = self::api();
        $this->assertSame(['offset', 100, 5000, 500, 'https://www.wikidata.org/wiki/Q55'], [$api->pagingStyle(), $api->pageSize(), $api->maxRecords(), $api->minIntervalMs(), $api->pageOf(['item' => ['value' => 'http://www.wikidata.org/entity/Q55']])]);
        foreach (['nl-universities-p1' => ['class' => 'university', 'country' => 'Netherlands'], 'russell-group-members' => ['member_of' => 'Russell Group'],
            'lyon-museums' => ['class' => 'museum', 'located_in' => 'Lyon', 'country' => 'France'], 'portugal-music-festivals' => ['class' => 'music_festival', 'country' => 'Portugal']] as $tape => $given) {
            $this->assertSame(TapeTransport::url($tape, 'wikidata'), $api->request(self::filters($given), 1)['url'], $tape);
        }
        $r = $api->request(self::filters(['class' => ['university', 'research_institute'], 'country' => ['NL', 'BE'], 'start' => ['from' => '2027-01-01']]), 2);
        $q = $r['params']['query'];
        $this->assertStringContainsString("\n  { ?item wdt:P31/wdt:P279* wd:Q3918 . } UNION { ?item wdt:P31/wdt:P279* wd:Q31855 . }\n", $q, 'one class each, as a UNION');
        $this->assertStringContainsString("\n  VALUES ?fcc { \"BE\" \"NL\" } ?item wdt:P17 ?fco . ?fco wdt:P17?/wdt:P297 ?fcc .\n", $q);
        $this->assertStringContainsString("\n  ?item wdt:P580 ?fs . FILTER(?fs >= \"2027-01-01T00:00:00Z\"^^xsd:dateTime)\n", $q);
        $this->assertStringContainsString("\n  FILTER NOT EXISTS { ?item wdt:P31 wd:Q5 }\n", $q, 'never a person');
        $this->assertStringNotContainsString('{query', $q, 'a filter no one filled leaves nothing');
        $this->assertStringEndsWith("GROUP BY ?item\nORDER BY ?item\nLIMIT 100 OFFSET 100", $q);
        $this->assertSame(['Accept' => 'application/sparql-results+json', 'User-Agent' => 'ScourJet/1.0 (+https://scourjet.com; support@ujeebu.com)'], $r['headers'], 'its User-Agent policy: a product and a contact');
        [, $notes] = Filters::check($api, ['member_of' => 'techUK" } ?item ?p ?o . { "', 'class' => 'castle']);
        $this->assertSame('techUK item p o', Filters::check($api, ['member_of' => 'techUK" } ?item ?p ?o . { "'])[0]['member_of'], 'a name is plain words: nothing breaks out of its literal');
        $this->assertSame(['Wikidata: class: left out "castle" (none of university, educational_institution, research_institute, museum, art_museum, festival, music_festival, film_festival, academic_conference, trade_fair, business, nonprofit, ngo, association)'], $notes);
        $this->assertFalse(Filters::enough($api, self::filters(['country' => 'France'])), 'a country alone is every item in it');
    }

    public function test_a_binding_fills_the_columns_an_organisation_s_phone_and_role_mailbox_only(): void
    {
        $schema = [['name' => 'University', 'type' => 'string', 'role' => 'identity'], ['name' => 'Website', 'type' => 'url'], ['name' => 'City', 'type' => 'string'],
            ['name' => 'Country', 'type' => 'string'], ['name' => 'Founded', 'type' => 'date'], ['name' => 'Employees', 'type' => 'number'], ['name' => 'Phone', 'type' => 'phone'],
            ['name' => 'Email', 'type' => 'email']];
        $m = new RecordMapper(self::api(), $schema);
        $this->assertSame(['University' => 'name', 'Website' => 'website', 'City' => 'city', 'Country' => 'country', 'Founded' => 'founded', 'Employees' => 'employees',
            'Phone' => 'phone', 'Email' => 'email'], $m->columns());
        $rows = [];
        foreach (self::records('russell-group-members') as $r) { $c = $m->candidate($r, 'q', 1); if ($c !== null) { $rows[$c['data']['University']] = $c; } }
        $this->assertCount(24, $rows, 'the 24 members of the Russell Group');
        $this->assertSame(['University' => 'University of Exeter', 'Website' => 'https://www.exeter.ac.uk/', 'City' => 'Exeter', 'Country' => 'United Kingdom', 'Founded' => '1955-01-01',
            'Phone' => '+44-1392-263263'], $rows['University of Exeter']['data']);
        $ucl = array_values(array_filter($rows, static fn(array $c): bool => isset($c['data']['Email'])));
        $this->assertSame(['postmaster@ucl.ac.uk'], array_map(static fn(array $c): string => $c['data']['Email'], $ucl), 'a role mailbox, written without its mailto:');
        $this->assertSame('mailto:postmaster@ucl.ac.uk', $ucl[0]['provenance']['raw']['Email']);
        $cardiff = $rows['Cardiff University'];
        $this->assertSame(['5510', ['wikidata:Q1035745'], 'https://www.wikidata.org/wiki/Q1035745', false, ['GB']], [$cardiff['data']['Employees'], $cardiff['provenance']['record']['keys'],
            $cardiff['provenance']['url'], $cardiff['provenance']['readable'], $cardiff['provenance']['page_countries']]);
        $this->assertStringContainsString("employee_count: 5510\n", $cardiff['provenance']['record_text'], 'its whole number, derived from Wikidata\'s 5510.0');
        $person = ['item' => ['value' => 'http://www.wikidata.org/entity/Q1'], 'label' => ['value' => 'X University'], 'email' => ['value' => 'mailto:jane.smith@x.example']];
        $this->assertArrayNotHasKey('Email', $m->candidate($person, 'q', 1)['data'], 'an address that may be a person\'s is never a value');
        $nl = array_filter(array_map(static fn(array $r): ?array => $m->candidate($r, 'q', 1), self::records('nl-universities-p1')));
        $this->assertCount(48, $nl, 'the 48 of 55 with an English label: an item with none gives no name');
    }

    public function test_it_is_offered_for_institutions_and_events_never_for_small_businesses(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $ids = static fn(string $request): array => array_map(static fn(ApiDescription $a): string => $a->id(), DataApis::installed()->relevant(CasePass::dataset($request, [], []), 3));
        $this->assertContains('wikidata', $ids('Music festivals in Portugal in 2027 with dates, town and website'));
        $this->assertContains('wikidata', $ids('Master\'s programmes in data science taught in English at Dutch universities, with university, city, yearly tuition fee'));
        $this->assertContains('wikidata', $ids('Member companies of techUK with their website'));
        $this->assertContains('wikidata', $ids('Musées d\'art à Lyon avec leur site web'));
        $this->assertNotContains('wikidata', $ids('Yoga studios in Barcelona with address and website'));
        $this->assertNotContains('wikidata', $ids('Dentists in Casablanca with phone'));
    }
}
