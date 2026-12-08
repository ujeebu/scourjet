<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{DatasetRow, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider};

/** The Export menu on the workbook and GET /datasets/{id}/export?format=csv|xlsx|tsv[&complete=1]. */
class ExportMenuTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($this->svc);
    }

    private function seed(?array $search = null): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'required' => true],
            ['name' => 'phone', 'type' => 'string'],
        ]);
        if ($search !== null) {
            $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with($search)->toArray()]);
        }
        $this->addRow($ds->id, ['name' => 'Dr Amal', 'phone' => '+212522000001']);
        $this->addRow($ds->id, ['name' => 'Dr Partial', 'phone' => '']);
        $this->addRow($ds->id, ['name' => 'Dr Cut', 'phone' => '+212522000003'], 'cut');
        return $ds->id;
    }

    private function addRow(string $dsId, array $fields, string $state = 'pending'): void
    {
        $id = bin2hex(random_bytes(8));
        (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow(
            $id, $dsId, 1, $fields, ['host' => 'clinic.example', 'url' => 'https://clinic.example/c'], [], 80, $state, null, $id,
        ));
    }

    /**
     * The export asks which rows (Simo, 2026-12-08): the confirmed ones by default, all of them with rows=all, each then saying
     * in a Confirmed column whether it is ("yes") or what is not ("partly: ..."). The menu says both counts, the toolbar too.
     */
    public function test_the_export_takes_the_confirmed_rows_unless_all_are_asked_for(): void
    {
        $id = $this->seed();
        $repo = new FileRowRepository($this->tmpDir . '/rows');
        foreach ($repo->forDataset($id) as $r) {
            if (($r->fields['name'] ?? '') !== 'Dr Partial') { continue; }
            $repo->modify($id, $r->id, static fn(DatasetRow $x): DatasetRow => $x->with(['fields' => ['name' => 'Dr Partial', 'phone' => '+212522000002'],
                'notes' => [\App\Lib\Harvester\Service\RowConfirmation::NOTE => ['phone' => ['code' => 'request_condition', 'value' => '', 'url' => '']]]]));
        }
        $lines = static fn(string $csv): array => array_map(static fn(string $l): array => str_getcsv($l, ',', '"', ''), array_values(array_filter(explode("\n", trim(ltrim($csv, "\u{FEFF}"))))));

        $confirmed = $lines($this->get('/datasets/' . $id . '/export?format=csv')->assertOk()->getBody());
        $this->assertSame(['Dr Amal'], array_column(array_slice($confirmed, 1), 1));
        $this->assertNotContains('confirmed', $confirmed[0], 'no Confirmed column: every row is');

        $all = $lines($this->get('/datasets/' . $id . '/export?format=csv&rows=all')->assertOk()->getBody());
        $at = array_search('confirmed', $all[0], true);
        $this->assertNotFalse($at, 'a Confirmed column');
        $this->assertSame(['source_host', 'source_url'], array_slice($all[0], $at + 1, 2), 'after the columns, before the sources');
        $byName = array_column(array_slice($all, 1), $at, 1);
        ksort($byName);   // the rows in arrival order: two saved in the same instant come in either order
        $this->assertSame(['Dr Amal' => 'yes', 'Dr Partial' => 'partly: Phone not confirmed: read as "+212522000002" on clinic.example'], $byName);
        $this->assertArrayNotHasKey('Dr Cut', $byName, 'a cut row is never exported');
        $this->get('/datasets/' . $id . '/export?format=tsv&rows=all&complete=1')->assertOk()->assertSee('Dr Partial')->assertSee('partly: ');

        $page = $this->get('/datasets/' . $id)->assertOk();
        $page->assertSee('Confirmed rows <small data-export-confn>1</small>', false)->assertSee('All rows <small data-export-alln>2</small>', false);
        $this->assertMatchesRegularExpression('#id="wb-count">2</span> <span id="wb-count-noun">rows</span><span id="wb-conf"> · <span class="n" id="wb-confirmed" data-n="1">1</span> confirmed#', $page->getBody());
    }

    public function test_export_complete_only_drops_rows_missing_values(): void
    {
        $id = $this->seed();
        $all = $this->get('/datasets/' . $id . '/export?format=csv')->assertOk();
        $all->assertSee('Dr Amal')->assertSee('Dr Partial')->assertSee('source_host')->assertSee('https://clinic.example/c');
        $this->get('/datasets/' . $id . '/export?format=csv&complete=1')->assertOk()
            ->assertSee('Dr Amal')->assertDontSee('Dr Partial');
        $this->get('/datasets/' . $id . '/export?format=tsv&complete=1')->assertOk()
            ->assertSee('Dr Amal')->assertDontSee('Dr Partial');
    }

    public function test_without_ext_zip_excel_is_hidden_and_xlsx_answers_with_a_friendly_error(): void
    {
        $id = $this->seed();
        $this->get('/datasets/' . $id)->assertOk()->assertSee('format=xlsx');
        $prev = \App\Lib\Harvester\XlsxWriter::$zipClass;
        \App\Lib\Harvester\XlsxWriter::$zipClass = 'No\\Such\\ZipArchive';
        try {
            $this->get('/datasets/' . $id)->assertOk()->assertDontSee('format=xlsx')->assertSee('format=csv');
            $this->get('/datasets/' . $id . '/export?format=xlsx')->assertStatus(503)->assertSee('Excel export isn');
        } finally {
            \App\Lib\Harvester\XlsxWriter::$zipClass = $prev;
        }
    }

    public function test_export_rejects_malformed_ids_and_sends_a_safe_filename(): void
    {
        // A record whose id is outside the id pattern (here a dot) is not exportable by URL.
        $odd = \App\Lib\Harvester\Domain\Dataset::fromArray(array_replace(
            $this->svc->getDataset($this->seed())->toArray(), ['id' => 'odd.id']));
        (new \App\Lib\Harvester\Repository\File\FileDatasetRepository($this->tmpDir . '/datasets'))->save($odd);
        $this->get('/datasets/odd.id/export?format=csv')->assertNotFound();
        $id = $this->seed();
        $res = $this->get('/datasets/' . $id . '/export?format=csv')->assertOk();
        // Named after the search, so a downloads folder says what each file holds.
        $this->assertSame('attachment; filename="dentists-in-casablanca.csv"; filename*=UTF-8\'\'dentists-in-casablanca.csv', $res->getHeader('Content-Disposition'));
        $this->assertSame('attachment; filename="dentists-in-casablanca.xlsx"; filename*=UTF-8\'\'dentists-in-casablanca.xlsx', $this->get('/datasets/' . $id . '/export?format=xlsx')->assertOk()->getHeader('Content-Disposition'));
    }

    public function test_an_export_is_a_native_download_with_both_file_names_never_cached_or_sniffed(): void
    {
        $id = $this->seed(['status' => 'done', 'passes' => 1]);
        foreach (['csv' => 'text/csv; charset=utf-8', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'] as $fmt => $type) {
            $r = $this->get('/datasets/' . $id . '/export?format=' . $fmt)->assertOk();
            $this->assertSame('attachment; filename="dentists-in-casablanca.' . $fmt . '"; filename*=UTF-8\'\'dentists-in-casablanca.' . $fmt, $r->getHeader('Content-Disposition'));
            $this->assertSame($type, $r->getHeader('Content-Type'));
            $this->assertSame('no-store', $r->getHeader('Cache-Control'));
            $this->assertSame('nosniff', $r->getHeader('X-Content-Type-Options'));
            $this->assertSame((string) strlen($r->getBody()), $r->getHeader('Content-Length'));
            $this->assertSame('', $r->getHeader('Set-Cookie'), 'no token asked: no cookie');
        }
        // POST (pages rendered before the change) still downloads.
        $this->post('/datasets/' . $id . '/export', ['format' => 'csv'])->assertOk()->assertSee('Dr Amal');
    }

    public function test_the_download_token_cookie_is_set_only_for_a_plain_token(): void
    {
        $id = $this->seed();
        $r = $this->get('/datasets/' . $id . '/export?format=csv&dl=Ab3dEf7hIj9kLm1n')->assertOk();
        $this->assertSame('sj_dl=Ab3dEf7hIj9kLm1n; Max-Age=60; Path=/; SameSite=Lax', $r->getHeader('Set-Cookie'), 'readable by the page (not HttpOnly), a minute');
        foreach (['short1', str_repeat('a', 33), 'bad;token=1', 'abc%0D%0ASet-Cookie:x', '<script>12345'] as $bad) {
            $this->assertSame('', $this->get('/datasets/' . $id . '/export?format=csv&dl=' . rawurlencode($bad))->assertOk()->getHeader('Set-Cookie'), $bad);
        }
        $_SERVER['HTTPS'] = 'on';
        try { $this->assertStringEndsWith('; Secure', (string) \App\Controllers\DatasetController::downloadCookie('Ab3dEf7hIj9kLm1n')); }
        finally { unset($_SERVER['HTTPS']); }
    }

    public function test_every_export_control_is_a_plain_get_link(): void
    {
        $id = $this->seed(['status' => 'done', 'passes' => 1]);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<a class="btn primary strip-export" href="/datasets/' . $id . '/export\?format=csv" data-export-link data-export-name="dentists-in-casablanca\.csv">Export CSV</a>#', $page);
        $this->assertStringContainsString('href="/datasets/' . $id . '/export?format=csv" data-export-link data-export-name="dentists-in-casablanca.csv" data-export-fmt="csv"', $page);
        $this->assertStringNotContainsString('data-download', $page, 'no form or link the script downloads as a blob');
        $this->assertDoesNotMatchRegularExpression('#<form[^>]*/export#', $page);
    }

    public function test_the_file_name_is_plain_ascii_and_falls_back_to_the_id(): void
    {
        $ds = static fn(string $name, string $objective = ''): object => (object) ['name' => $name, 'objective' => $objective];
        $this->assertSame('cafes-a-sao-paulo-avec-wi-fi', \App\Controllers\DatasetController::exportFileName($ds('Cafés à São Paulo avec "Wi-Fi"'), 'abc'));
        $this->assertSame('abc', \App\Controllers\DatasetController::exportFileName($ds('مطاعم في الرباط'), 'abc'), 'nothing usable in ASCII: the id');
        $this->assertSame('abc', \App\Controllers\DatasetController::exportFileName(null, 'abc'));
        $long = \App\Controllers\DatasetController::exportFileName($ds(str_repeat('conference ', 20)), 'abc');
        $this->assertLessThanOrEqual(60, strlen($long));
        $this->assertStringEndsNotWith('-', $long);
        $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $long);
    }

    public function test_tsv_export_for_clipboard(): void
    {
        $id = $this->seed();
        $res = $this->get('/datasets/' . $id . '/export?format=tsv')->assertOk();
        $this->assertStringContainsString('text/plain', $res->getHeader('Content-Type'));
        $lines = explode("\n", rtrim($res->getBody(), "\n"));
        $this->assertSame("name\tphone\tsource_host\tsource_url", $lines[0]);
        $this->assertCount(3, $lines);   // header + the two rows that are not cut
        $this->assertContains("Dr Amal\t+212522000001\tclinic.example\thttps://clinic.example/c", $lines);
    }

    public function test_export_excludes_cut_rows(): void
    {
        $id = $this->seed();
        foreach (['csv', 'tsv'] as $format) {
            $this->get('/datasets/' . $id . '/export?format=' . $format)->assertOk()->assertDontSee('Dr Cut');
        }
        $xlsx = $this->get('/datasets/' . $id . '/export?format=xlsx')->assertOk();
        $this->assertStringContainsString('spreadsheetml', $xlsx->getHeader('Content-Type'));
        $path = $this->tmpDir . '/out.xlsx';
        file_put_contents($path, $xlsx->getBody());
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('Dr Amal', $sheet);
        $this->assertStringNotContainsString('Dr Cut', $sheet);
    }

    public function test_unknown_format_is_rejected_and_post_still_downloads_csv(): void
    {
        $id = $this->seed();
        $this->assertSame(400, $this->get('/datasets/' . $id . '/export?format=pdf')->getStatus());
        $this->post('/datasets/' . $id . '/export', [])->assertOk()->assertSee('Dr Amal');
    }

    public function test_export_label_says_snapshot_while_running(): void
    {
        $running = $this->seed(['status' => 'running']);
        $this->get('/datasets/' . $running)->assertOk()
            ->assertSee('Exports the 2 rows so far')
            ->assertSee('format=xlsx')->assertSee('data-copy-all')->assertSee('Complete rows only');

        $done = $this->seed(['status' => 'done']);
        $this->get('/datasets/' . $done)->assertOk()
            ->assertSee('Exports all 2 rows')->assertDontSee('rows so far');
    }

    private function unzipSheet(string $body): string
    {
        $path = $this->tmpDir . '/x' . uniqid() . '.xlsx';
        file_put_contents($path, $body);
        $zip = new \ZipArchive();
        $zip->open($path);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        return $xml;
    }

    public function test_formula_cells_are_neutralised_in_csv_and_tsv_but_phones_are_not(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'x', [['name' => 'name', 'type' => 'string'], ['name' => 'phone', 'type' => 'string']]);
        foreach (['=1+1', '@SUM(A1)', '-2+3*cmd', "\t=x", '+212 522 000 001', '-12.5'] as $v) {
            $this->addRow($ds->id, ['name' => $v, 'phone' => 'ok']);
        }
        $csv = $this->get('/datasets/' . $ds->id . '/export?format=csv')->getBody();
        $tsv = $this->get('/datasets/' . $ds->id . '/export?format=tsv')->getBody();
        foreach ([$csv, $tsv] as $out) {
            $this->assertStringContainsString("'=1+1", $out);
            $this->assertStringContainsString("'@SUM(A1)", $out);
            $this->assertStringContainsString("'-2+3*cmd", $out);
            $this->assertStringContainsString("'=x", $out);   // the cell's leading tab is trimmed, the rest guarded
            $this->assertStringNotContainsString("'+212", $out);
            $this->assertStringNotContainsString("'-12.5", $out);
            $this->assertStringContainsString('+212 522 000 001', $out);
        }
        // The v1 API's CSV delivery target uses the same guard.
        $path = $this->tmpDir . '/api.csv';
        $this->svc->export($ds->id, 'csv', ['path' => $path]);
        $api = (string) file_get_contents($path);
        $this->assertStringContainsString("'=1+1", $api);
        $this->assertStringContainsString('+212 522 000 001', $api);
        $this->assertStringNotContainsString("'+212", $api);
    }

    public function test_list_fields_and_bad_utf8_export_the_same_in_every_format(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'x', [['name' => 'name', 'type' => 'string'], ['name' => 'tags', 'type' => 'string']]);
        $this->addRow($ds->id, ['name' => 'Café ok', 'tags' => ['a', 'b']]);
        $csv = $this->get('/datasets/' . $ds->id . '/export?format=csv')->getBody();
        $tsv = $this->get('/datasets/' . $ds->id . '/export?format=tsv')->getBody();
        $xlsx = $this->unzipSheet($this->get('/datasets/' . $ds->id . '/export?format=xlsx')->getBody());
        foreach (['csv' => $csv, 'tsv' => $tsv, 'xlsx' => $xlsx] as $fmt => $out) {
            $this->assertStringContainsString('a, b', $out, $fmt);
            $this->assertStringContainsString('a, b', $out);
            $this->assertStringNotContainsString('Array', $out);
            $this->assertTrue(mb_check_encoding($out, 'UTF-8'));
        }
        // Invalid UTF-8 can't be stored (the row file is JSON), but a row in memory is scrubbed
        // by the same path the CSV target now uses.
        $row = new DatasetRow('r1', $ds->id, 1, ['name' => "Caf\xE9 ok", 'tags' => ['a']], ['host' => 'h.example', 'url' => ''], [], 80, 'pending', null, 'r1');
        $path = $this->tmpDir . '/bad.csv';
        (new \App\Lib\Harvester\Port\Default\CsvDeliveryTarget())->deliver($this->svc->getDataset($ds->id), [$row], ['path' => $path]);
        $out = (string) file_get_contents($path);
        $this->assertTrue(mb_check_encoding($out, 'UTF-8'));
        $this->assertStringNotContainsString('Array', $out);
        $this->assertSame(explode("\t", explode("\n", $tsv)[1])[0], str_getcsv(explode("\n", $csv)[1], ',', '"', '')[1]);
    }
}
