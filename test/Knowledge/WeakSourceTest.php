<?php
namespace App\Test\Knowledge;

use App\Lib\Harvester\Knowledge\HostKnowledge;
use PHPUnit\Framework\TestCase;

/** A weak source, learned from outcomes as a site fact (written and read here only: no pass uses it yet). Hosts are made up. */
final class WeakSourceTest extends TestCase
{
    public function test_a_host_whose_rows_are_never_confirmed_by_their_own_page_across_searches_is_a_weak_source(): void
    {
        $k = new HostKnowledge();
        $now = 1_800_000_000;
        $k->noteRelayedRows('www.doc-share.test', 'ds-one', 8, 0, $now);
        $k->noteRelayedRows('doc-share.test', 'ds-two', 7, 0, $now);
        $this->assertFalse($k->weakSource('doc-share.test', 86400 * 90, $now), 'two searches are not enough');
        $k->noteRelayedRows('doc-share.test', 'ds-three', 6, 0, $now);
        $this->assertTrue($k->weakSource('doc-share.test', 86400 * 90, $now));
        $this->assertFalse($k->weakSource('doc-share.test', 86400 * 90, $now + 86400 * 91), 'old outcomes are forgotten');

        $k->noteRelayedRows('doc-share.test', 'ds-four', 5, 1, $now);
        $this->assertFalse($k->weakSource('doc-share.test', 86400 * 90, $now), 'one row confirmed by its own page: not weak');

        $k->noteRelayedRows('small.test', 'a', 2, 0, $now);
        $k->noteRelayedRows('small.test', 'b', 2, 0, $now);
        $k->noteRelayedRows('small.test', 'c', 2, 0, $now);
        $this->assertFalse($k->weakSource('small.test', 86400 * 90, $now), 'too few rows tried');
    }

    public function test_only_counts_are_kept_never_a_dataset_id(): void
    {
        $k = new HostKnowledge();
        $k->noteRelayedRows('doc-share.test', 'f14e6c4f57c023f9', 3, 0, 1_800_000_000);
        $k->noteRelayedRows('doc-share.test', 'f14e6c4f57c023f9', 4, 0, 1_800_000_000);
        $entry = $k->all()['doc-share.test']['relayed_rows'];
        $this->assertCount(1, $entry, 'one search, its latest outcome');
        $this->assertStringNotContainsString('f14e6c4f57c023f9', (string) json_encode($entry));
        $this->assertSame(['tried' => 4, 'confirmed' => 0, 'at' => 1_800_000_000], array_values($entry)[0]);
    }
}
