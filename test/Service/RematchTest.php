<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\{DatasetRow, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, SearchStream};
use PHPUnit\Framework\TestCase;

/**
 * Merging stored rows that are one entity: Rows::mergeRows (marks decide, nothing is lost, a
 * tombstone stays) and RunService::rematch (dry run, apply, and what the workbook stream sends).
 * Fixtures are made up.
 */
final class RematchTest extends TestCase
{
    private string $dir;
    private RunService $svc;
    private RowStores $repo;
    private string $ds;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_rematch_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->svc = RunServiceFactory::fileBacked($this->dir);
        $this->repo = new RowStores($this->dir . '/rows');
        $this->ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Ateliers', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'email', 'type' => 'email', 'role' => 'contact'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
        ], ['mode' => 'search', 'serp_location' => 'MA'])->id;
    }

    protected function tearDown(): void
    {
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

    private function row(string $id, array $fields, string $host, string $state = 'pending', array $notes = []): DatasetRow
    {
        $seen = ['host' => $host, 'url' => "https://$host/list/$id", 'at' => '2026-11-10T09:00:00Z'];
        $fs = [];
        foreach ($fields as $k => $v) { if ($v !== '') { $fs[$k] = [['value' => $v] + $seen]; } }
        return $this->repo->saveWithNextRev(new DatasetRow($id, $this->ds, 1, $fields, $seen, [], 50, $state, null, 'raw:' . $id, $fs, [$seen], null, 0, $notes));
    }

    public function test_merge_rows_respects_marks_and_keeps_all_values(): void
    {
        // Both unmarked: the row with more filled fields survives, whichever was named to keep.
        $this->row('a1', ['name' => 'Atelier Benali', 'phone' => '0522 12 34 56', 'email' => '', 'website' => ''], 'dir-a.example', 'pending',
            ['attempts' => ['email' => ['fill' => ['read' => 'x1']]], 'shared_key' => [['key' => 'phone', 'value' => '+212522123456', 'rows' => ['a2', 'z9']]]]);
        $this->row('a2', ['name' => 'Karim Benali', 'phone' => '+212522123456', 'email' => 'kb@benali.example', 'website' => ''], 'dir-b.example');
        $this->row('z9', ['name' => 'Other Person', 'phone' => '0522 99 99 99', 'email' => '', 'website' => ''], 'dir-c.example', 'pending',
            ['shared_key' => [['key' => 'phone', 'value' => '+212522123456', 'rows' => ['a1']]]]);
        $kept = $this->svc->mergeRows($this->ds, 'a1', 'a2', $outcome);
        $this->assertSame('merged', $outcome);
        $this->assertSame('a2', $kept->id, 'more filled fields survive');
        $this->assertNull($this->repo->find('a1'));
        $this->assertSame(['a1' => ['merged_into' => 'a2', 'rev' => $kept->rev + 1, 'cycle' => 1]], $this->repo->tombstones($this->ds));
        $this->assertSame('Karim Benali', $kept->fields['name']);
        $this->assertSame(['Karim Benali', 'Atelier Benali'], array_column($kept->fieldSources['name'], 'value'), 'no value is discarded');
        $this->assertSame(['dir-b.example', 'dir-a.example'], array_column($kept->sources, 'host'));
        $this->assertSame(['email' => ['fill' => ['read' => 'x1']]], $kept->notes['attempts']);
        $this->assertSame(['a1'], $kept->notes['merged_from']);
        $this->assertSame([['rows' => ['z9'], 'key' => 'phone', 'value' => '+212522123456']], $kept->notes['shared_key'], 'no note points at the pair itself');
        $this->assertSame(['a2'], $this->repo->find('z9')->notes['shared_key'][0]['rows'], 'a note that named the removed row names the survivor');
        $this->assertSame('a2', $this->svc->resolveRowId($this->ds, 'a1'));

        // Kept and unmarked: the kept row survives, though it has fewer fields.
        $this->row('b1', ['name' => 'Maison Haddad', 'phone' => '0522 22 22 22', 'email' => 'x@haddad.example', 'website' => 'haddad.example'], 'dir-a.example');
        $this->row('b2', ['name' => 'Sara Haddad', 'phone' => '0522 22 22 22', 'email' => '', 'website' => ''], 'dir-b.example', 'kept');
        $kept = $this->svc->mergeRows($this->ds, 'b1', 'b2', $outcome);
        $this->assertSame('b2', $kept->id);
        $this->assertSame('kept', $kept->reviewState);
        $this->assertSame('x@haddad.example', $kept->fields['email'], 'the empty field takes the other value');

        // Kept and cut: never merged; each records the other as a possible duplicate.
        $this->row('c1', ['name' => 'Studio Amrani', 'phone' => '0522 33 33 33', 'email' => '', 'website' => ''], 'dir-a.example', 'kept');
        $this->row('c2', ['name' => 'Studio Amrani', 'phone' => '0522 33 33 33', 'email' => '', 'website' => ''], 'dir-b.example', 'cut');
        $this->assertNull($this->svc->mergeRows($this->ds, 'c1', 'c2', $outcome));
        $this->assertSame('noted', $outcome);
        $this->assertSame(['c2'], $this->repo->find('c1')->notes['possible_duplicate']);
        $this->assertSame(['c1'], $this->repo->find('c2')->notes['possible_duplicate']);
        $this->assertArrayNotHasKey('c1', $this->repo->tombstones($this->ds));

        // A mark sent for the removed row lands on the row it became.
        $this->svc->markRows($this->ds, ['a1'], 'keep');
        $this->assertSame('kept', $this->repo->find('a2')->reviewState);
    }

    public function test_rematch_dry_run_changes_nothing(): void
    {
        // The phone came to r1 after r2 was saved (a detail read): they were never compared.
        $this->row('r1', ['name' => 'Atelier Karim Benali', 'phone' => '0522 12 34 56', 'email' => '', 'website' => ''], 'dir-a.example');
        $this->row('r2', ['name' => 'Karim Benali', 'phone' => '+212522123456', 'email' => '', 'website' => ''], 'dir-b.example');
        $this->row('r3', ['name' => 'Sara Haddad', 'phone' => '0522 99 99 99', 'email' => '', 'website' => ''], 'dir-b.example');
        // SQLite's -shm is left out: a reader writes its read marks there (a database's rows, -wal and counters are in).
        $files = static fn(string $d): array => array_map(static fn($f) => [$f, md5_file($f)],
            array_values(array_filter(glob($d . '/rows/*/*') ?: [], static fn(string $f): bool => !str_ends_with($f, '.db-shm'))));
        $before = $files($this->dir);
        $rev = $this->svc->rowRev($this->ds);

        $plan = $this->svc->rematch($this->ds);
        $this->assertTrue($plan['dry_run']);
        $this->assertSame(3, $plan['rows_before']);
        $this->assertSame(2, $plan['rows_after']);
        $this->assertCount(1, $plan['merges']);
        $this->assertSame(['r1', 'r2'], [$plan['merges'][0]['keep'], $plan['merges'][0]['merged']]);
        $this->assertSame(['phone +212522123456'], $plan['merges'][0]['keys']);
        $this->assertSame(['Atelier Karim Benali', 'Karim Benali'], $plan['merges'][0]['identities']);
        $this->assertSame([['dir-a.example'], ['dir-b.example']], $plan['merges'][0]['hosts']);
        $this->assertSame($before, $files($this->dir), 'no file changed');
        $this->assertSame($rev, $this->svc->rowRev($this->ds));
        $this->assertSame([], $this->repo->tombstones($this->ds));

        $done = $this->svc->rematch($this->ds, false);
        $this->assertFalse($done['dry_run']);
        $this->assertSame(2, $done['rows_after']);
        $this->assertSame(['r1', 'r2'], [$done['merges'][0]['keep'], $done['merges'][0]['merged']]);
        $this->assertSame(['dir-a.example', 'dir-b.example'], array_column($this->repo->find('r1')->sources, 'host'));
        $this->assertSame([], $this->svc->rematch($this->ds)['merges'], 'nothing left to merge');
    }

    public function test_rematch_streams_updates_and_removal(): void
    {
        $this->row('r1', ['name' => 'Atelier Karim Benali', 'phone' => '0522 12 34 56', 'email' => '', 'website' => ''], 'dir-a.example');
        $this->row('r2', ['name' => 'Karim Benali', 'phone' => '+212522123456', 'email' => '', 'website' => ''], 'dir-b.example');
        $this->row('r3', ['name' => 'Sara Haddad', 'phone' => '0522 99 99 99', 'email' => '', 'website' => ''], 'dir-b.example');
        $state = SearchState::fresh([])->with(['status' => 'running']);
        $this->svc->updateDataset($this->ds, ['search' => $state->toArray()]);
        $rev = $this->svc->rowRev($this->ds);

        $this->svc->rematch($this->ds, false);
        // A row the client doesn't have yet arrives after the merge.
        $late = new DatasetRow('r4', $this->ds, 2, ['name' => 'Late One', 'phone' => '', 'email' => '', 'website' => ''], ['host' => 'dir-c.example'], [], 50, 'pending', null, 'raw:r4');
        $this->repo->saveWithNextRev($late);

        $frames = array_map(static fn(string $f): array => json_decode($f, true), iterator_to_array(SearchStream::frames(
            $this->svc, $this->ds, 3, -1, null, static fn(array $wb): string => '', 1, 0, $rev), false));
        $byKind = [];
        foreach ($frames as $f) { $byKind[$f['kind']][] = $f; }

        $this->assertSame(['r1'], array_column($byKind['row_updates'][0]['rows'], 'id'), 'the kept row comes as an update');
        $this->assertSame(['r2'], $byKind['rows_removed'][0]['ids']);
        $this->assertSame(['r2' => 'r1'], $byKind['rows_removed'][0]['into']);
        $this->assertSame(['r4'], array_column($byKind['rows'][0]['rows'], 'id'));
        $this->assertSame(4, $byKind['rows'][0]['count'], 'the removed row keeps its place in the count cursor');
        $this->assertArrayNotHasKey('reload', $byKind);

        // A client that loads the page now starts from the same count.
        $snap = (new \App\Lib\Harvester\Service\Workbook($this->svc))->snapshot($this->ds);
        $this->assertSame(4, \App\Lib\Harvester\Service\Workbook::cursorCount($snap));
    }

    public function test_rematch_judges_early_rows_by_the_whole_dataset(): void
    {
        // The first two rows share a phone that, over the whole dataset, is a relay number
        // printed for many different entities: it is no key, even for the first pair replayed.
        $this->row('g1', ['name' => 'Karim Benali', 'phone' => '0522 77 77 77', 'email' => '', 'website' => ''], 'dir-a.example');
        $this->row('g2', ['name' => 'Karim Benali Atelier', 'phone' => '0522 77 77 77', 'email' => '', 'website' => ''], 'dir-b.example');
        foreach (['Sara Haddad', 'Omar Tazi', 'Lina Fassi', 'Yassir Alami', 'Nadia Berrada'] as $i => $name) {
            $this->row("g" . ($i + 3), ['name' => $name, 'phone' => '0522 77 77 77', 'email' => '', 'website' => ''], 'dir-c.example');
        }
        $this->assertSame([], $this->svc->rematch($this->ds)['merges']);
    }

    public function test_marks_keep_kept_pairs_and_cut_unmarked_pairs_apart(): void
    {
        // Both kept: the user's two rows stay; each notes the other.
        $this->row('k1', ['name' => 'Studio Amrani', 'phone' => '0522 33 33 33', 'email' => '', 'website' => ''], 'dir-a.example', 'kept');
        $this->row('k2', ['name' => 'Studio Amrani', 'phone' => '0522 33 33 33', 'email' => '', 'website' => ''], 'dir-b.example', 'kept');
        $this->assertNull($this->svc->mergeRows($this->ds, 'k1', 'k2', $outcome));
        $this->assertSame('noted', $outcome);
        $this->assertSame(['k2'], $this->repo->find('k1')->notes['possible_duplicate']);

        // Cut and unmarked: a cut never swallows a row the user still sees.
        $this->row('u1', ['name' => 'Maison Haddad', 'phone' => '0522 44 44 44', 'email' => '', 'website' => ''], 'dir-a.example', 'cut');
        $this->row('u2', ['name' => 'Maison Haddad', 'phone' => '0522 44 44 44', 'email' => '', 'website' => ''], 'dir-b.example');
        $this->assertNull($this->svc->mergeRows($this->ds, 'u1', 'u2', $outcome));
        $this->assertSame('noted', $outcome);
        $this->assertNotNull($this->repo->find('u2'));
        $this->assertSame(['u1'], $this->repo->find('u2')->notes['possible_duplicate']);
        $this->assertSame([], $this->repo->tombstones($this->ds));

        // A re-match leaves them as they are, and says why.
        $plan = $this->svc->rematch($this->ds);
        $this->assertSame([], $plan['merges']);
        $this->assertCount(2, $plan['kept_apart']);
    }

    public function test_rematch_applied_twice_writes_nothing_the_second_time(): void
    {
        $this->row('r1', ['name' => 'Atelier Karim Benali', 'phone' => '0522 12 34 56', 'email' => '', 'website' => ''], 'dir-a.example');
        $this->row('r2', ['name' => 'Karim Benali', 'phone' => '+212522123456', 'email' => '', 'website' => ''], 'dir-b.example');
        $this->row('r3', ['name' => 'Studio Amrani', 'phone' => '0522 33 33 33', 'email' => '', 'website' => ''], 'dir-a.example', 'kept');
        $this->row('r4', ['name' => 'Studio Amrani', 'phone' => '0522 33 33 33', 'email' => '', 'website' => ''], 'dir-b.example', 'kept');
        // Locality notes follow the evidence: one no evidence backs any more is dropped once.
        $this->row('r5', ['name' => 'Omar Tazi', 'phone' => '0522 55 55 55', 'email' => '', 'website' => ''], 'dir-a.example', 'pending', ['locality' => ['nowhere']]);
        $this->svc->rematch($this->ds, false);
        $this->assertArrayNotHasKey('locality', $this->repo->find('r5')->notes);
        $files = static fn(string $d): array => array_map(static fn($f) => [$f, md5_file($f), filemtime($f)], array_values(array_filter(glob($d . '/rows/*/{,.}*', GLOB_BRACE) ?: [], 'is_file')));
        clearstatcache();
        $before = $files($this->dir);
        $rev = $this->svc->rowRev($this->ds);
        usleep(1100000);   // a rewrite would show in the mtime

        $again = $this->svc->rematch($this->ds, false);
        clearstatcache();
        $this->assertSame([], $again['merges']);
        $this->assertSame($rev, $this->svc->rowRev($this->ds), 'no rev churn');
        $this->assertSame($before, $files($this->dir), 'no file written');
    }

    public function test_rematch_uses_strong_keys_and_the_users_own_key_only(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Products', [
            ['name' => 'product', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'ref', 'type' => 'string', 'role' => 'identity'],
        ], ['mode' => 'search'])->id;
        $this->svc->updateDataset($ds, ['dedupKey' => ['ref'], 'dedupKeyUserSet' => false]);
        foreach ([['p1', 'Acme Blender', 'shop-a.example'], ['p2', 'Acme Blender Pro', 'shop-b.example']] as [$id, $name, $host]) {
            $this->repo->saveWithNextRev(new DatasetRow($id, $ds, 1, ['product' => $name, 'ref' => 'AB-1234'],
                ['host' => $host, 'url' => "https://$host/p"], [], 50, 'pending', null, 'raw:' . $id));
        }
        // A synthesized key never re-merges stored rows ...
        $this->assertSame([], $this->svc->rematch($ds)['merges']);
        // ... the user's own key does.
        $this->svc->updateDataset($ds, ['dedupKeyUserSet' => true]);
        $this->assertCount(1, $this->svc->rematch($ds)['merges']);
    }
}
