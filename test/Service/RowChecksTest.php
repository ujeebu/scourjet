<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Judge\KindCheck;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Read\EntryText;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RowChecks, RunServiceFactory, Workbook};
use PHPUnit\Framework\TestCase;

/**
 * Rows a check left unconfirmed wait for the person's check (the operator's rule, 2026-11-20): out of Results, their counts
 * and the default export, listed in the "Needs a check" view with the check's reason; a row the person kept is confirmed.
 * Behind the change that flags them: off, nothing changes. And the snippet of its page that names an entry, for the check to
 * judge a row that shows only an acronym.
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

    public function test_a_row_a_check_left_unconfirmed_needs_a_check_only_while_its_change_is_on_and_until_it_is_kept(): void
    {
        $unsure = self::row('a', 'NeurIPS 2027', [KindCheck::UNCONFIRMED]);
        $this->assertNull(RowChecks::reason($unsure), 'off: nothing changes');
        putenv(Parked::ENV . '=kind_qualifier');
        $this->assertSame('Its own values do not show it is what the request asks for (its topic, specialty or role)', RowChecks::reason($unsure));
        $this->assertNull(RowChecks::reason(self::row('b', 'NeurIPS 2027', [KindCheck::UNCONFIRMED], 'kept')), 'the person kept it: confirmed');
        $this->assertNull(RowChecks::reason(self::row('c', 'ICML 2027', ['unverified'])), 'another flag is no check');
        $this->assertSame('Its own values do not show it is what the request asks for (its topic, specialty or role)', Workbook::gridRow($unsure, ['name', 'city'])['check']);
        $this->assertArrayNotHasKey('check', Workbook::gridRow(self::row('d', 'ICML 2027'), ['name', 'city']));
    }

    public function test_results_counts_and_the_default_export_leave_them_out_and_the_check_view_exports_them(): void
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
        $this->assertSame(['NeurIPS 2027'], $names($svc->exportRows($ds->id, false, true)), 'the "Needs a check" view, exported on request');
        $this->assertSame([['NeurIPS 2027', 'Lyon', 'list.test', 'https://list.test/']], $svc->exportTable($ds->id, false, true)['rows']);
        $this->assertSame(2, $svc->visibleRowCount($ds->id), 'the count the API answers agrees with the export (and the workbook)');
        putenv(Parked::ENV);
        $this->assertCount(3, $svc->exportRows($ds->id), 'off: every row as before');
        $this->assertSame(3, $svc->visibleRowCount($ds->id), 'off: every row, the switch turned off since the count was stored');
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
