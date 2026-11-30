<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{CostEntry, PlanStatus, PlanVersion, Run, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCostRepository, FilePlanVersionRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider};

/**
 * Usage after a search is deleted: what it spent still counts, so the page's totals and the month's figures stay what they
 * were, shown as "Deleted search" with no link and nothing of its name or request; its cost lines (kept, numbers only)
 * still feed the daily credits and the month's AI. A run older than the cost ledger is counted from the figures kept at the
 * delete, since its run is gone.
 */
class UsageDeletedSearchTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($this->svc);
    }

    /** A search with an older run (570 credits, $0.42, no cost line) and a newer one with its lines (40 credits, $0.02). */
    private function search(string $request, string $ws = 'default'): string
    {
        $ds = $this->svc->createCustomDataset(new WorkspaceContext($ws, 'cloud'), $request, [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['q']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $s = SearchState::fresh([])->with(['status' => 'done', 'passes' => 2]);
        $this->svc->updateDataset($ds->id, ['search' => $s->toArray()]);
        $runs = new FileRunRepository($this->tmpDir . '/runs');
        $at = static fn(int $ago): string => gmdate('Y-m-d\TH:i:s\Z', time() - $ago);
        $runs->save(new Run('older' . bin2hex(random_bytes(4)), $ds->id, $pv->id, 1, RunStatus::Complete, $at(7200), $at(7000),
            ['search_id' => $s->id, 'credits' => 570.0, 'llmUsd' => 0.42, 'newRows' => 44], 'complete'));
        $r2 = new Run('newer' . bin2hex(random_bytes(4)), $ds->id, $pv->id, 2, RunStatus::Complete, $at(600), $at(300),
            ['search_id' => $s->id, 'credits' => 40.0, 'llmUsd' => 0.02, 'newRows' => 3], 'complete');
        $runs->save($r2);
        $costs = new FileCostRepository($this->tmpDir . '/cost');
        $costs->record(new CostEntry(bin2hex(random_bytes(8)), $ds->id, $r2->id, 'engine', 'discover:progress', 40.0, gmdate('Y-m-d\TH:i:s\Z')));
        $costs->record(new CostEntry(bin2hex(random_bytes(8)), $ds->id, $r2->id, 'LLM', 'llm:tokens', 20.0, gmdate('Y-m-d\TH:i:s\Z')));
        return $ds->id;
    }

    private static function card(string $page, string $label): string
    {
        preg_match('#<div class="k">' . preg_quote($label, '#') . '</div>\s*<div class="v n">([^<]*)</div>#', $page, $m);
        return html_entity_decode($m[1] ?? '', ENT_QUOTES);
    }

    /** The page's credits panel (the Storage tab lists only the searches that exist). */
    private static function credits(string $page): string
    {
        $start = (int) strpos($page, 'id="usage-credits"');
        return substr($page, $start, (int) strpos($page, 'id="usage-storage"') - $start);
    }

    public function test_self_hosted_a_deleted_search_still_counts_as_deleted_search_with_no_link_and_no_name(): void
    {
        $a = $this->search('Dentists in Rabat');
        $b = $this->search('Bakeries in Porto');
        $before = $this->get('/usage')->assertOk()->getBody();
        $this->assertSame('1,220', self::card($before, 'Credits used'), 'two searches of 570 + 40');
        $this->assertSame('$0.88', self::card($before, 'LLM cost'));

        $this->svc->deleteDataset($a);
        $after = $this->get('/usage')->assertOk()->getBody();
        $this->assertSame('1,220', self::card($after, 'Credits used'), 'the totals stay what they were');
        $this->assertSame('$0.88', self::card($after, 'LLM cost'));
        $panel = self::credits($after);
        $this->assertStringContainsString('<span class="dsgone">Deleted search</span>', $panel);
        $this->assertStringNotContainsString('href="/datasets/' . $a . '"', $after, 'no link to a search that is gone');
        $this->assertStringContainsString('href="/datasets/' . $b . '"', $after);
        $this->assertStringNotContainsString('Dentists in Rabat', $after, 'nothing of its name or request');
        $this->assertStringContainsString('Bakeries in Porto', $after);
        $this->assertMatchesRegularExpression('#<span class="dsgone">Deleted search</span>\s*<small class="n">40 credits this month[^<]*</small>\s*</div>\s*'
            . '<span class="num n credits">610 credits</span>\s*<span class="num n llm">\$0\.44</span>#', $panel, 'its row as it was, this month from its lines');
        $this->assertSame('$0.04 spent on the model this month.', preg_match('#(\$0\.04 spent on the model this month\.)#', $after, $m) === 1 ? $m[1] : '',
            'the month\'s AI still counts its lines');
    }
}
