<?php

declare(strict_types=1);

namespace App\Test\Engine\Memory;

use App\Lib\Engine\Memory\CompositeSourceMemory;
use App\Lib\Engine\Memory\FileSourceMemory;
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Domain\Dataset;
use PHPUnit\Framework\TestCase;

final class CompositeSourceMemoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_composite_' . getmypid() . '_' . bin2hex(random_bytes(3));
        mkdir($this->dir . '/knowledge', 0777, true);
        copy(dirname(__DIR__) . '/fixtures/learned-rules.json', $this->dir . '/knowledge/rules.json');
    }

    protected function tearDown(): void
    {
        foreach (['/replay', ''] as $sub) {
            foreach (glob($this->dir . $sub . '/knowledge/*') ?: [] as $f) { if (is_file($f)) { unlink($f); } }
            foreach ([$this->dir . $sub . '/knowledge', $this->dir . $sub] as $d) { if (is_dir($d)) { rmdir($d); } }
        }
    }

    private function memory(): CompositeSourceMemory
    {
        return new CompositeSourceMemory(new FileSourceMemory($this->dir, false, static fn(Dataset $d): string => 'head:bakery'),
            LearnedSitesTest::sites($this->dir . '/knowledge/rules.json'));
    }

    /** v2's own memory of one pass: a maps family, and a host the learned store knows too. */
    private function remember(CompositeSourceMemory $m): void
    {
        $m->record(LearnedSitesTest::ds(), ['families' => [
            ['family' => 'search:maps', 'steps' => 2, 'cost' => 10.0, 'rows' => 20, 'value' => 15.0, 'pages' => 2, 'settled' => 2, 'paid' => 2, 'left' => null],
            ['family' => 'page:dense-list.test', 'steps' => 1, 'cost' => 10.0, 'rows' => 2, 'value' => 1.0, 'pages' => 1, 'settled' => 1, 'paid' => 1, 'left' => null],
        ]]);
    }

    public function test_its_own_lines_come_first_then_the_learned_ones_within_the_cap(): void
    {
        $m = $this->memory();
        $this->remember($m);
        $lines = $m->lines(LearnedSitesTest::ds());
        $this->assertStringStartsWith('search:maps (any place): 20 kept rows', $lines[0]);
        $this->assertStringStartsWith('page:dense-list.test (any place)', $lines[1]);
        $this->assertStringStartsWith('maps_search (measured on earlier searches)', $lines[2], 'then the learned ones, cheapest first');
        $this->assertCount(8, $lines);
        $this->assertCount(3, $m->lines(LearnedSitesTest::ds(), 3), 'the cap holds over both');
        // The learned ones keep their room (LEARNED_ROOM) however many v2's own lines there are: a dear directory's "only on
        // each entry's own page" is what the planner needs most.
        $this->assertSame($lines, $m->lines(LearnedSitesTest::ds(), 2 + CompositeSourceMemory::LEARNED_ROOM));
        $this->assertStringStartsWith('maps_search (measured on earlier searches)', $m->lines(LearnedSitesTest::ds(), 2)[0], 'a cap under the room: learned only');
    }

    public function test_its_own_priors_stand_and_a_learned_host_fills_in_where_it_has_none(): void
    {
        $m = $this->memory();
        $this->remember($m);
        $p = $m->familyPriors(LearnedSitesTest::ds());
        $this->assertSame(['rows' => 2.0, 'cost' => 10.0, 'value' => 1.0], $p['page:dense-list.test'], 'v2\'s own figure, not the learned one');
        $this->assertSame((float) Thresholds::get('prior.learned_weight'), $p['page:detail-only.test']['weight']);
        $this->assertArrayHasKey('search:maps', $p);
    }

    public function test_a_snapshot_holds_both_parts_and_restores_them(): void
    {
        $m = $this->memory();
        $this->remember($m);
        $snap = $m->snapshot(LearnedSitesTest::ds());
        $this->assertSame('knowledge/' . FileSourceMemory::FILE, $snap['file']);
        $this->assertSame('knowledge/rules.json', $snap['learned']['file']);
        $other = $this->dir . '/replay';
        CompositeSourceMemory::restore($other, $snap);
        $replayed = new CompositeSourceMemory(new FileSourceMemory($other, false, static fn(Dataset $d): string => 'head:bakery'),
            LearnedSitesTest::sites($other . '/knowledge/rules.json'));
        // The host facts are the recording's own (restored apart): the rows and the tools are back, the costs are not.
        $this->assertSame($m->familyPriors(LearnedSitesTest::ds())['search:maps'], $replayed->familyPriors(LearnedSitesTest::ds())['search:maps']);
        $this->assertStringContainsString('maps_search (measured on earlier searches): 40 kept rows', implode("\n", $replayed->lines(LearnedSitesTest::ds())));
        // A snapshot from before the learned part (v2's own only) restores as it did.
        CompositeSourceMemory::restore($other, ['file' => $snap['file'], 'data' => $snap['data']]);
        $this->assertNull((new CompositeSourceMemory(new FileSourceMemory($this->dir . '/nowhere', false), LearnedSitesTest::sites($this->dir . '/knowledge/none.json')))
            ->snapshot(LearnedSitesTest::ds('', [])), 'nothing to read: no snapshot');
    }
}
