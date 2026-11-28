<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{KeptRows, RelevanceCuts, RunService, RunServiceFactory};
use App\Lib\Harvester\Validators\RequestConditions;
use PHPUnit\Framework\TestCase;

/**
 * The request's conditions at a pass end (the parked change condition_columns), treated like its
 * ranges: a row with no answer waits as a lead for its own page, a row whose own page says no is cut
 * with a plain reason (undone like any cut), a row that meets every condition is a result. One
 * mechanism, two made-up searches of other kinds (a shop's service, a venue's opening day): the
 * conditions are the drafted schema's data, never named in code.
 */
final class ConditionColumnsTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;
    private RunService $svc;
    private FileRowRepository $repo;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_conditions_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->svc = RunServiceFactory::fileBacked($this->dir, new FakeLlm(), null, false);
        $this->repo = new FileRowRepository($this->dir . '/rows');
        $this->clearSwitches();
        putenv(Parked::ENV . '=' . RequestConditions::SWITCH);
        // The row-kind net (on as committed) would ask a model at the pass end: these rows are of the search's kind, and no call is made.
        putenv(Parked::OFF_ENV . '=kind_net');
    }

    protected function tearDown(): void
    {
        putenv(Parked::ENV);
        putenv(Parked::OFF_ENV);
        $this->restoreSwitches();
        if (str_starts_with($this->dir, sys_get_temp_dir() . '/sj_conditions_')) { \App\Test\Eval\PublicSets::removeTree($this->dir); }
    }

    /** Repair shops that repair on site and offer a warranty: two condition columns. */
    private function shops(): string
    {
        return $this->svc->createCustomDataset(WorkspaceContext::default(), 'Bike repair shops that repair on site and give a warranty, with their name, website and prices', [
            ['name' => 'shop', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'repairs_on_site', 'type' => 'boolean', 'required' => true, 'role' => 'value', 'condition' => 'repairs bikes at the customer\'s place', 'expected' => 'yes'],
            ['name' => 'gives_warranty', 'type' => 'boolean', 'required' => true, 'role' => 'value', 'condition' => 'gives a warranty on repairs', 'expected' => 'yes'],
            ['name' => 'prices', 'type' => 'string', 'role' => 'value'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
        ], ['mode' => 'search', 'entity_type' => 'bike repair shop'])->id;
    }

    /** A row read on a guide: each value's page given as [value, url, via]. @param array<string, list<array{0:string,1:string,2?:string}>> $read */
    private function row(string $ds, string $id, array $fields, array $read, string $state = 'pending', ?string $reason = null, array $notes = []): void
    {
        $seen = ['host' => 'guide.test', 'url' => 'https://guide.test/top-repair-shops', 'at' => '2026-11-17T10:00:00Z'];
        $sources = [];
        foreach ($read as $col => $pages) {
            foreach ($pages as $p) { $sources[$col][] = ['value' => $p[0], 'url' => $p[1], 'at' => '2026-11-17T10:00:00Z'] + (isset($p[2]) ? ['via' => $p[2]] : []); }
        }
        $this->repo->saveWithNextRev(new DatasetRow($id, $ds, 1, $fields, $seen, [], 50, $state, $reason, 'shop:' . $id, $sources, [$seen], notes: $notes));
    }

    /** @return array<string, DatasetRow> */
    private function byName(string $ds, string $col = 'shop'): array
    {
        $out = [];
        foreach ($this->repo->forDataset($ds) as $r) { $out[(string) $r->fields[$col]] = $r; }
        return $out;
    }

    public function test_a_row_is_a_result_a_lead_or_cut_by_its_answers_and_their_pages(): void
    {
        $ds = $this->shops();
        $guide = 'https://guide.test/top-repair-shops';
        // Both conditions shown in its block on the guide: a result.
        $this->row($ds, 'a', ['shop' => 'Spoke Doctor', 'repairs_on_site' => 'yes', 'gives_warranty' => 'yes'],
            ['repairs_on_site' => [['yes', $guide]], 'gives_warranty' => [['yes', $guide]]]);
        // The guide names it with prices only: no answer, a lead.
        $this->row($ds, 'b', ['shop' => 'Gear Garage', 'prices' => 'from 20'], ['prices' => [['from 20', $guide]]]);
        // Something near the condition, not it (the reader read it before it was told the conditions): a lead, never a result.
        $this->row($ds, 'c', ['shop' => 'Chain Gang', 'repairs_on_site' => 'Mobile pick-up service', 'gives_warranty' => 'yes'],
            ['repairs_on_site' => [['Mobile pick-up service', $guide]], 'gives_warranty' => [['yes', $guide]]]);
        // Its own page (read by a gap fill) says it repairs only in the shop: cut, with the reason.
        $this->row($ds, 'd', ['shop' => 'Rim Works', 'repairs_on_site' => 'no', 'gives_warranty' => 'yes', 'website' => 'https://rimworks.example/'],
            ['repairs_on_site' => [['yes', $guide], ['no', 'https://rimworks.example/', 'fill']], 'gives_warranty' => [['yes', $guide]]]);
        // A guide says no: only its own page may say so. It waits.
        $this->row($ds, 'e', ['shop' => 'Pedal Pit', 'repairs_on_site' => 'no', 'gives_warranty' => 'yes'],
            ['repairs_on_site' => [['no', $guide]], 'gives_warranty' => [['yes', $guide]]]);
        // The user's marks win: kept with no answer stays kept, cut stays theirs.
        $this->row($ds, 'f', ['shop' => 'Hub Heroes'], [], 'kept');
        $this->row($ds, 'g', ['shop' => 'Tube Town'], [], 'cut', 'not a repair shop');

        $out = $this->svc->applyRelevance($ds)['conditions'];

        $rows = $this->byName($ds);
        $this->assertSame('pending', $rows['Spoke Doctor']->reviewState, 'every condition met: a result');
        $wait = RequestConditions::awaitsReason("repairs bikes at the customer's place");
        foreach (['Gear Garage', 'Chain Gang', 'Pedal Pit'] as $n) {
            $this->assertSame(['cut', $wait], [$rows[$n]->reviewState, $rows[$n]->reviewReason], "$n waits for its own page");
            $this->assertSame('unconfirmed', $rows[$n]->notes['relevance']['class']);
            $this->assertTrue(RelevanceCuts::waitsForFill($rows[$n]), 'the fills read it');
            $this->assertFalse(KeptRows::confirmed($rows[$n]), 'a lead counts toward no row target');
        }
        $this->assertSame('cut', $rows['Rim Works']->reviewState);
        $this->assertSame("does not meet the request: repairs bikes at the customer's place (its own page says no)", $rows['Rim Works']->reviewReason);
        $this->assertSame(['class' => 'out', 'cut' => true, 'code' => RequestConditions::CODE, 'reason' => $rows['Rim Works']->reviewReason,
            'field' => 'repairs_on_site', 'condition' => "repairs bikes at the customer's place", 'value' => 'no', 'url' => 'https://rimworks.example/'], $rows['Rim Works']->notes['relevance']);
        $this->assertFalse(RelevanceCuts::waitsForFill($rows['Rim Works']), 'a cut is no lead');
        $this->assertSame('kept', $rows['Hub Heroes']->reviewState);
        $this->assertSame(['cut', 'not a repair shop'], [$rows['Tube Town']->reviewState, $rows['Tube Town']->reviewReason]);
        $this->assertSame([5, 1, 3, 1], [$out['rows'], $out['met'], $out['awaiting'], $out['unmet']]);

        // The leads show apart: on the search's lead list, never counted as rows.
        $leads = array_column((array) ($this->svc->getDataset($ds)->stats['leads']['items'] ?? []), 'name');
        sort($leads);
        $this->assertSame(['Chain Gang', 'Gear Garage', 'Pedal Pit'], $leads);
        $this->assertSame(['rows' => 5, 'met' => 1, 'awaiting' => 3, 'unmet' => 1], array_intersect_key($this->svc->getDataset($ds)->stats['conditions'], array_flip(['rows', 'met', 'awaiting', 'unmet'])));

        // Its own page read since says yes to both: it comes back as a result.
        $this->row($ds, 'b', ['shop' => 'Gear Garage', 'repairs_on_site' => 'yes', 'gives_warranty' => 'yes', 'prices' => 'from 20'],
            ['repairs_on_site' => [['yes', 'https://gear.example/', 'fill']], 'gives_warranty' => [['yes', 'https://gear.example/', 'fill']], 'prices' => [['from 20', $guide]]],
            'cut', $wait, ['relevance' => $rows['Gear Garage']->notes['relevance']]);
        // The user restores the row cut for its own page's no: the cut is undone, never made again.
        $this->svc->markRows($ds, [$rows['Rim Works']->id], 'clear');
        $again = $this->svc->applyRelevance($ds)['conditions'];
        $rows = $this->byName($ds);
        $this->assertSame([null, 'pending'], [$rows['Gear Garage']->reviewReason, $rows['Gear Garage']->reviewState], 'its own page confirmed it');
        $this->assertSame(['b'], $again['restored']);
        $this->assertSame('pending', $rows['Rim Works']->reviewState, 'the user\'s restore wins');
        $this->assertSame(['cut', $wait], [$rows['Chain Gang']->reviewState, $rows['Chain Gang']->reviewReason], 'still waiting');
    }

    public function test_a_row_held_over_the_row_limit_is_placed_too_and_a_condition_lead_frees_its_place(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Music venues open on Mondays, with their name and website', [
            ['name' => 'venue', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'open_mondays', 'type' => 'boolean', 'required' => true, 'role' => 'value', 'condition' => 'is open on Mondays', 'expected' => 'yes'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
        ], ['mode' => 'search', 'entity_type' => 'music venue'])->id;
        (new \ReflectionProperty($this->svc, 'records'))->getValue($this->svc)->patch($ds, static fn($d): array => ['search' => ['limits' => ['max_rows' => 1]]]);
        $list = 'https://listings.test/venues';
        $seen = ['host' => 'listings.test', 'url' => $list, 'at' => '2026-11-17T10:00:00Z'];
        $mk = fn(string $id, array $fields, string $state = 'pending', ?string $reason = null, array $notes = []) => $this->repo->saveWithNextRev(new DatasetRow($id, $ds, 1, $fields, $seen, [], 50, $state, $reason, 'v:' . $id,
            isset($fields['open_mondays']) ? ['open_mondays' => [['value' => $fields['open_mondays'], 'url' => $list]]] : [], [$seen], notes: $notes));
        // A row held over the limit by an earlier pass end, with no answer: it waits for its own page, never comes back as a result.
        $mk('h', ['venue' => 'The Cellar'], 'cut', RelevanceCuts::HELD, [RelevanceCuts::HELD_NOTE => ['cut' => true, 'reason' => RelevanceCuts::HELD]]);
        $mk('x', ['venue' => 'Blue Room']);
        $mk('y', ['venue' => 'Neon Hall', 'open_mondays' => 'yes']);

        $out = $this->svc->applyRelevance($ds);

        $rows = $this->byName($ds, 'venue');
        $this->assertSame('pending', $rows['Neon Hall']->reviewState, 'the one row meeting the condition takes the one place');
        $this->assertSame(RequestConditions::awaitsReason('is open on Mondays'), $rows['The Cellar']->reviewReason);
        $this->assertArrayNotHasKey(RelevanceCuts::HELD_NOTE, $rows['The Cellar']->notes);
        $this->assertSame(RequestConditions::awaitsReason('is open on Mondays'), $rows['Blue Room']->reviewReason);
        $this->assertSame([], $out['row_limit']['held'], 'no result held: the leads left their places');
    }

    public function test_off_a_drafted_mark_does_nothing(): void
    {
        putenv(Parked::ENV);
        $ds = $this->shops();
        $this->row($ds, 'b', ['shop' => 'Gear Garage', 'prices' => 'from 20'], ['prices' => [['from 20', 'https://guide.test/top-repair-shops']]]);
        $out = $this->svc->applyRelevance($ds);
        $this->assertArrayNotHasKey('conditions', (array) $out);
        $this->assertSame('pending', $this->byName($ds)['Gear Garage']->reviewState);
        $this->assertArrayNotHasKey('conditions', $this->svc->getDataset($ds)->stats);
    }
}
