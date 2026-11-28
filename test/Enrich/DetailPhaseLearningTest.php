<?php
namespace App\Test\Enrich;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\DetailPhase;
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use PHPUnit\Framework\TestCase;

/**
 * What a host's rows teach the detail phase: only entries with a link of their own count as
 * linking their own page, and a field the host's detail pages are known not to give is not held
 * again, in this search or the next one.
 */
final class DetailPhaseLearningTest extends TestCase
{
    private const LIST = 'https://dir.test/list';

    private static function schema(): array
    {
        return [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ];
    }

    /** @param callable(int):string|null $detail the row's detail link, by index */
    private static function rows(int $n, ?callable $detail): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $source = ['source' => 'extract', 'url' => self::LIST . '?page=1', 'host' => 'dir.test'];
            if ($detail !== null) {
                $source['detail_url'] = $detail($i);
            }
            $out[] = new DatasetRow("r{$i}", 'ds', 1, ['name' => "Entry {$i}"], $source, [], 50, 'pending', null, "k{$i}");
        }
        return $out;
    }

    private static function phase(?HostKnowledge $k = null, ?Frontier $f = null): DetailPhase
    {
        return new DetailPhase(self::schema(), $f ?? new Frontier('s2'), $k, 5, 0.8);
    }

    public function test_stored_rows_with_their_own_links_teach_the_host(): void
    {
        $this->assertSame(['dir.test' => ['phone']], self::phase()->learnFromStored(self::rows(6, static fn(int $i): string => "https://dir.test/p/{$i}"), false));
    }

    public function test_a_link_to_the_listing_itself_or_one_every_row_shares_is_no_entry_link(): void
    {
        $self = self::rows(6, static fn(int $i): string => self::LIST . '?page=1');
        $this->assertSame([], self::phase()->learnFromStored($self, false), 'the listing page is not the entry\'s own page');

        $shared = self::rows(6, static fn(int $i): string => 'https://dir.test/book-now');
        $this->assertSame([], self::phase()->learnFromStored($shared, false), 'one page every row links is no row\'s own page');
    }

    public function test_listing_entries_without_links_of_their_own_teach_nothing(): void
    {
        $entries = [];
        foreach (range(1, 6) as $i) {
            $entries[] = ['data' => ['name' => "Entry {$i}"], 'provenance' => ['url' => self::LIST, 'detail_url' => self::LIST]];
        }
        $phase = self::phase();
        $this->assertSame([], $phase->learn('dir.test', $entries), 'entries "linking" the listing page itself');

        $own = array_map(static fn(int $i): array => ['data' => ['name' => "Entry {$i}"], 'provenance' => ['url' => self::LIST, 'detail_url' => "https://dir.test/p/{$i}"]], range(1, 6));
        $this->assertSame(['phone'], self::phase()->learn('dir.test', $own));
    }

    public function test_a_field_the_host_knowledge_knows_the_detail_pages_do_not_give_is_not_held_again(): void
    {
        // Earlier searches read the host's detail pages for phones 8 times and found none.
        $k = new HostKnowledge();
        $k->noteDetailYield('dir.test', ['phone' => [8, 0]]);
        $rows = self::rows(6, static fn(int $i): string => "https://dir.test/p/{$i}");

        $phase = self::phase($k);
        $this->assertSame([], $phase->learnFromStored($rows, false));
        $this->assertSame([], $phase->fieldsFor('dir.test'));
        $this->assertSame(['phone'], $phase->dropped('dir.test'), 'the gap fill honours it too');
        $this->assertSame([], self::phase($k)->learn('dir.test', array_map(static fn(int $i): array => ['data' => ['name' => "E{$i}"],
            'provenance' => ['url' => self::LIST, 'detail_url' => "https://dir.test/p/{$i}"]], range(1, 6))));

        // A host whose pages did give phones (1 in 4 reads) is still learned.
        $g = new HostKnowledge();
        $g->noteDetailYield('dir.test', ['phone' => [8, 2]]);
        $this->assertSame(['dir.test' => ['phone']], self::phase($g)->learnFromStored($rows, false));
    }

    public function test_a_drop_carries_into_the_next_search_over_the_frontier(): void
    {
        $f = new Frontier('s1');
        $f->noteDetailYield('dir.test', ['phone' => [6, 0]], 5);
        $next = Frontier::fromArray($f->toArray(), 's2');

        $this->assertTrue($next->rolledOver);
        $this->assertSame(['phone'], $next->droppedFields('dir.test'));
        $this->assertSame([], $next->detailHosts(), 'nothing else is carried');
        $this->assertSame([], self::phase(null, $next)->learnFromStored(self::rows(6, static fn(int $i): string => "https://dir.test/p/{$i}"), false));
    }

    public function test_drops_expire_after_thirty_days_in_the_frontier_and_the_host_knowledge(): void
    {
        $f = new Frontier('s1');
        $f->noteDetailYield('dir.test', ['phone' => [6, 0]], 5);
        $later = time() + 31 * 86400;
        $this->assertSame([], Frontier::fromArray($f->toArray(), 's2', $later)->droppedFields('dir.test'), 'sites change: the host is probed again');
        $this->assertSame(['phone'], Frontier::fromArray($f->toArray(), 's2', time() + 29 * 86400)->droppedFields('dir.test'));

        $undated = $f->toArray();
        unset($undated['hosts']['dir.test']['dropped_at']);
        $this->assertSame([], Frontier::fromArray($undated, 's2')->droppedFields('dir.test'), 'a drop without a date is not carried');

        $k = new HostKnowledge();
        $k->noteDetailYield('dir.test', ['phone' => [8, 0]]);
        $this->assertSame(['phone'], $k->barrenKeys('dir.test', 5, 0.1, Frontier::DROP_TTL));
        $this->assertSame([], $k->barrenKeys('dir.test', 5, 0.1, Frontier::DROP_TTL, $later));
    }

    public function test_an_estimate_learns_from_stored_rows_without_writing_the_frontier(): void
    {
        $f = new Frontier('s2');
        $before = $f->toArray();
        $phase = self::phase(null, $f);

        $this->assertSame(['dir.test' => ['phone']], $phase->learnFromStored(self::rows(6, static fn(int $i): string => "https://dir.test/p/{$i}"), false));
        $this->assertSame($before, $f->toArray(), 'nothing is written');
        $this->assertSame(['phone'], $phase->fieldsFor('dir.test'), 'the estimate still counts the host');
        $this->assertSame(['dir.test'], $phase->backlogHosts());
    }

    public function test_after_expiry_a_field_is_judged_again_on_new_reads_only(): void
    {
        $k = new HostKnowledge();
        $k->noteDetailYield('dir.test', ['phone' => [8, 0]]);
        $later = time() + 31 * 86400;

        $k->noteDetailYield('dir.test', ['phone' => [2, 0]], $later);
        $this->assertSame([], $k->barrenKeys('dir.test', 5, 0.1, Frontier::DROP_TTL, $later), '2 new reads are fewer than learn_after');
        $this->assertSame([2, 0], $k->all()['dir.test']['detail_yield']['phone'], 'the old counts are not added to');

        $k->noteDetailYield('dir.test', ['phone' => [3, 0]], $later);
        $this->assertSame(['phone'], $k->barrenKeys('dir.test', 5, 0.1, Frontier::DROP_TTL, $later), '5 new barren reads');
    }
}
