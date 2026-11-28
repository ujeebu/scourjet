<?php

declare(strict_types=1);

namespace App\Test\Engine\Memory;

use App\Lib\Engine\Memory\FileSourceMemory;
use App\Lib\Engine\Memory\PgSourceMap;
use App\Lib\Engine\Store\SourceMapImport;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\DatasetStatus;
use App\Test\Engine\Store\DbTestCase;

/**
 * The source map in PostgreSQL holds what the file memory holds, read and added the same way (SourceNumbers): the same
 * traces give the same priors, lines and snapshot; a hosted workspace's sources are its own; two passes ending at once
 * both add; the file memory is copied in once, a second copy changing nothing. Skipped where no engine database answers.
 */
final class PgSourceMapTest extends DbTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \App\Test\Support\TestDir::make('sj_pgmap_');
        self::$db->exec('DELETE FROM source_map');
    }

    protected function tearDown(): void
    {
        \App\Test\Support\TestDir::remove($this->dir, 'sj_pgmap_');
    }

    private static function ds(string $workspace, string $place = 'Lille', string $lang = 'fr'): Dataset
    {
        return Dataset::fromArray(['id' => 'd-' . $workspace, 'workspaceId' => $workspace, 'name' => 'x', 'templateKey' => 'custom', 'objective' => 'x',
            'schema' => [], 'sources' => ['serp_location' => $place, 'serp_lang' => $lang], 'providers' => [], 'budget' => [], 'dedupKey' => [],
            'output' => [], 'status' => DatasetStatus::Draft->value, 'stats' => []]);
    }

    private function file(bool $hosted, ?string $dir = null): FileSourceMemory
    {
        return new FileSourceMemory($dir ?? $this->dir, $hosted, static fn(Dataset $d): string => 'head:bakery');
    }

    private function map(bool $hosted): PgSourceMap
    {
        return new PgSourceMap(self::$db, $this->file($hosted, $this->dir . '/map'), $hosted);
    }

    private const TRACE = ['families' => [
        ['family' => 'search:maps', 'steps' => 3, 'cost' => 15.0, 'rows' => 30, 'value' => 24.0, 'pages' => 3, 'settled' => 3, 'paid' => 3, 'left' => null],
        ['family' => 'search:news', 'steps' => 4, 'cost' => 20.0, 'rows' => 0, 'pages' => 4, 'settled' => 4, 'paid' => 0, 'left' => 'zero_streak'],
        ['family' => 'page:one.test', 'steps' => 2, 'cost' => 20.0, 'rows' => 8, 'pages' => 2, 'settled' => 2, 'paid' => 2, 'left' => null],
        ['family' => 'page:idle.test', 'steps' => 0, 'cost' => 0.0, 'rows' => 0],
    ], 'samples' => ['checks' => 1, 'usd' => 0.001, 'sources' => [['family' => 'page:one.test', 'rows' => 3, 'right' => 2, 'wrong' => 1, 'unsure' => 0, 'action' => 'lowered']]]];

    public function test_the_map_holds_what_the_file_memory_holds_read_the_same_way(): void
    {
        $file = $this->file(false);
        $map = $this->map(false);
        foreach ([$file, $map] as $m) {
            $m->record(self::ds('w'), self::TRACE);
            $m->record(self::ds('w'), self::TRACE);
            $m->record(self::ds('w', 'Lyon'), self::TRACE);
        }
        foreach ([self::ds('w'), self::ds('w', 'Lyon'), self::ds('w', 'Paris', 'en')] as $d) {
            $this->assertEqualsCanonicalizing($file->familyPriors($d), $map->familyPriors($d));
            $this->assertSame($file->lines($d, 12), $map->lines($d, 12));
        }
        $p = $map->familyPriors(self::ds('w'));
        $this->assertSame(['rows' => 60.0, 'cost' => 30.0, 'value' => 48.0], $p['search:maps']);
        $this->assertEqualsWithDelta(16 * 0.5 * 2 / 3, $p['page:one.test']['value'], 1e-9, 'its rows at the default fill, worth the share of its samples that was right');
        $this->assertStringContainsString('page:one.test (lille, fr): 16 kept rows for 40 credits over 2 runs; its rows fill 50% of the wanted columns; 2 of 6 sampled rows were another kind', implode("\n", $map->lines(self::ds('w'))));
        $this->assertArrayNotHasKey('page:idle.test', $p, 'a family that took no step is not kept');

        $row = self::$db->query("select source_type, host, runs, left_count, left_at is not null as left_dated from source_map where family = 'page:one.test' and place = 'lille'")->fetch();
        $this->assertSame(['source_type' => 'page', 'host' => 'one.test', 'runs' => 2, 'left_count' => 0, 'left_dated' => false], $row);
        $this->assertSame(['search', 2], array_values(self::$db->query("select source_type, left_count from source_map where family = 'search:news' and place = 'lille'")->fetch()));

        // A snapshot in the file memory's form: a replay writes it back as a file and reads what the pass read.
        $snap = $map->snapshot(self::ds('w'));
        $this->assertSame('knowledge/' . FileSourceMemory::FILE, $snap['file']);
        FileSourceMemory::restore($this->dir . '/replay', $snap);
        $replayed = $this->file(false, $this->dir . '/replay');
        $this->assertEqualsCanonicalizing($map->familyPriors(self::ds('w')), $replayed->familyPriors(self::ds('w')));
    }

    public function test_hosted_each_workspace_has_its_own_map(): void
    {
        $map = $this->map(true);
        $map->record(self::ds('alpha'), self::TRACE);
        $this->assertNotSame([], $map->familyPriors(self::ds('alpha')));
        $this->assertSame([], $map->familyPriors(self::ds('beta')), 'one customer\'s sources are never another\'s');
        $this->assertSame([], $this->map(false)->familyPriors(self::ds('alpha')), 'nor the install\'s');
        $this->assertNull($map->snapshot(self::ds('beta')));
    }

    public function test_two_passes_ending_at_once_both_add(): void
    {
        $other = new PgSourceMap(\App\Lib\Engine\Store\Db::connect(self::$dbName), $this->file(false, $this->dir . '/map'), false);
        $this->map(false)->record(self::ds('w'), self::TRACE);
        $other->record(self::ds('w'), self::TRACE);
        $this->assertSame(['rows' => 60.0, 'cost' => 30.0, 'value' => 48.0], $this->map(false)->familyPriors(self::ds('w'))['search:maps']);
    }

    public function test_the_file_memory_is_copied_in_once(): void
    {
        $this->file(false)->record(self::ds('w'), self::TRACE);
        $this->file(true)->record(self::ds('alpha'), self::TRACE);
        $this->assertSame(['files' => 2, 'families' => 6, 'kept' => 0, 'skipped' => 0], SourceMapImport::run($this->dir, self::$db, true), 'a dry run counts');
        $this->assertSame(0, (int) self::$db->query('select count(*) from source_map')->fetchColumn(), 'and writes nothing');
        $this->assertSame(['files' => 2, 'families' => 6, 'kept' => 0, 'skipped' => 0], SourceMapImport::run($this->dir, self::$db));
        $this->assertEqualsCanonicalizing($this->file(false)->familyPriors(self::ds('w')), $this->map(false)->familyPriors(self::ds('w')));
        $this->assertEqualsCanonicalizing($this->file(true)->familyPriors(self::ds('alpha')), $this->map(true)->familyPriors(self::ds('alpha')));
        $this->assertSame($this->file(false)->lines(self::ds('w')), $this->map(false)->lines(self::ds('w')));
        $this->assertSame(['files' => 2, 'families' => 6, 'kept' => 6, 'skipped' => 0], SourceMapImport::run($this->dir, self::$db), 'a second run changes nothing');
    }
}
