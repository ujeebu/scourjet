<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, DataApis, DataApiTool, Filters, RecordMapper};
use App\Lib\Harvester\Frontier\Cursor;
use App\Test\Engine\Run\LoopRig;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * ClinicalTrials.gov's API v2 described as data (app/Config/data_apis/clinicaltrials.json), on its tapes (free anonymous calls of
 * 2026-11-26): its request is built from the planner's filters exactly as recorded (a condition, a status, the sites' countries by
 * the registry's own English names, a phase and a start-day range in one advanced query), paged by the token the previous page
 * gave until a page gives none; a study maps to the search's columns (its title, status and phase as words, its sponsor, its sites'
 * countries, its NCT number as its identity key), no person's contact asked for; a query the API refuses ends the action; it is
 * offered for clinical trials in several languages and not for anything else. No network.
 */
final class ClinicalTrialsTest extends TestCase
{
    use CommittedSwitches;

    private const TRIALS = [['name' => 'Trial', 'type' => 'string', 'role' => 'identity'], ['name' => 'Status', 'type' => 'string'], ['name' => 'Phase', 'type' => 'string'],
        ['name' => 'Sponsor', 'type' => 'string'], ['name' => 'Countries', 'type' => 'string'], ['name' => 'Start date', 'type' => 'date'], ['name' => 'Enrollment', 'type' => 'number'],
        ['name' => 'Link', 'type' => 'url'], ['name' => 'Intervention', 'type' => 'string']];
    private const COVID = ['condition' => 'long COVID', 'status' => 'recruiting', 'country' => ['Germany', 'France', 'Italy', 'Spain', 'Netherlands']];
    private const BREAST = ['condition' => 'breast cancer', 'status' => 'recruiting', 'country' => 'France', 'start' => ['from' => '2025-01-01']];
    private const TOKEN = 'ZVNj7o2Elu8o3lpySsCopL7umpOQJJxtZPmj3fAYkA';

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
        return DataApis::installed()->get('clinicaltrials') ?? throw new \LogicException('clinicaltrials');
    }

    /** @param array<string, mixed> $given */
    private static function filters(array $given): array
    {
        [$f, $notes] = Filters::check(self::api(), $given);
        self::assertSame([], $notes);
        return $f;
    }

    public function test_its_request_is_built_from_the_planner_s_filters_exactly_as_recorded(): void
    {
        $api = self::api();
        $this->assertSame(['ClinicalTrials.gov', 'token', 50, 10000, 1500, false, 'clinicaltrials.gov'],
            [$api->name(), $api->pagingStyle(), $api->pageSize(), $api->maxRecords(), $api->minIntervalMs(), $api->pageReadable(), $api->pageHost()]);
        $this->assertSame(TapeTransport::url('long-covid-eu', 'clinicaltrials'), $api->request(self::filters(self::COVID), 1)['url']);
        $breast = self::filters(self::BREAST);
        $this->assertSame(TapeTransport::url('breast-cancer-fr-p1', 'clinicaltrials'), $api->request($breast, 1)['url']);
        $this->assertSame(TapeTransport::url('breast-cancer-fr-p2', 'clinicaltrials'), $api->request($breast, 2, self::TOKEN)['url'], 'the next page by its token');
        $r = $api->request(self::filters(['condition' => 'type 2 diabetes', 'phase' => ['phase_2', 'phase_3'], 'country' => ['Turkey', 'South Korea', 'DE'],
            'start' => ['from' => '2024-01-01', 'to' => '2025-12-31'], 'status' => ['recruiting', 'not_yet_recruiting']]), 1);
        $this->assertSame('AREA[Phase](PHASE2 OR PHASE3) AND AREA[LocationCountry]("Germany" OR "South Korea" OR "Turkey (Türkiye)") AND AREA[StartDate]RANGE[2024-01-01, 2025-12-31]',
            $r['params']['filter.advanced'], 'one advanced query; each country by the registry\'s own name');
        $this->assertSame(['type 2 diabetes', 'RECRUITING,NOT_YET_RECRUITING'], [$r['params']['query.cond'], $r['params']['filter.overallStatus']]);
        $this->assertSame('NCTId,BriefTitle,OfficialTitle,OverallStatus,Phase,StudyType,Condition,InterventionName,LeadSponsorName,StartDate,PrimaryCompletionDate,CompletionDate,EnrollmentCount,LocationCountry,LocationCity',
            $r['params']['fields'], 'only what it maps: no contact, no investigator');
        $this->assertArrayNotHasKey('pageToken', $r['params'], 'the first page sends no token');
        $this->assertSame('ScourJet/1.0 (+https://scourjet.com; support@ujeebu.com)', $r['headers']['User-Agent']);
        $eu = Filters::check($api, ['condition' => 'x', 'country' => 'European Union'])[0]['country'];
        $this->assertCount(27, $eu, 'a group as its countries');
        $this->assertFalse(Filters::enough($api, self::filters(['status' => 'recruiting', 'country' => 'France'])), 'a status and a place alone are every study there');
        $answer = TapeTransport::answer('breast-cancer-fr-p1', 'clinicaltrials');
        $this->assertSame([89, 50, self::TOKEN], [$api->total($answer), count($api->records($answer)), $api->nextToken($answer)]);
        $this->assertNull($api->nextToken(TapeTransport::answer('breast-cancer-fr-p2', 'clinicaltrials')), 'its last page names no next one');
    }

    public function test_a_study_fills_the_trials_columns_with_its_status_phase_sponsor_and_sites(): void
    {
        $m = new RecordMapper(self::api(), self::TRIALS);
        $this->assertSame(['Trial' => 'title', 'Status' => 'status', 'Phase' => 'phase', 'Sponsor' => 'sponsor', 'Countries' => 'countries', 'Start date' => 'start',
            'Enrollment' => 'enrollment', 'Link' => 'link', 'Intervention' => 'interventions'], $m->columns());
        $records = self::api()->records(TapeTransport::answer('long-covid-eu', 'clinicaltrials'));
        $this->assertCount(27, $records, 'the catalogue\'s probe: 27 recruiting long COVID studies in the five countries');
        $c = $m->candidate($records[0], 'q', 1);
        $this->assertSame(['Trial' => 'Effectiveness of Transcranial Direct Current in Patients With Persistent COVID-19 With Headaches and Chronic Pain.', 'Status' => 'recruiting',
            'Phase' => 'NA', 'Sponsor' => 'Fundación Universidad Católica de Valencia San Vicente Mártir', 'Countries' => 'Spain', 'Start date' => '2023-04-01', 'Enrollment' => '87',
            'Link' => 'https://clinicaltrials.gov/study/NCT05780450', 'Intervention' => 'Transcranial Direct Current Therapy (tDCS); Sham (No Treatment)'], $c['data']);
        $p = $c['provenance'];
        $this->assertSame(['NCT05780450', ['nct:nct05780450'], 'https://clinicaltrials.gov/study/NCT05780450', false], [$p['record_id'], $p['record']['keys'], $p['url'], $p['readable']]);
        $this->assertSame('RECRUITING', $p['raw']['Status']);
        $this->assertStringContainsString("protocolSection.contactsLocationsModule.locations.*.country: Spain\n", $p['record_text']);
        $munich = $m->candidate($records[2], 'q', 1)['data'];
        $this->assertSame(['Munich ME/CFS Cohort Study', 'Germany'], [$munich['Trial'], $munich['Countries']]);
        $this->assertArrayNotHasKey('Phase', $munich, 'an observational study has no phase');
        $this->assertSame([], array_values(array_filter(['"contacts"', 'centralContacts', 'overallOfficials'], static fn(string $k): bool => str_contains((string) json_encode($records), $k))), 'no person\'s contact in its answers');
    }

    public function test_a_pass_reads_its_pages_by_token_and_a_refused_query_ends_the_action(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $rig = LoopRig::make([], [], [], null, ['objective' => 'x', 'schema' => self::TRIALS, 'dedup_key' => []]);
        $kept = [];
        $deliver = static function (array $candidates) use (&$kept): int { array_push($kept, ...$candidates); return count($candidates); };
        $body = ['data_apis' => [['api' => 'clinicaltrials', 'filters' => self::BREAST, 'label' => 'x', 'why' => 'w']]];
        $tool = DataApiTool::forPass($body, new TapeTransport('clinicaltrials'), self::TRIALS, ['serp_lang' => 'en'], null, null, static function (float $s): void {});
        $this->assertNotNull($tool);
        $c = $tool->roots()[0];
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame([Cursor::OPEN, self::TOKEN, 2], [$c->state, $c->next, $c->page], 'the next page\'s token kept on the action');
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame(Cursor::EXHAUSTED, $c->state, 'no next token: its records end');
        $this->assertSame([2, 89, 89], [$tool->trace()['clinicaltrials']['calls'], $tool->trace()['clinicaltrials']['records'], count($kept)]);
        $this->assertContains('ClinicalTrials.gov gave 89 records for condition "breast cancer"; status recruiting; country FR; start from 2025-01-01, free and structured, each checked as any row', $rig->notices);

        $bad = DataApiTool::forPass(['data_apis' => [['api' => 'clinicaltrials', 'filters' => ['words' => 'AND OR'], 'label' => 'x', 'why' => 'w']]], new TapeTransport('clinicaltrials'),
            self::TRIALS, [], null, null, static function (float $s): void {});
        $b = $bad->roots()[0];
        $bad->step($b, 1, $deliver, $rig->events);
        $this->assertSame(Cursor::BLOCKED, $b->state, 'a query the API refuses is not asked again');
        $refused = array_values(array_filter($rig->notices, static fn(string $n): bool => str_starts_with($n, 'ClinicalTrials.gov refused its request')));
        $this->assertStringStartsWith('ClinicalTrials.gov refused its request for words "AND OR": HTTP 400 (Error parsing query in Other terms: mismatched input \'AND\' expecting {<EOF>,', $refused[0] ?? '',
            'its plain-text error in its own words');
        $this->assertStringEndsWith('; no record was read from it', $refused[0]);
        $this->assertStringStartsWith('Error parsing query in Other terms', TapeTransport::raw('bad-query', 'clinicaltrials'), 'its words are plain text, not JSON');
    }

    public function test_it_is_offered_for_clinical_trials_in_several_languages_and_nothing_else(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $ids = static fn(string $request): array => array_map(static fn(ApiDescription $a): string => $a->id(), DataApis::installed()->relevant(CasePass::dataset($request, [], []), 3));
        $this->assertContains('clinicaltrials', $ids('Clinical trials recruiting for long COVID in Europe, with sponsor, phase and countries'));
        $this->assertContains('clinicaltrials', $ids('Essais cliniques de phase 3 sur le cancer du sein en France'));
        $this->assertContains('clinicaltrials', $ids('Ensayos clínicos sobre diabetes tipo 2 que reclutan en España'));
        $this->assertContains('clinicaltrials', $ids('Klinische Studien zu Alzheimer in Deutschland'));
        $this->assertNotContains('clinicaltrials', $ids('Alternatives to Airtable with their starting price, whether they have a free trial, and website'), 'a free trial is no clinical trial');
        $this->assertNotContains('clinicaltrials', $ids('Research papers on retrieval-augmented generation for question answering published 2023 to 2025'));
        $this->assertNotContains('clinicaltrials', $ids('Dentists in Casablanca with phone'));
    }
}
