<?php

declare(strict_types=1);

namespace App\Test\Service;

use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Entity\ModelDuplicates;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory};
use App\Lib\LocalModels\LocalModels;
use App\Test\Support\FakeModels;
use PHPUnit\Framework\TestCase;

/** A re-match with the parked model_dedupe: the rules' merges, then the model's (decided by rules), the sidecar down said once. */
final class ModelRematchTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;
    private RunService $svc;
    private FileRowRepository $repo;
    private string $ds;

    protected function setUp(): void
    {
        $this->clearSwitches();
        ModelDuplicates::forget();
        $this->dir = sys_get_temp_dir() . '/sj_model_rematch_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->svc = RunServiceFactory::fileBacked($this->dir);
        $this->repo = new FileRowRepository($this->dir . '/rows');
        $this->ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Channels', [
            ['name' => 'Channel', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'Subscribers', 'type' => 'number', 'role' => 'value'],
        ], ['mode' => 'search'])->id;
        foreach ([['r1', "Tom's Coffee Corner", '392000'], ['r2', 'James Hoffmann', '5200000'], ['r3', "Tom's Coffee Corner", '255000'], ['r4', 'Lance Hedrick', '548000']] as [$id, $name, $subs]) {
            $seen = ['host' => 'www.youtube.com', 'url' => "https://www.youtube.com/watch?v=$id", 'at' => '2026-11-25T09:00:00Z'];
            $this->repo->saveWithNextRev(new DatasetRow($id, $this->ds, 1, ['Channel' => $name, 'Subscribers' => $subs], $seen, [], 50, 'pending', null, 'raw:' . $id,
                ['Channel' => [['value' => $name] + $seen], 'Subscribers' => [['value' => $subs] + $seen]], [$seen]));
        }
    }

    protected function tearDown(): void
    {
        LocalModels::use(null);
        $this->restoreSwitches();
        $this->rmdir($this->dir);
    }

    private function rmdir(string $path): void
    {
        if (!is_dir($path)) { return; }
        foreach (scandir($path) as $e) {
            if ($e === '.' || $e === '..') { continue; }
            $full = $path . '/' . $e;
            is_dir($full) ? $this->rmdir($full) : unlink($full);
        }
        rmdir($path);
    }

    public function test_off_the_rules_alone_keep_one_channel_read_on_two_video_pages_twice(): void
    {
        $this->parked([], ['model_dedupe']);   // on as committed: off here, with the models answering
        LocalModels::use(new FakeModels());
        $r = $this->svc->rematch($this->ds, true);
        $this->assertSame([], $r['merges']);
        $this->assertArrayNotHasKey('notice', $r);
    }

    public function test_on_the_model_merges_them_and_the_merge_is_made(): void
    {
        putenv(Parked::ENV . '=model_dedupe');
        $models = new FakeModels();
        LocalModels::use($models);
        $dry = $this->svc->rematch($this->ds, true);
        $this->assertSame([['r1', 'r3', 'model_same_name']], array_map(static fn(array $m): array => [$m['keep'], $m['merged'], $m['via']], $dry['merges']));
        $this->assertSame(4, $dry['rows_before']);
        $this->assertSame(3, $dry['rows_after']);
        $this->assertNotNull($this->repo->find('r3'), 'a dry run changes nothing');

        $applied = $this->svc->rematch($this->ds, false);
        $this->assertCount(1, $applied['merges']);
        $this->assertNull($this->repo->find('r3'));
        $kept = $this->repo->find('r1');
        $this->assertSame(['r3'], $kept->notes['merged_from']);
        $this->assertSame(['392000', '255000'], array_column($kept->fieldSources['Subscribers'], 'value'), 'no value is lost');
        $this->assertSame([], $this->svc->rematch($this->ds, true)['merges'], 'an applied re-match settles');
    }

    public function test_the_sidecar_down_leaves_the_rules_merges_and_says_so_once(): void
    {
        putenv(Parked::ENV . '=model_dedupe');
        LocalModels::use((new FakeModels())->down('connection refused'));
        $r = $this->svc->rematch($this->ds, false);
        $this->assertSame([], $r['merges']);
        $this->assertSame('The local models did not answer (connection refused): Duplicates were found by the rules alone, as without them', $r['notice']);
        $this->assertNotNull($this->repo->find('r3'));
        $this->assertArrayNotHasKey('notice', $this->svc->rematch($this->ds, false), 'said once a process');
    }

    public function test_a_page_s_re_match_is_the_rules_alone_and_never_asks_the_models(): void
    {
        putenv(Parked::ENV . '=model_dedupe');
        $models = new FakeModels();
        LocalModels::use($models);
        // Review's preview and its Merge (a page the person waits on): the rules' plan alone, the sidecar never called.
        $this->assertSame([], $this->svc->rematch($this->ds, true, false)['merges']);
        $this->assertSame([], $this->svc->mergeDuplicatePairs($this->ds, [['r1', 'r3']], false)['merges'], 'a pair only the model plans is skipped');
        $this->assertSame([], $models->calls, 'no call to the models sidecar');
        $this->assertNotNull($this->repo->find('r3'));
    }
}
