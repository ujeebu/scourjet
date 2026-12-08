<?php
namespace App\Test\Service;

use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RelevanceCuts, RunService, RunServiceFactory};
use App\Lib\Harvester\Validators\{RequestRanges, RunDate};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The operator's search 52a7da2e03f4deb1 (IT tenders in EU countries, deadline on or after 1 February 2027) read three rows that
 * passed its checks (from vortal.biz, evergabe-online.de, buy.tns.org) and kept none: the pass end cut them (a deadline outside
 * the requested range, a deadline it could not read as a date, a buyer outside the place) and its Activity said nothing of why,
 * since a range is said only when almost every value read falls outside it (ten values at least). The pass end now says each
 * cut it made, every time (RelevanceCuts::cutNotice, said by RunCoordinator). Rows made up after the run's kinds of values.
 */
final class CutReasonNoticeTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;
    private RunService $svc;
    private FileRowRepository $repo;

    protected function setUp(): void
    {
        $this->clearSwitches();
        RunDate::fix('2026-11-25');
        $this->dir = TestDir::make('sj_cut_notice_');
        $this->svc = RunServiceFactory::fileBacked($this->dir);
        $this->repo = new FileRowRepository($this->dir . '/rows');
    }

    protected function tearDown(): void
    {
        RunDate::fix(null);
        \App\Lib\Harvester\Language\ValueLocale::forSearch([]);
        TestDir::remove($this->dir, 'sj_cut_notice_');
        $this->restoreSwitches();
    }

    private function search(): string
    {
        return $this->svc->createCustomDataset(WorkspaceContext::default(),
            'Open public tenders for IT services issued by public buyers in EU countries, with submission deadline on or after 1 February 2027', [
                ['name' => 'tender_title', 'type' => 'string', 'required' => true, 'role' => 'identity'],
                ['name' => 'buyer', 'type' => 'string'],
                ['name' => 'buyer_country', 'type' => 'string'],
                ['name' => 'deadline', 'type' => 'date'],
                ['name' => 'link', 'type' => 'url', 'role' => 'meta'],
            ], ['mode' => 'search', 'serp_location' => ['European Union'], 'serp_lang' => 'en', 'languages' => ['en'], 'request_language' => 'en',
                'constraints' => [['column' => 'deadline', 'comparison' => 'at_least', 'bound' => '2027-02-01']]])->id;
    }

    private function row(string $ds, string $id, string $title, string $buyer, string $country, string $deadline, string $host): void
    {
        $seen = ['host' => $host, 'url' => "https://$host/notice/$id", 'at' => '2026-11-25T09:00:00Z'];
        $fields = ['tender_title' => $title, 'buyer' => $buyer, 'buyer_country' => $country, 'deadline' => $deadline, 'link' => $seen['url']];
        $fs = [];
        foreach ($fields as $k => $v) { $fs[$k] = [['value' => $v] + $seen]; }
        $this->repo->saveWithNextRev(new DatasetRow($id, $ds, 1, $fields, $seen, [], 50, 'pending', null, 'raw:' . $id, $fs, [$seen], null, 0, []));
    }

    public function test_the_pass_end_says_why_it_cut_each_row_it_read(): void
    {
        $this->parked([], ['multi_country_reading']);   // on as committed; its own reading of such bounds: ToldDayTest
        $ds = $this->search();
        $this->row($ds, 'p1', 'Aquisição de serviços de suporte informático', 'Município de Braga', 'Portugal', '2026-12-18', 'vortal.biz');
        // Its page, saved when it was read, shows the deadline beside the tender: a cut confirmed (unconfirmed, it would stay, marked).
        (new \App\Lib\Harvester\Read\PageCache($this->dir . '/cache/' . $ds))->put('https://vortal.biz/notice/p1', 'html-text',
            '<html><body><h1>Aquisição de serviços de suporte informático</h1><p>Entidade: Município de Braga</p><p>Prazo: 2026-12-18</p></body></html>', 0, 'html');
        $this->row($ds, 'd1', 'Rahmenvertrag IT-Dienstleistungen', 'Stadt Kassel', 'Deutschland', 'Q1 2027', 'evergabe-online.de');
        $this->row($ds, 'u1', 'IT consulting services', 'State of Tennessee', 'United States', '2027-03-01', 'buy.tns.org');

        $cuts = $this->svc->applyRelevance($ds);

        $states = [];
        foreach ($this->svc->rows($ds, ['includeCut' => true]) as $r) { $states[$r->id] = [$r->reviewState, $r->reviewReason]; }
        $this->assertSame(['cut', 'Deadline before 2027-02-01 (2026-12-18)'], $states['p1'], 'a deadline before the day asked, said plainly');
        $this->assertSame(['pending', null], $states['d1'], 'a deadline that is no whole date: stays in the table, marked');
        $this->assertSame(['cut', 'outside European Union'], $states['u1']);
        $this->assertSame(['deadline' => 'on or after 2027-02-01; naming 2027'], $cuts['range']['bounds'], 'multi_country_reading off: the request\'s year is required of the deadline too');
        $this->assertSame([], $cuts['range']['notices'], 'three values: not "almost every"');

        $this->assertSame('1 row was cut: its deadline is outside the range the request names (on or after 2027-02-01; naming 2027): "2026-12-18". '
            . '1 row stays in the table, partly confirmed: its deadline is not confirmed within the range the request names (on or after 2027-02-01; naming 2027): "Q1 2027". '
            . '1 row was cut: outside European Union.', RelevanceCuts::cutNotice($cuts));

        // A second pass end cuts nothing new: nothing to say again.
        $this->assertSame('', RelevanceCuts::cutNotice($this->svc->applyRelevance($ds)));
    }

    public function test_many_cut_values_are_quoted_a_few_and_counted(): void
    {
        $cuts = ['range' => ['why' => [
            'a' => ['class' => 'out', 'field' => 'deadline', 'value' => '2026-12-01'], 'b' => ['class' => 'out', 'field' => 'deadline', 'value' => '2026-12-02'],
            'c' => ['class' => 'out', 'field' => 'deadline', 'value' => '2026-12-03'], 'd' => ['class' => 'out', 'field' => 'deadline', 'value' => '2026-12-04'],
            'e' => ['class' => 'unconfirmed', 'field' => 'deadline', 'value' => ''],
        ], 'bounds' => ['deadline' => 'on or after 2027-02-01']]];
        $this->assertSame('4 rows were cut: their deadline is outside the range the request names (on or after 2027-02-01): "2026-12-01", "2026-12-02", "2026-12-03" and 1 more. '
            . '1 row stays in the table, partly confirmed: its deadline is not confirmed within the range the request names (on or after 2027-02-01): none read.', RelevanceCuts::cutNotice($cuts));
        $this->assertSame('', RelevanceCuts::cutNotice(null));
        $this->assertSame('', RelevanceCuts::cutNotice(['location' => 'Lisbon', 'cut' => [], 'range' => ['why' => []]]));
    }

    public function test_a_range_in_words(): void
    {
        $this->assertSame('on or after 2027-02-01', RequestRanges::describe(['after' => '2027-02-01']));
        $this->assertSame('at least 100000', RequestRanges::describe(['min' => 100000]));
        $this->assertSame('in 2027', RequestRanges::describe(['year_min' => 2027, 'year_max' => 2027]));
        $this->assertSame('on or before 2026-12-31; naming 2025 or 2026', RequestRanges::describe(['regex' => '\b(2025|2026)\b', 'before' => '2026-12-31']));
        $this->assertSame('one of OLED, QD-OLED', RequestRanges::describe(['in' => ['OLED', 'QD-OLED']]));
    }
}
