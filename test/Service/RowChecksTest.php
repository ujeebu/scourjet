<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Judge\KindCheck;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Read\EntryText;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RowChecks, RowConfirmation, RunServiceFactory, Workbook};
use PHPUnit\Framework\TestCase;

/**
 * Rows a check left unconfirmed stay in the table, partly confirmed (Simo, 2026-12-08: "Keep, mark, export choice"): the
 * flagged cell marked with the check's reason, counted as rows but not as confirmed ones, out of the default export and in
 * it when all rows are asked for, with a "confirmed" column saying what is not; a row the person kept is confirmed. Behind
 * the change that flags them: off, nothing changes. And the snippet of its page that names an entry, for the check to judge
 * a row that shows only an acronym.
 */
final class RowChecksTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->dir = sys_get_temp_dir() . '/sj_rowchecks_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        putenv(Parked::ENV);
        $this->restoreSwitches();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private static function row(string $id, string $name, array $flags = [], string $state = 'pending'): DatasetRow
    {
        $seen = ['host' => 'list.test', 'url' => 'https://list.test/', 'at' => '2026-11-20T12:00:00Z'];
        return new DatasetRow($id, 'd', 1, ['name' => $name, 'city' => 'Lyon'], $seen, [], 50, $state, null, 'name:' . $id,
            ['name' => [['value' => $name] + $seen + ($flags !== [] ? ['flags' => $flags] : [])], 'city' => [['value' => 'Lyon'] + $seen]], [$seen]);
    }

    public function test_a_row_a_check_left_unconfirmed_is_partly_confirmed_only_while_its_change_is_on_and_until_it_is_kept(): void
    {
        $unsure = self::row('a', 'NeurIPS 2027', [KindCheck::UNCONFIRMED]);
        $this->assertNull(RowChecks::reason($unsure), 'off: nothing changes');
        putenv(Parked::ENV . '=kind_qualifier');
        $this->assertSame('Its own values do not show it is what the request asks for (its topic, specialty or role)', RowChecks::reason($unsure));
        $this->assertNull(RowChecks::reason(self::row('b', 'NeurIPS 2027', [KindCheck::UNCONFIRMED], 'kept')), 'the person kept it: confirmed');
        $this->assertNull(RowChecks::reason(self::row('c', 'ICML 2027', ['unverified'])), 'another flag is no check');
        $g = Workbook::gridRow($unsure, ['name', 'city']);
        $why = 'Not confirmed: its own values do not show it is what the request asks for (its topic, specialty or role)';
        $this->assertSame(['partly', [$why, null], $why], [$g['level'] ?? null, $g['unconfirmed'] ?? null, $g['unconfirmed_said'] ?? null], 'its name cell marked, with the reason');
        $this->assertArrayNotHasKey('level', Workbook::gridRow(self::row('d', 'ICML 2027'), ['name', 'city']), 'a confirmed row carries no mark');
        $this->assertSame(RowConfirmation::CONFIRMED, RowConfirmation::level(self::row('b', 'NeurIPS 2027', [KindCheck::UNCONFIRMED], 'kept')));
    }

    public function test_the_table_counts_them_the_default_export_leaves_them_out_and_all_rows_brings_them_with_what_is_not_confirmed(): void
    {
        putenv(Parked::ENV . '=kind_qualifier');
        $svc = RunServiceFactory::fileBacked($this->dir, new FakeLlm(), null, false);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Artificial intelligence conferences in Europe in 2027',
            [['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'city', 'type' => 'string']], ['mode' => 'search', 'entity_type' => 'conference']);
        $repo = new FileRowRepository($this->dir . '/rows');
        foreach ([self::row('a', 'NeurIPS 2027', [KindCheck::UNCONFIRMED]), self::row('b', 'ICML 2027'), self::row('c', 'World Congress on Robotics', [KindCheck::UNCONFIRMED], 'kept')] as $r) {
            $repo->saveWithNextRev($r->with(['datasetId' => $ds->id]));
        }
        $names = static fn(array $rows): array => array_map(static fn(DatasetRow $r): string => (string) $r->fields['name'], $rows);
        $this->assertSame(['ICML 2027', 'World Congress on Robotics'], $names($svc->exportRows($ds->id)), 'the default export: confirmed rows and the ones kept');
        $this->assertSame(['NeurIPS 2027', 'ICML 2027', 'World Congress on Robotics'], $names($svc->exportRows($ds->id, false, true)), 'all rows, on request');
        $all = $svc->exportTable($ds->id, false, true);
        $this->assertSame(['name', 'city', 'confirmed', 'source_host', 'source_url'], $all['header']);
        $this->assertSame(['NeurIPS 2027', 'Lyon', 'partly: Not confirmed: its own values do not show it is what the request asks for (its topic, specialty or role)',
            'list.test', 'https://list.test/'], $all['rows'][0]);
        $this->assertSame('yes', $all['rows'][1][2]);
        $this->assertNotContains('confirmed', $svc->exportTable($ds->id)['header'], 'the confirmed rows alone need no such column');
        $this->assertSame([3, 2], [$svc->visibleRowCount($ds->id), $svc->confirmedRowCount($ds->id)], 'every row in the table, two of them confirmed');
        putenv(Parked::ENV);
        $this->assertCount(3, $svc->exportRows($ds->id), 'off: every row as before');
        $this->assertSame([3, 3], [$svc->visibleRowCount($ds->id), $svc->confirmedRowCount($ds->id)], 'off: every row confirmed, the switch turned off since the count was stored');
    }

    public function test_an_entrys_snippet_is_what_its_page_says_where_it_names_it_bounded_and_from_the_page_in_hand(): void
    {
        $page = "## Conferences\n\n**[NeurIPS 2027](https://neurips.test/)** — Neural Information Processing Systems, the annual machine learning conference, Barcelona.\n\n"
            . '<p>Other entry</p>';
        $plain = EntryText::plain($page);
        $this->assertSame('NeurIPS 2027 — Neural Information Processing Systems, the annual machine learning conference, Barcelona. Other entry', EntryText::of('NeurIPS 2027', $plain));
        $this->assertSame('', EntryText::of('ICCV-27', $plain), 'not named on the page: none');
        $this->assertSame('', EntryText::of('AI', $plain), 'a name too short to look for');
        $long = EntryText::of('NeurIPS', EntryText::plain('NeurIPS ' . str_repeat('word ', 100)));
        $this->assertLessThanOrEqual(EntryText::MAX, mb_strlen($long));
        $this->assertStringEndsWith('word', $long, 'ended at a word');
    }
}
