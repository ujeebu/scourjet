<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, ApiTerms, DataApis, DataApiTool, DataUse, Filters, RecordMapper};
use App\Lib\Harvester\Frontier\Cursor;
use App\Test\Engine\Run\LoopRig;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * France's API Recherche d'entreprises described as data (app/Config/data_apis/recherche_entreprises.json), on its tapes (free
 * anonymous calls of 2026-11-26): its request is built from the planner's filters exactly as recorded (NAF codes as the API
 * writes them, communes, sizes, never a sole trader, never a director); a unit maps to the search's columns (its name, the
 * establishment that matched the place, its size and legal form as words, its SIREN as its identity key); a masked person and a
 * sole trader give no row, a unit that opposes prospecting is said in its row and left out of sold rows; it is offered only to
 * a search whose place is in France. No network.
 */
final class RechercheEntreprisesTest extends TestCase
{
    use CommittedSwitches;

    private const FIRMS = [['name' => 'Firm', 'type' => 'string', 'role' => 'identity'], ['name' => 'Address', 'type' => 'string'], ['name' => 'City', 'type' => 'string'],
        ['name' => 'Employees', 'type' => 'string'], ['name' => 'Legal form', 'type' => 'string'], ['name' => 'SIREN', 'type' => 'string'], ['name' => 'Founded', 'type' => 'date'],
        ['name' => 'Prospecting opt-out', 'type' => 'string'], ['name' => 'Country', 'type' => 'string']];
    private const LYON = ['69381', '69382', '69383', '69384', '69385', '69386', '69387', '69388', '69389'];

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
        return DataApis::installed()->get('recherche_entreprises') ?? throw new \LogicException('recherche_entreprises');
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
        return self::api()->records(TapeTransport::answer($tape, 'recherche_entreprises'));
    }

    public function test_its_request_is_built_from_the_planner_s_filters_exactly_as_recorded(): void
    {
        $api = self::api();
        $this->assertSame(['Recherche d\'entreprises', 'page_number', 25, 10000, 250, false, true], [$api->name(), $api->pagingStyle(), $api->pageSize(), $api->maxRecords(),
            $api->minIntervalMs(), $api->pageReadable(), $api->placeRequired()]);
        $lyon = self::filters(['naf' => '6920z', 'commune' => self::LYON, 'status' => 'active']);
        $this->assertSame(['69.20Z'], $lyon['naf'], 'the code as the API writes it');
        foreach ([1 => 'lyon-accounting-p1', 2 => 'lyon-accounting-p2'] as $page => $tape) {
            $this->assertSame(TapeTransport::url($tape, 'recherche_entreprises'), $api->request($lyon, $page)['url'], $tape);
        }
        $r = $api->request(self::filters(['naf' => ['62.01Z', '72.19Z'], 'department' => '75', 'category' => 'sme', 'status' => 'active', 'size' => ['10_49', '50_249']]), 1);
        $this->assertSame(TapeTransport::url('paris-software-p1', 'recherche_entreprises'), $r['url']);
        $this->assertSame(['activite_principale' => '62.01Z,72.19Z', 'departement' => '75', 'tranche_effectif_salarie' => '11,12,21,22,31', 'categorie_entreprise' => 'PME'],
            array_intersect_key($r['params'], array_flip(['activite_principale', 'departement', 'tranche_effectif_salarie', 'categorie_entreprise'])));
        $this->assertSame(['false', 'true', 'siege,complements,matching_etablissements'], [$r['params']['est_entrepreneur_individuel'], $r['params']['minimal'], $r['params']['include']],
            'never a sole trader; a minimal answer: no director (a person) is asked for');
        $this->assertSame('ScourJet/1.0 (+https://scourjet.com; support@ujeebu.com)', $r['headers']['User-Agent']);
        $this->assertFalse(Filters::enough($api, self::filters(['commune' => self::LYON])), 'a place alone is every unit in it');
        [, $notes] = Filters::check($api, ['naf' => ['69.2', '69.20Z'], 'department' => '2a']);
        $this->assertSame(['Recherche d\'entreprises: naf: left out "69.2" (no code)'], $notes, 'NAF codes are exact: no prefix');
        $this->assertSame(['2A'], Filters::check($api, ['naf' => '69.20Z', 'department' => '2a'])[0]['department']);
        $this->assertStringStartsWith('Au moins un paramètre `activite_principale` est non valide.', $api->errorOf(TapeTransport::answer('bad-naf', 'recherche_entreprises')));
        $answer = TapeTransport::answer('lyon-accounting-p1', 'recherche_entreprises');
        $this->assertSame([905, 25], [$api->total($answer), count($api->records($answer))]);
    }

    public function test_a_unit_fills_the_firms_columns_from_the_establishment_that_matched_the_place(): void
    {
        $m = new RecordMapper(self::api(), self::FIRMS, 'fr');
        $this->assertSame(['Firm' => 'name', 'Address' => 'address', 'City' => 'city', 'Employees' => 'size', 'Legal form' => 'legal_form', 'SIREN' => 'siren',
            'Founded' => 'created', 'Prospecting opt-out' => 'prospecting', 'Country' => 'country'], $m->columns());
        $records = self::records('lyon-accounting-p1');
        $c = $m->candidate($records[0], 'q', 1);
        $this->assertSame(['Firm' => 'SOC FIDUCIAIRE NATIO EXPERTISE COMPTABLE', 'Address' => '6 RUE GORGE DE LOUP 69009 LYON', 'City' => 'LYON', 'Employees' => '2,000 to 4,999 employees',
            'Legal form' => 'SA à conseil d\'administration', 'SIREN' => '552108722', 'Founded' => '1984-05-27', 'Prospecting opt-out' => 'opposes commercial prospecting (RGPD art. 21)',
            'Country' => 'France'], $c['data'], 'its Lyon office, not its head office in Courbevoie');
        $p = $c['provenance'];
        $this->assertSame(['siren:552108722'], $p['record']['keys']);
        $this->assertSame(['https://annuaire-entreprises.data.gouv.fr/entreprise/552108722', false], [$p['url'], $p['readable']]);
        $this->assertSame(['FR'], $p['page_countries']);
        $this->assertSame('LYON, France', $p['address']);
        $this->assertSame(['51', '5599', 'true'], [$p['raw']['Employees'], $p['raw']['Legal form'], $p['raw']['Prospecting opt-out']]);
        $this->assertStringContainsString("opposition_diffusion_commerciale: true\n", $p['record_text'], 'the flag its value is checked against');
        $this->assertStringContainsString("matching_etablissements.0.adresse: 6 RUE GORGE DE LOUP 69009 LYON\n", $p['record_text']);
        $ey = $m->candidate($records[15], 'q', 1)['data'];
        $this->assertSame(['EY & ASSOCIES', 'no opposition'], [$ey['Firm'], $ey['Prospecting opt-out']]);
        $this->assertArrayNotHasKey('Prospecting opt-out', $m->candidate($records[3], 'q', 1)['data'], 'an association is not in the RNE: not said');
    }

    public function test_a_masked_person_and_a_sole_trader_give_no_row_and_an_opposed_unit_stays_out_of_sold_rows(): void
    {
        $api = self::api();
        $m = new RecordMapper($api, self::FIRMS);
        $unit = self::records('lyon-accounting-p1')[0];
        $this->assertNull($m->dropped($unit));
        $this->assertStringStartsWith('a person whose data is masked', (string) $m->dropped(['statut_diffusion' => 'P'] + $unit));
        $this->assertStringStartsWith('a sole trader', (string) $m->dropped(['nature_juridique' => '1000'] + $unit));
        $this->assertNull($m->candidate(['statut_diffusion' => 'P'] + $unit, 'q', 1));
        $this->assertNull((new RecordMapper($api, self::FIRMS, 'en', DataUse::with(DataUse::RESALE)))->dropped($unit), 'data_api_terms off: kept, and said in its row');
        putenv('SJ_PARKED_ON=' . ApiTerms::SWITCH);
        $this->assertStringStartsWith('its unit opposes the reuse of its data for commercial prospecting', (string) (new RecordMapper($api, self::FIRMS, 'en', DataUse::with(DataUse::RESALE)))->dropped($unit));
        $this->assertNull((new RecordMapper($api, self::FIRMS, 'en', DataUse::with(DataUse::OWN)))->dropped($unit));
        // For sales prospecting (the "Use of the data" choice): left out too, saying so; for the person's own use kept, its flag in its column.
        $this->assertSame('its unit opposes the reuse of its data for commercial prospecting (RGPD art. 21), and this search\'s rows are for sales prospecting',
            (new RecordMapper($api, self::FIRMS, 'en', DataUse::with(DataUse::PROSPECTING)))->dropped($unit));
        $own = (new RecordMapper($api, self::FIRMS, 'en', DataUse::with(DataUse::OWN)))->candidate($unit, 'q', 1);
        $this->assertSame('opposes commercial prospecting (RGPD art. 21)', $own['data']['Prospecting opt-out'] ?? null, 'kept with the flag column');
        $this->assertNull((new RecordMapper($api, self::FIRMS, 'en', DataUse::with(DataUse::KEPT)))->dropped($unit), 'kept for the person, not for prospecting: kept');
        $terms = $api->terms();
        $this->assertSame([null, false, 'Annuaire des Entreprises (Sirene, RNE)', true, false], [$terms->maxAgeDays(), $terms->noResale(), $terms->credit('export'), $terms->attributionIn('export'), $terms->attributionIn('cell')]);
    }

    public function test_a_pass_reads_both_pages_and_says_what_it_left_out_of_sold_rows(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH . ',' . ApiTerms::SWITCH);
        $body = ['data_apis' => [['api' => 'recherche_entreprises', 'filters' => ['naf' => '69.20Z', 'commune' => self::LYON, 'status' => 'active'], 'label' => 'x', 'why' => 'w']]];
        $tool = DataApiTool::forPass($body, new TapeTransport('recherche_entreprises'), self::FIRMS, ['serp_lang' => 'fr'], null, null, static function (float $s): void {}, null, DataUse::with(DataUse::RESALE));
        $this->assertNotNull($tool);
        $rig = LoopRig::make([], [], [], null, ['objective' => 'x', 'schema' => self::FIRMS, 'dedup_key' => []]);
        $kept = [];
        $c = $tool->roots()[0];
        $deliver = static function (array $candidates) use (&$kept): int { array_push($kept, ...$candidates); return count($candidates); };
        $tool->step($c, 1, $deliver, $rig->events);
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame([Cursor::OPEN, 3], [$c->state, $c->page], 'two full pages: more to read');
        $t = $tool->trace()['recherche_entreprises'];
        $this->assertSame([2, 50, 905], [$t['calls'], $t['records'], $t['total']]);
        $this->assertSame(['its unit opposes the reuse of its data for commercial prospecting (RGPD art. 21), and this search\'s rows are sold or redistributed' => 35], $t['dropped']);
        $this->assertCount(15, $kept, 'the 15 units that do not oppose it, or are not in the RNE');

        // For sales prospecting: the same 35 left out, said as such.
        $tool = DataApiTool::forPass($body, new TapeTransport('recherche_entreprises'), self::FIRMS, ['serp_lang' => 'fr'], null, null, static function (float $s): void {}, null, DataUse::with(DataUse::PROSPECTING));
        $c = $tool->roots()[0];
        $kept = [];
        $tool->step($c, 1, $deliver, $rig->events);
        $tool->step($c, 1, $deliver, $rig->events);
        $this->assertSame(['its unit opposes the reuse of its data for commercial prospecting (RGPD art. 21), and this search\'s rows are for sales prospecting' => 35],
            $tool->trace()['recherche_entreprises']['dropped']);
        $this->assertCount(15, $kept);
    }

    public function test_it_is_offered_only_to_a_search_about_french_organisations_whose_place_is_in_france(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $ids = static fn(string $request, array $sources = []): array => array_map(static fn(ApiDescription $a): string => $a->id(),
            DataApis::installed()->relevant(CasePass::dataset($request, [], $sources), 3));
        $this->assertContains('recherche_entreprises', $ids('AI startups in Paris with website, founding year and funding stage', ['location' => 'Paris, France']));
        $this->assertContains('recherche_entreprises', $ids('Cabinets d\'expertise comptable à Lyon avec leur adresse', ['location' => 'Lyon, France']));
        $this->assertContains('recherche_entreprises', $ids('Accounting firms in France with more than 50 employees'));
        $this->assertNotContains('recherche_entreprises', $ids('Accounting firms with more than 50 employees'), 'no place said');
        $this->assertNotContains('recherche_entreprises', $ids('Startup accelerator programmes in Europe open for applications'), 'Europe: beyond its coverage');
        $this->assertNotContains('recherche_entreprises', $ids('Accounting firms in Madrid', ['location' => 'Madrid, Spain']));
        $this->assertNotContains('recherche_entreprises', $ids('Yoga studios in Paris with address and website', ['location' => 'Paris, France']), 'a shop or studio is no firm of its words');
        $this->assertNotContains('recherche_entreprises', $ids('Offres d\'emploi de développeur PHP en télétravail en France, avec intitulé du poste, entreprise, lieu et lien'),
            'a job\'s company column is no request for companies (tool-eval-matrix.json)');
    }
}
