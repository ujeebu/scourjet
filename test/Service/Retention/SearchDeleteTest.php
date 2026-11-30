<?php
namespace App\Test\Service\Retention;

use App\Lib\Harvester\Domain\{CostEntry, Dataset, PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Feedback\LabelStore;
use App\Lib\Harvester\Repository\File\{FileCostRepository, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{LlmBudget, RunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Usage\DeletedSearches;
use App\Lib\Notify\NotificationStore;
use App\Lib\Share\ShareStore;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * Delete removes every file that holds a search's content (RunCoordinator::deleteDataset, Retention\SearchPurge): its
 * record, rows, plans, runs with their logs, steering, engine state, frontier, saved pages, recordings, share links and
 * copies, marks, notifications, worker logs, crawl jobs and locks. It keeps what the privacy notice keeps (the workspace
 * knowledge, the content-free planning log) and what billing needs (its cost lines, numbers only, and its spend guards),
 * and another search's files are untouched.
 */
final class SearchDeleteTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_delete_');
        putenv('SCOURJET_STORAGE=' . $this->dir);
    }

    protected function tearDown(): void
    {
        putenv('SCOURJET_STORAGE');
        TestDir::remove($this->dir, 'sj_delete_');
    }

    private function service(): RunService
    {
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
            {
                $onEvent(\App\Lib\Harvester\Domain\RunStage::Search, 'progress', 'searching dentists', 1.0, []);
                $onRow(['name' => 'Dr. Amina ' . $d->id], ['url' => 'https://dentist.example/' . $d->id]);
                return ['credits' => 0.0];
            }
        };
        return RunServiceFactory::fileBacked($this->dir, null, $exec, false);
    }

    private function search(RunService $svc, string $request): string
    {
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), $request, [['name' => 'name', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $svc->approvePlan($pv->id);
        $svc->startRun($ds->id);
        return $ds->id;
    }

    private function put(string $rel, string $body = 'content'): string
    {
        $path = $this->dir . '/' . $rel;
        if (!is_dir(dirname($path))) { mkdir(dirname($path), 0777, true); }
        file_put_contents($path, $body);
        return $path;
    }

    /**
     * Every per-search file a search can have beside what its run wrote, as the storage holds them in production.
     * @return array{gone: list<string>, kept: list<string>} the paths Delete must remove, and those it must keep
     */
    private function files(RunService $svc, string $id, string $request): array
    {
        $run = $svc->runs($id)[0]->id;
        $gone = [
            $this->put("engine-v2/$id.json", '{"steering_seen":"x"}'),
            $this->put("refresh/$id/before-s1.json", json_encode(['rows' => [['name' => "Dr. Amina of $request"]]])),
            $this->put("refresh/$id/refresh.lock", ''),
            $this->put("steering/$id.steering.json", json_encode(['notes' => [['text' => "only $request"]]])),
            $this->put("frontier/$id.json.lock", ''),
            $this->put("cache/$id/" . str_repeat('a', 40) . '-abcdefabcdef.json.gz', gzencode("<html>$request</html>")),
            $this->put("cache/$id/.hosts.json", '{"dentist.example":{}}'),
            $this->put("llm-log/$id/$run.jsonl.gz", gzencode("prompt: $request")),
            $this->put("events/planning-$id.events.jsonl", '{"stage":"reading_request"}'),
            $this->put("events/assist-$id.events.jsonl", "{\"text\":\"$request?\"}"),
            $this->put("$id.plan.log", "planning $request"),
            $this->put("$run.run.log", "run of $request"),
            $this->put("$run.pass-end.log", 'pass end'),
            $this->put("cancel/$run.cancel", '1'),
            $this->put("ai-tally/$run.usd", '0.01'),
            $this->put("crawl/jobs/$id--dentist.example--f00.json", json_encode(['query' => $request])),
            $this->put('assist/limits/search_h-' . hash('sha256', 'search_h|search:' . $id) . '.json', '[1]'),
            $this->put("locks/search-$id.lock", ''),
            $this->put("locks/record-$id.lock", ''),
            $this->put("locks/change-$id.lock", ''),
            $this->put("locks/ai-steer-$id.lock", ''),
        ];
        $kept = [
            $this->put("guards/$id/s1.json", '{"spent":1}'),
            $this->put("knowledge/tool-rows/$id.json", '{"rows":{}}'),
            $this->put('planning-log/2026-11/events-2026-11-29.jsonl', json_encode(['search_id' => $id, 'tool' => 'serp']) . "\n", ),
        ];
        // A share link with its frozen copy, a mark, a notification, two cost lines (a page credit and the AI).
        $link = ShareStore::in($this->dir)->create($id, 'default', ['request' => $request, 'rows' => [['name' => 'Dr. Amina']]], time(), 90);
        ShareStore::in($this->dir)->view((string) $link['token'], time());
        array_push($gone, $this->dir . "/shares/{$link['token']}.json", $this->dir . "/shares/views/{$link['token']}.json", $this->dir . "/shares/by-dataset/$id.json");
        (new LabelStore($this->dir . '/labels'))->append('default', ['dataset' => $id, 'row' => 'r1', 'mark' => 'keep', 'value' => "Dr. Amina of $request"]);
        (new NotificationStore($this->dir))->add('default', ['datasetId' => $id, 'title' => 'Your plan is ready', 'body' => "$request: ready"]);
        $costs = new FileCostRepository($this->dir . '/cost');
        $costs->record(new CostEntry(substr(md5($id . 'p'), 0, 16), $id, $run, 'ujeebu', 'extract:progress', 40.0, gmdate('Y-m-d\TH:i:s\Z')));
        $costs->record(new CostEntry(substr(md5($id . 'l'), 0, 16), $id, $run, 'LLM', 'llm:tokens', 120.0, gmdate('Y-m-d\TH:i:s\Z')));
        $kept[] = $this->dir . '/cost/entries/' . substr(md5($id . 'p'), 0, 16) . '.json';
        $kept[] = $this->dir . '/cost/index/' . hash('sha256', $id) . '/ids';
        return ['gone' => $gone, 'kept' => $kept];
    }

    public function test_delete_removes_every_file_of_the_search_and_keeps_the_knowledge_the_planning_log_and_the_cost_lines(): void
    {
        $svc = $this->service();
        $a = $this->search($svc, 'Dentists in Rabat');
        $b = $this->search($svc, 'Bakeries in Porto');
        $fa = $this->files($svc, $a, 'Dentists in Rabat');
        $fb = $this->files($svc, $b, 'Bakeries in Porto');
        $runA = $svc->runs($a)[0]->id;
        // What the run itself wrote: the record, its rows, its plan, the run and its events.
        $own = [$this->dir . "/datasets/$a.json", $this->dir . "/rows/$a", $this->dir . "/plans/$a", $this->dir . "/runs/$runA.json", $this->dir . "/events/$runA.events.jsonl"];
        foreach ([...$own, ...$fa['gone'], ...$fa['kept']] as $p) { $this->assertFileExists($p, 'the fixture has ' . substr($p, strlen($this->dir))); }

        $pageCredits = array_sum(array_map(static fn(CostEntry $e): float => $e->provider === 'LLM' ? 0.0 : $e->credits, $svc->cost('dataset', $a)->entries));
        $svc->deleteDataset($a);

        foreach ([...$own, ...$fa['gone']] as $p) { $this->assertFileDoesNotExist($p, 'Delete removes ' . substr($p, strlen($this->dir))); }
        foreach (['rows', 'plans', 'cache', 'llm-log', 'refresh'] as $d) { $this->assertDirectoryDoesNotExist("{$this->dir}/$d/$a"); }
        foreach ($fa['kept'] as $p) { $this->assertFileExists($p, 'Delete keeps ' . substr($p, strlen($this->dir))); }
        // B is untouched, every file of it.
        foreach ([...$fb['gone'], ...$fb['kept']] as $p) {
            if (str_contains($p, '/planning-log/')) { continue; }
            $this->assertFileExists($p, 'the other search keeps ' . substr($p, strlen($this->dir)));
        }
        $this->assertCount(1, $svc->rows($b));

        // Nothing left on the storage names the deleted search's request, but the content-free planning log and the cost lines.
        $hits = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $body = (string) @file_get_contents((string) $f);
            $text = str_ends_with((string) $f, '.gz') ? (string) @gzdecode($body) : $body;
            if (str_contains($text, 'Dentists in Rabat') || str_contains($text, 'Dr. Amina ' . $a)) { $hits[] = substr((string) $f, strlen($this->dir)); }
        }
        $this->assertSame([], $hits, 'no file holds its request, its rows or its marks');
        // Its marks and notification went; B's stayed.
        $labels = (string) file_get_contents($this->dir . '/labels/default.jsonl');
        $this->assertStringNotContainsString($a, $labels);
        $this->assertStringContainsString($b, $labels);
        $this->assertSame([$b], array_values(array_unique(array_column((new NotificationStore($this->dir))->all('default'), 'datasetId'))));
        // Its cost lines are numbers only, and its usage is kept as numbers for Usage.
        $line = json_decode((string) file_get_contents($fa['kept'][3]), true);
        $this->assertSame(['id', 'datasetId', 'runId', 'provider', 'op', 'credits', 'ts'], array_keys($line));
        $kept = (new DeletedSearches($this->dir))->of('default');
        $this->assertSame([$a], array_keys($kept));
        $this->assertStringNotContainsString('Dentists', (string) file_get_contents($this->dir . '/usage-deleted/default.json'));
        $this->assertSame($pageCredits, (float) $kept[$a]['usage']['dataCredits'], 'its page credits as they were (its pass\'s and the 40)');
        $this->assertGreaterThanOrEqual(40.0, $pageCredits);
        $this->assertSame($pageCredits, array_sum(array_map(static fn(CostEntry $e): float => $e->provider === 'LLM' ? 0.0 : $e->credits, $svc->cost('dataset', $a)->entries)),
            'its cost lines are all still there');
        $this->assertEqualsWithDelta(0.12, (float) $kept[$a]['usage']['aiUsd'], 1e-9);
    }

    public function test_the_month_s_ai_budget_still_counts_a_deleted_search_s_lines(): void
    {
        $svc = $this->service();
        $a = $this->search($svc, 'Dentists in Rabat');
        (new FileCostRepository($this->dir . '/cost'))->record(new CostEntry('c0ffee0000000001', $a, 'r', 'LLM', 'llm:tokens', 6000.0, gmdate('Y-m-d\TH:i:s\Z')));
        (new \App\Lib\Settings\SettingsStore($this->dir))->save('default', ['llm' => ['budget_monthly_usd' => 5]]);
        $this->assertTrue($svc->llmBudget()?->workspaceReached('default'), '$6 of a $5 budget');
        $svc->deleteDataset($a);
        $this->assertTrue($svc->llmBudget()?->workspaceReached('default'), 'deleting the search does not give its spend back');
    }

    public function test_a_search_whose_pass_is_going_is_stopped_before_its_files_go(): void
    {
        $svc = $this->service();
        $a = $this->search($svc, 'Dentists in Rabat');
        $run = $svc->runs($a)[0];
        // A pass still going: Delete cancels it first (its stop flag stays for a worker that would outlive its kill).
        (new \App\Lib\Harvester\Repository\File\FileRunRepository($this->dir . '/runs'))->save($run->with(['status' => \App\Lib\Harvester\Domain\RunStatus::Running, 'finishedAt' => null]));
        $svc->deleteDataset($a);
        $this->assertFileDoesNotExist($this->dir . "/runs/{$run->id}.json");
        $this->assertFileDoesNotExist($this->dir . "/datasets/$a.json");
        $this->assertFalse($svc->datasetExists($a));
    }
}
