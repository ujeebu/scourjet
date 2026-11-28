<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{DatasetRow, PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRowRepository};
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * An export is a native browser download: in a real headless Chrome against a real server (php -S,
 * the deploy path), clicking the Done strip's Export CSV and the Export menu's Excel makes the
 * browser itself download the file (Browser.downloadWillBegin, then completed, named by the server's
 * Content-Disposition), the page stays where it is, and the busy state ends with "Downloaded
 * <name>." once the server's sj_dl cookie shows. No fetch, no blob: what mobile browsers drop.
 * Every download the browser makes is counted, from any of its pages, and the browser reaches this
 * server and nothing else (browser/cdp.mjs): Chrome's own model downloads once landed in the
 * download folder as a third file. Every wait, here and in the driver, ends on an event or a
 * condition with a deadline sized for a loaded machine, never on a fixed delay.
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class ExportDownloadBrowserTest extends TestCase
{
    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_export_dl_');
        mkdir($this->tmp . '/storage');
        mkdir($this->tmp . '/downloads');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_export_dl_');
    }

    public function test_clicking_export_makes_the_browser_download_the_file_and_the_page_stays(): void
    {
        $chrome = $this->binary(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser']);
        $node = $this->binary(['node']);
        $id = $this->seed();
        $this->server = new TestServer(dirname(__DIR__, 2), $this->tmp . '/server.log',
            ['SCOURJET_STORAGE' => $this->tmp . '/storage', 'PATH' => (string) getenv('PATH'), 'HOME' => $this->tmp, 'PHP_CLI_SERVER_WORKERS' => '3',
             'http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9']);

        $json = (string) shell_exec('timeout 300 ' . implode(' ', array_map('escapeshellarg', [$node, __DIR__ . '/browser/export-download.mjs', $chrome,
            $this->server->url('/datasets/' . $id), $this->tmp . '/profile', $this->tmp . '/downloads'])) . ' 2>/dev/null');
        $out = json_decode(trim($json), true);
        $this->assertIsArray($out, 'the driver answered: ' . $json . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? ''));

        // Two downloads, both begun and completed by the browser itself, named by the server.
        $this->assertCount(2, $out['downloads'], json_encode($out));
        [$csv, $xlsx] = $out['downloads'];
        $this->assertSame(['dentists-in-casablanca.csv', 'completed'], [$csv['name'], $csv['state']], json_encode($out));
        $this->assertSame(['dentists-in-casablanca.xlsx', 'completed'], [$xlsx['name'], $xlsx['state']], json_encode($out));
        // The browser renames a finished download into place: wait for both files (a loaded machine is slow).
        $deadline = microtime(true) + 30;
        while (count(array_filter(glob($this->tmp . '/downloads/*') ?: [], static fn($f) => !str_ends_with($f, '.crdownload'))) < 2 && microtime(true) < $deadline) { usleep(50000); }
        $this->assertMatchesRegularExpression('#/datasets/' . $id . '/export\?format=csv&dl=[A-Za-z0-9]{16}$#', $csv['url'], 'a plain GET of the export, with its token');
        $this->assertMatchesRegularExpression('#/datasets/' . $id . '/export\?format=xlsx&dl=[A-Za-z0-9]{16}$#', $xlsx['url']);
        $files = array_map('basename', glob($this->tmp . '/downloads/*') ?: []);
        sort($files);
        $this->assertSame(['dentists-in-casablanca.csv', 'dentists-in-casablanca.xlsx'], $files, json_encode($out));
        $this->assertStringStartsWith("\xEF\xBB\xBF", (string) file_get_contents($this->tmp . '/downloads/dentists-in-casablanca.csv'), 'the CSV keeps its BOM');
        $this->assertStringContainsString('Dr Amal', (string) file_get_contents($this->tmp . '/downloads/dentists-in-casablanca.csv'));
        $this->assertSame("PK\x03\x04", substr((string) file_get_contents($this->tmp . '/downloads/dentists-in-casablanca.xlsx'), 0, 4));

        // The page stayed; each link was busy (Preparing…) and then said the download started.
        $this->assertSame($out['before'], $out['stripAfter']['href']);
        $this->assertSame($out['before'], $out['xlsxAfter']['href']);
        $this->assertStringContainsString('is-busy', $out['stripBusy']);
        $this->assertStringContainsString('Preparing…', $out['stripBusy']);
        $this->assertStringNotContainsString('is-busy', $out['stripAfter']['cls']);
        $this->assertSame('Downloaded dentists-in-casablanca.csv.', trim($out['stripAfter']['toast']), json_encode($out));
        $this->assertSame('Downloaded dentists-in-casablanca.xlsx.', trim($out['xlsxAfter']['toast']), json_encode($out));
    }

    private function seed(): string
    {
        $storage = $this->tmp . '/storage';
        $svc = RunServiceFactory::fileBacked($storage);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($storage . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        $svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'done', 'passes' => 1])->toArray()]);
        foreach (['Dr Amal' => '+212522000001', 'Dr Badr' => '+212522000002'] as $name => $phone) {
            $rid = bin2hex(random_bytes(8));
            (new FileRowRepository($storage . '/rows'))->save(new DatasetRow($rid, $ds->id, 1, ['name' => $name, 'phone' => $phone],
                ['host' => 'clinic.example', 'url' => 'https://clinic.example/c'], [], 80, 'pending', null, $rid));
        }
        return $ds->id;
    }

    /** @param list<string> $names */
    private function binary(array $names): string
    {
        if (getenv('SJ_SKIP_BROWSER')) { $this->markTestSkipped('SJ_SKIP_BROWSER is set'); }
        foreach ($names as $bin) {
            $path = trim((string) shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
            if ($path !== '' && !str_starts_with($path, '/snap/')) { return $path; }
        }
        $this->markTestSkipped('no ' . $names[0]);
    }
}
