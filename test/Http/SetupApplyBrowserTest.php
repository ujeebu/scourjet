<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{DatasetRow, PlanStatus, PlanVersion, Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRowRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory};
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Details, Setup in a real headless Chrome against a real server (php -S): summary first, Edit
 * opens just that group's form in place (a bottom sheet on a phone, with no sideways scroll),
 * Cancel puts it back unsaved, a limit saved while a pass runs saves with no question, and a change
 * that asks (Reading pages) opens "Apply this change": its options with From the next pass checked,
 * Stop and start over turning Apply into a danger button, Esc saving nothing, Apply saving with the
 * choice and focus back on the group's Edit. Stop and start over's Apply asks once more, over the
 * dialog, with Start over's words and the row count: Cancel or Esc there go back to the dialog and
 * send nothing; only its OK sends the change with apply=restart.
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class SetupApplyBrowserTest extends TestCase
{
    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_setup_apply_');
        mkdir($this->tmp . '/storage');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_setup_apply_');
    }

    public function test_setup_edits_one_group_at_a_time_and_a_save_while_a_pass_runs_asks_first(): void
    {
        $chrome = $this->binary(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser']);
        $node = $this->binary(['node']);
        $id = $this->seed();
        $this->server = new TestServer(dirname(__DIR__, 2), $this->tmp . '/server.log',
            ['SCOURJET_STORAGE' => $this->tmp . '/storage', 'PATH' => (string) getenv('PATH'), 'HOME' => $this->tmp, 'PHP_CLI_SERVER_WORKERS' => '4',
             'http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9']);

        $json = (string) shell_exec('timeout 300 ' . implode(' ', array_map('escapeshellarg', [$node, __DIR__ . '/browser/setup-apply.mjs', $chrome,
            $this->server->url('/datasets/' . $id . '#details=setup'), $this->tmp . '/profile'])) . ' 2>/dev/null');
        $out = json_decode(trim($json), true);
        $this->assertIsArray($out, 'the driver answered: ' . $json . "\n" . @file_get_contents($this->tmp . '/server.log'));
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? ''));
        $o = json_encode($out);

        // Summary first: every group's form closed, the short nav on top.
        $this->assertTrue($out['loaded'], $o);
        $this->assertSame(0, $out['start']['open'], $o);
        $this->assertGreaterThanOrEqual(5, $out['start']['forms'], $o);   // no After each run form (nothing sends a run's rows yet), no providers form (Settings, Routing)
        $this->assertSame(['What', 'Limits', 'Behaviour', 'Duplicates', 'Danger'], $out['start']['nav'], $o);

        // Edit: just Limits, in place, its summary out of the way, the first field focused.
        $this->assertTrue($out['edit']['editing'] && $out['edit']['formShown'], $o);
        $this->assertFalse($out['edit']['sumShown'], $o);
        $this->assertSame('static', $out['edit']['position'], $o);
        $this->assertSame(0, $out['edit']['others'], $o);
        $this->assertSame('budget[max_rows]', $out['edit']['focus'], $o);
        // Cancel: closed, nothing kept; opening it again shows the saved value.
        $this->assertFalse($out['cancel']['editing'] || $out['cancel']['formShown'], $o);
        $this->assertStringContainsString('up to 500', $out['cancel']['summary'], $o);
        $this->assertSame('500', $out['reopen']['rows'], $o);

        // A limit saved while the pass runs: no question, saved, said in the group and the toast, focus back on its Edit.
        $this->assertTrue($out['saved'], $o);
        $this->assertFalse($out['afterLimits']['dialog'], $o);
        $this->assertStringContainsString('up to 400', $out['afterLimits']['summary'], $o);
        $this->assertSame('Saved. The search uses them from its next run.', trim($out['afterLimits']['note']), $o);
        $this->assertSame('Setup saved. The current run keeps its limits. The next decision and the runs after it use the new ones.', trim($out['afterLimits']['toast']), $o);
        $this->assertTrue($out['afterLimits']['focus'], $o);

        // Reading pages saved while the pass runs: the dialog, From the next pass checked and focused.
        $this->assertTrue($out['asked'], $o);
        $this->assertSame(['next*', 'restart'], $out['dialog']['options'], $o);
        $this->assertSame('Apply', $out['dialog']['ok'], $o);
        $this->assertSame('next', $out['dialog']['focus'], $o);
        $this->assertStringStartsWith('Stop and start over|', $out['restartOk'], $o);
        $this->assertStringContainsString('danger', $out['restartOk'], $o);
        // Esc: the dialog closes, the sheet and the form stay, nothing saved.
        $this->assertFalse($out['afterEsc']['dialog'], $o);
        $this->assertTrue($out['afterEsc']['sheetOpen'], $o);
        $this->assertFalse($out['savedAfterEsc'], $o);
        // Apply: saved, said in the group, focus back on its Edit.
        $this->assertTrue($out['appliedNext'], $o);
        $this->assertStringContainsString('Off: the listing only', $out['afterApply']['summary'], $o);
        $this->assertSame('Saved. Applies from the next run.', trim($out['afterApply']['note']), $o);
        $this->assertTrue($out['afterApply']['focus'], $o);
        $this->assertFalse($out['afterApply']['dialog'], $o);

        // Stop and start over: Apply opens Start over's confirm over the dialog, with the rows it deletes, nothing sent yet.
        $this->assertTrue($out['askedAgain'], $o);
        $this->assertTrue($out['confirm']['open'] && $out['confirm']['onTop'] && $out['confirm']['dialog'], $o);
        $this->assertSame(['Stop and start over', 'Delete and start over', true, 0], [$out['confirm']['title'], $out['confirm']['ok'], $out['confirm']['okDanger'], $out['confirm']['posts']], $o);
        $this->assertStringStartsWith("Start this search over? The 2 rows found, your keep and cut marks, your notes and the run history are deleted. This can't be undone.", $out['confirm']['msg'], $o);
        // Cancel, or Esc, there: back to the dialog, Stop and start over still chosen, its Apply focused, nothing sent.
        foreach (['afterConfirmCancel', 'afterConfirmEsc'] as $k) {
            $this->assertSame(['confirmOpen' => false, 'dialog' => true, 'checked' => 'restart', 'focus' => true], $out[$k], $k . ': ' . $o);
        }
        $this->assertSame([0, 0], [$out['postsAfterCancel'], $out['postsAfterEsc']], 'nothing is sent before the OK: ' . $o);
        // OK: the change goes with apply=restart, once.
        $this->assertSame([['apply' => 'restart', 'apply_confirmed' => '1', 'group' => 'reading', 'enrich' => 'auto']], $out['restartSent']['posts'], $o);
        $this->assertFalse($out['restartSent']['dialog'] || $out['restartSent']['confirmOpen'], $o);

        // The section nav: a jump scrolls the pane only, the tab row and the nav stay in view, the heading
        // shows below the nav, marked and focused, at both widths.
        $this->assertTrue($out['loadedForNav'], $o);
        foreach (['navDesktop', 'navPhone'] as $k) {
            $this->assertCount(5, $out[$k], $o);
            $names = ['ss-limits' => 'Limits', 'ss-duplicates' => 'Duplicates', 'ss-danger' => 'Danger', 'ss-behaviour' => 'Behaviour', 'ss-what' => 'What'];
            foreach ($out[$k] as $j) {
                $this->assertSame(0, $j['sheetTop'], $k . ' ' . $j['id'] . ': the sheet itself never scrolls');
                $this->assertTrue($j['tabsShown'], $k . ' ' . $j['id'] . ': the tab row stays in view');
                $this->assertTrue($j['navShown'], $k . ' ' . $j['id'] . ': the section nav stays in view');
                $this->assertTrue($j['headingBelowNav'], $k . ' ' . $j['id'] . ': the heading shows below the nav');
                $this->assertSame($names[$j['id']], $j['current'], $k . ' ' . $j['id'] . ': marked in the nav');
                $this->assertTrue($j['focused'], $k . ' ' . $j['id'] . ': the focus moved to the section');
            }
        }

        // Phone: a bottom sheet over the page, no sideways scroll; Cancel closes it.
        $this->assertTrue($out['phoneLoaded'], $o);
        $this->assertSame('fixed', $out['phone']['position'], $o);
        $this->assertSame($out['phone']['viewport'], $out['phone']['bottom'], $o);
        $this->assertTrue($out['phone']['sumShown'], 'the summary stays behind the sheet: ' . $o);
        $this->assertSame(0, $out['phoneScroll'], $o);
        $this->assertTrue($out['sheetOverNav'], 'the bottom sheet covers the section nav: ' . $o);
        $this->assertFalse($out['phoneCancel']['editing'], $o);

        // Stop beside Pause in the command center (spec 6.4), in view on a phone; its confirm first.
        $this->assertSame('Stop', $out['stopButton']['text'], $o);
        $this->assertTrue($out['stopButton']['besidePause'] && $out['stopButton']['inView'], $o);
        $this->assertTrue($out['stopConfirm']['open'], $o);
        $this->assertSame(['Stop this search?', "The 2 rows found so far are kept. It won't run again until you press Find more.", 'Keep running', 'Stop', true, 'running'],
            [$out['stopConfirm']['title'], $out['stopConfirm']['msg'], $out['stopConfirm']['cancel'], $out['stopConfirm']['ok'], $out['stopConfirm']['okDanger'], $out['stopConfirm']['status']],
            'nothing is sent before the confirm: ' . $o);
        $this->assertSame('running', $out['afterKeep'], 'Keep running keeps it running');
        $this->assertSame('done', $out['afterStop']['status'], 'Stop stops it, in place: ' . $o);
    }

    /** A search running its first pass (a live pass, its events fresh), two rows found so far. */
    private function seed(): string
    {
        $storage = $this->tmp . '/storage';
        $svc = RunServiceFactory::fileBacked($storage);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true], ['name' => 'phone', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca'], 'seeds' => []], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($storage . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        $s = SearchState::fresh([])->with(['status' => 'running']);
        $svc->updateDataset($ds->id, ['search' => $s->toArray()]);
        $run = new Run(bin2hex(random_bytes(8)), $ds->id, $pv->id, 1, RunStatus::Running, gmdate('Y-m-d\TH:i:s\Z'), null, ['search_id' => $s->id], null);
        (new FileRunRepository($storage . '/runs'))->save($run);
        (new FileRunEventRepository($storage . '/events'))->append(new RunEvent(bin2hex(random_bytes(8)), $run->id, 0, gmdate('Y-m-d\TH:i:s\Z'),
            RunStage::Discover, 'progress', 'search: dentists casablanca', 0.0, ['credits_total' => 5.0]));
        foreach (['Clinique Atlas', 'Cabinet Nour'] as $name) {
            $rowId = RunService::newRowId();
            (new FileRowRepository($storage . '/rows'))->save(new DatasetRow($rowId, $ds->id, 1, ['name' => $name, 'phone' => '+212522000001'],
                ['host' => 'clinic.example', 'url' => 'https://clinic.example/' . $rowId], [], 80, 'pending', null, $rowId));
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
