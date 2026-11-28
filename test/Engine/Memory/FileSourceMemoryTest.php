<?php

declare(strict_types=1);

namespace App\Test\Engine\Memory;

use App\Lib\Engine\Memory\FileSourceMemory;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\DatasetStatus;
use PHPUnit\Framework\TestCase;

final class FileSourceMemoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_mem_' . getmypid() . '_' . bin2hex(random_bytes(3));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/knowledge/workspaces/*/' . FileSourceMemory::FILE) ?: [] as $f) { unlink($f); }
        foreach (glob($this->dir . '/knowledge/' . FileSourceMemory::FILE) ?: [] as $f) { unlink($f); }
        foreach (array_reverse(glob($this->dir . '/knowledge/workspaces/*') ?: []) as $d) { rmdir($d); }
        foreach ([$this->dir . '/knowledge/workspaces', $this->dir . '/knowledge', $this->dir] as $d) { if (is_dir($d)) { rmdir($d); } }
    }

    private static function ds(string $workspace, string $place = 'Lille', string $lang = 'fr'): Dataset
    {
        return Dataset::fromArray(['id' => 'd-' . $workspace, 'workspaceId' => $workspace, 'name' => 'x', 'templateKey' => 'custom', 'objective' => 'x',
            'schema' => [], 'sources' => ['serp_location' => $place, 'serp_lang' => $lang], 'providers' => [], 'budget' => [], 'dedupKey' => [],
            'output' => [], 'status' => DatasetStatus::Draft->value, 'stats' => []]);
    }

    private function memory(bool $hosted): FileSourceMemory
    {
        return new FileSourceMemory($this->dir, $hosted, static fn(Dataset $d): string => 'head:bakery');
    }

    private const TRACE = ['families' => [
        ['family' => 'search:maps', 'steps' => 3, 'cost' => 15.0, 'rows' => 30, 'value' => 24.0, 'pages' => 3, 'settled' => 3, 'paid' => 3, 'left' => null],
        ['family' => 'search:news', 'steps' => 4, 'cost' => 20.0, 'rows' => 0, 'pages' => 4, 'settled' => 4, 'paid' => 0, 'left' => 'zero_streak'],
        ['family' => 'page:one.test', 'steps' => 2, 'cost' => 20.0, 'rows' => 8, 'pages' => 2, 'settled' => 2, 'paid' => 2, 'left' => null],
    ]];

    public function test_what_a_pass_did_feeds_the_next_searches_priors_and_prompt(): void
    {
        $m = $this->memory(false);
        $m->record(self::ds('w'), self::TRACE);
        $m->record(self::ds('w'), self::TRACE);
        $p = $m->familyPriors(self::ds('w'));
        $this->assertSame(['rows' => 60.0, 'cost' => 30.0, 'value' => 48.0], $p['search:maps']);
        $lines = implode("\n", $m->lines(self::ds('w')));
        $this->assertStringContainsString('search:maps (lille, fr): 60 kept rows for 30 credits over 2 runs; its rows fill 80% of the wanted columns', $lines);
        $this->assertStringContainsString('search:news', $lines);
        $this->assertStringContainsString('left as unproductive 2x', $lines);
    }

    public function test_an_entry_from_before_values_were_kept_counts_its_rows_at_the_default_fill(): void
    {
        $m = $this->memory(false);
        $file = $m->file(self::ds('w'));
        mkdir(dirname($file), 0777, true);
        // Written before the rows' worth was kept: rows and cost only.
        file_put_contents($file, json_encode(['head:bakery' => ['lille|fr' => ['page:old.test' => ['runs' => 1, 'steps' => 2, 'rows' => 10, 'cost' => 20.0]]]]));
        $default = (float) \App\Lib\Engine\Thresholds::get('action.default_fill');
        $this->assertSame(['rows' => 10.0, 'cost' => 20.0, 'value' => 10 * $default], $m->familyPriors(self::ds('w'))['page:old.test']);
        $line = implode("\n", $m->lines(self::ds('w')));
        $this->assertStringContainsString('page:old.test (lille, fr): 10 kept rows for 20 credits over 1 runs', $line);
        $this->assertStringNotContainsString('fill', $line, 'how full its rows were was never measured: nothing is said of it');
        // A pass that measured its rows adds to the old figure taken at the default fill.
        $m->record(self::ds('w'), ['families' => [['family' => 'page:old.test', 'steps' => 1, 'cost' => 10.0, 'rows' => 4, 'value' => 4.0]]]);
        $this->assertSame(10 * $default + 4.0, $m->familyPriors(self::ds('w'))['page:old.test']['value']);
    }

    public function test_another_place_lends_its_search_types_but_not_its_hosts(): void
    {
        $m = $this->memory(false);
        $m->record(self::ds('w', 'Lille'), self::TRACE);
        $p = $m->familyPriors(self::ds('w', 'Lyon'));
        $this->assertArrayHasKey('search:maps', $p);
        $this->assertArrayNotHasKey('page:one.test', $p, 'a host of another place is no prior here');
    }

    public function test_a_snapshot_restores_the_memory_as_a_pass_read_it(): void
    {
        $m = $this->memory(true);
        $m->record(self::ds('alpha'), self::TRACE);
        $snap = $m->snapshot(self::ds('alpha'));
        $this->assertSame('knowledge/workspaces/alpha/' . FileSourceMemory::FILE, $snap['file']);
        $other = $this->dir . '/replay';
        FileSourceMemory::restore($other, $snap);
        $this->assertSame($m->familyPriors(self::ds('alpha')), (new FileSourceMemory($other, true, static fn(Dataset $d): string => 'head:bakery'))->familyPriors(self::ds('alpha')));
        FileSourceMemory::restore($other, ['file' => '../escape/' . FileSourceMemory::FILE, 'data' => []]);
        $this->assertFileDoesNotExist($this->dir . '/escape/' . FileSourceMemory::FILE);
        unlink($other . '/' . $snap['file']);
        rmdir($other . '/knowledge/workspaces/alpha');
        rmdir($other . '/knowledge/workspaces');
        rmdir($other . '/knowledge');
        rmdir($other);
    }

    public function test_hosted_each_workspace_has_its_own(): void
    {
        $m = $this->memory(true);
        $m->record(self::ds('alpha'), self::TRACE);
        $this->assertNotSame([], $m->familyPriors(self::ds('alpha')));
        $this->assertSame([], $m->familyPriors(self::ds('beta')), 'one customer\'s sources are never another\'s');
        $this->assertFileExists($this->dir . '/knowledge/workspaces/alpha/' . FileSourceMemory::FILE);
    }
}
