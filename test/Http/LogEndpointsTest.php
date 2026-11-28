<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Run, RunEvent, RunStage, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\{LogView, PlanningLog, RunServiceFactory, RunServiceProvider};

/**
 * The Log tab's server side (spec 2.4): the page carries the newest LogView::LIMIT lines with "Show earlier lines";
 * ?before=key:seq answers only the lines before that one (a chunk to put above); ?copy=1 answers every line as text,
 * each run's under its line; planning's steps come first under "Planning"; every line carries its run and seq.
 */
class LogEndpointsTest extends ScourjetHttpTestCase
{
    private function htmx(string $path): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->get($path); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    public function test_earlier_lines_copy_and_planning(): void
    {
        $svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($svc);
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string']]);
        $events = new FileRunEventRepository($this->tmpDir . '/events');
        PlanningLog::note($events, $ds->id, 'tok', 'reading_request');
        PlanningLog::note($events, $ds->id, 'tok', 'choosing_sources');
        $s = SearchState::fresh([])->with(['status' => 'done', 'passes' => 1]);
        $svc->updateDataset($ds->id, ['search' => $s->toArray()]);
        $run = new Run('r1', $ds->id, 'pv', 1, RunStatus::Complete, gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now() + 5), null, ['search_id' => $s->id], null);
        (new FileRunRepository($this->tmpDir . '/runs'))->save($run);
        for ($i = 0; $i < LogView::LIMIT + 10; $i++) {
            $events->append(new RunEvent(bin2hex(random_bytes(6)), 'r1', $i, '2026-11-19T10:00:00Z', RunStage::Discover, 'progress', 'line ' . $i, 0.0, []));
        }

        $log = $this->htmx('/datasets/' . $ds->id . '/details/log')->assertOk()->getBody();
        $this->assertSame(LogView::LIMIT, substr_count($log, 'data-seq='), 'the newest ' . LogView::LIMIT);
        $this->assertStringContainsString('<li class="learlier"><button class="btn ghost sm" type="button" data-log-earlier data-before="r1:10">Show earlier lines</button></li>', $log);
        $this->assertStringNotContainsString('Planning', $log, 'its steps are among the earlier lines');

        $chunk = $this->htmx('/datasets/' . $ds->id . '/details/log?before=r1:10')->assertOk()->getBody();
        $this->assertStringNotContainsString('<section', $chunk, 'only the lines');
        $this->assertMatchesRegularExpression('#<li class="lsep" data-key="planning-' . $ds->id . '" data-copy="Planning"><span>Planning</span>#', $chunk);
        $this->assertSame(12, substr_count($chunk, 'data-seq='), 'the 2 planning steps and the 10 lines before r1:10');
        $this->assertStringContainsString('data-key="r1" data-seq="9"', $chunk);
        $this->assertStringNotContainsString('data-key="r1" data-seq="10"', $chunk);

        $text = $this->htmx('/datasets/' . $ds->id . '/details/log?copy=1')->assertOk()->getBody();
        $lines = explode("\n", $text);
        $this->assertSame(2 + 2 + LogView::LIMIT + 10, count($lines), 'every line, each run under its line');
        $this->assertSame(['Planning', 'Run 1'], [$lines[0], $lines[3]]);
        $this->assertStringEndsWith('plan.progress Reading your request', $lines[1]);
        $this->assertStringEndsWith('discover.progress line 409', end($lines));
    }
}
