<?php
namespace App\Test\Discovery;

use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\SerpProvider;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * A search whose results are rows themselves (Maps places, job postings), with the parked change
 * search_result_rows: every row of its page is kept (the cap on links a query walks is for links),
 * and it is read page by page while its pages add rows. Off, as before: a page gives at most the
 * cap's rows and the search is searched once. One mechanism for every search type whose results
 * are rows: nothing here is about one kind of row.
 */
class SearchResultRowsTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void { $this->clearSwitches(); }

    protected function tearDown(): void { $this->restoreSwitches(); }

    private function on(): void { putenv('SJ_PARKED_ON=search_result_rows'); }

    /** On in production since 2026-11-20 (app/Config/parked.json): its off side asked for by name. */
    private function off(): void { putenv('SJ_PARKED_OFF=search_result_rows'); }

    /** @return list<array<string,mixed>> $n Maps places, numbered from $from */
    private static function places(int $n, int $from = 1): array
    {
        $out = [];
        for ($i = $from; $i < $from + $n; $i++) {
            $out[] = ['title' => "Place $i", 'address' => "$i Main St", 'phone' => "+1555000$i", 'cid' => "c$i", 'maps' => true, 'position' => $i];
        }
        return $out;
    }

    /** A SERP whose answer for each page is scripted (by the page asked: 1 when none). @param array<int, list<array<string,mixed>>> $pages */
    private function serp(array $pages): SerpProvider
    {
        return new class($pages) implements SerpProvider {
            /** @var list<array<string,mixed>> */
            public array $calls = [];
            public function __construct(private array $pages) {}
            public function search(string $query, array $opts = []): array
            {
                $this->calls[] = $opts;
                return $this->pages[(int) ($opts['page'] ?? 1)] ?? [];
            }
        };
    }

    private function disc(SerpProvider $serp): Discoverer
    {
        $noNext = new class implements Paginator {
            public function next(string $currentUrl, int $currentPage, ?string $currentHtml = null): ?string { return null; }
        };
        return new Discoverer($serp, new FakePageReader(), $noNext);
    }

    private static function mapsCursor(): Cursor
    {
        return new Cursor(Cursor::MAPS_QUERY, 'clinics in town', '', ['search_type' => 'maps']);
    }

    public function test_off_a_page_keeps_at_most_the_link_cap_and_the_search_is_searched_once(): void
    {
        $this->off();
        $serp = $this->serp([1 => self::places(20)]);
        $c = self::mapsCursor();
        $got = [];
        $this->disc($serp)->step($c, 1, [], function (array $rows) use (&$got): int { array_push($got, ...$rows); return count($rows); });

        $this->assertCount(8, $got, 'as before: the cap on links a query walks also drops places');
        $this->assertSame(Cursor::EXHAUSTED, $c->state);
        $this->assertArrayNotHasKey('page', $serp->calls[0]);
    }

    public function test_on_every_place_of_the_page_is_kept(): void
    {
        $this->on();
        $serp = $this->serp([1 => self::places(20)]);
        $c = self::mapsCursor();
        $got = [];
        $this->disc($serp)->step($c, 1, [], function (array $rows) use (&$got): int { array_push($got, ...$rows); return 0; });

        $this->assertCount(20, $got, 'all 20 places the search paid for');
        $this->assertStringContainsString('Place 1"', json_encode($got[0]['data']));
        $this->assertStringContainsString('Place 20"', json_encode($got[19]['data']));
        $this->assertSame(Cursor::EXHAUSTED, $c->state, 'a page that added nothing ends the search');
    }

    public function test_on_the_search_reads_its_next_page_while_pages_add_rows(): void
    {
        $this->on();
        $serp = $this->serp([1 => self::places(20), 2 => self::places(20, 21), 3 => self::places(5, 1)]);
        $c = self::mapsCursor();
        $disc = $this->disc($serp);
        $added = [20, 20, 0];   // page 3 gives only places the dataset has
        $deliver = function (array $rows) use (&$added): int { return array_shift($added); };

        $disc->step($c, 1, [], $deliver);
        $this->assertSame(Cursor::OPEN, $c->state, 'page 1 added rows: its next page is read');
        $this->assertSame(2, $c->page);
        $disc->step($c, 1, [], $deliver);
        $this->assertSame(2, $serp->calls[1]['page'] ?? null, 'page 2 asked by its number');
        $this->assertSame(Cursor::OPEN, $c->state);
        $disc->step($c, 1, [], $deliver);
        $this->assertSame(3, $serp->calls[2]['page'] ?? null);
        $this->assertSame(Cursor::EXHAUSTED, $c->state, 'a page that added nothing ends the paging');
        $this->assertSame(3, $c->pagesRead);
        $this->assertSame([], $disc->step($c, 1, [], $deliver), 'an ended search is not searched again');
        $this->assertCount(3, $serp->calls);
    }

    public function test_on_an_empty_page_and_the_page_cap_end_the_paging(): void
    {
        $this->on();
        $serp = $this->serp([1 => self::places(20)]);   // page 2: no results
        $c = self::mapsCursor();
        $disc = $this->disc($serp);
        $disc->step($c, 1, [], fn(array $rows): int => count($rows));
        $disc->step($c, 1, [], fn(array $rows): int => count($rows));
        $this->assertSame(Cursor::EXHAUSTED, $c->state, 'no result on page 2');

        $pages = [];
        for ($p = 1; $p <= Discoverer::MAX_ROW_RESULT_PAGES + 2; $p++) { $pages[$p] = self::places(20, $p * 100); }
        $serp = $this->serp($pages);
        $c = self::mapsCursor();
        $disc = $this->disc($serp);
        for ($i = 0; $i < Discoverer::MAX_ROW_RESULT_PAGES + 2 && $c->isOpen(); $i++) {
            $disc->step($c, 1, [], fn(array $rows): int => count($rows));
        }
        $this->assertCount(Discoverer::MAX_ROW_RESULT_PAGES, $serp->calls, 'never past the page cap');
        $this->assertSame(Cursor::EXHAUSTED, $c->state);
    }

    public function test_on_job_postings_page_the_same_way(): void
    {
        $this->on();
        $job = static fn(int $i): array => ['title' => "Role $i", 'company_name' => "Firm $i", 'link' => "https://jobs.test/$i", 'jobs' => true];
        $serp = $this->serp([1 => array_map($job, range(1, 10)), 2 => array_map($job, range(11, 14))]);
        $c = new Cursor(Cursor::JOBS_QUERY, 'php developer', '', ['search_type' => 'jobs']);
        $disc = $this->disc($serp);
        $disc->step($c, 1, [], fn(array $rows): int => count($rows));
        $this->assertSame(Cursor::OPEN, $c->state);
        $disc->step($c, 1, [], fn(array $rows): int => count($rows));
        $this->assertSame(2, $serp->calls[1]['page'] ?? null);
    }

    public function test_on_result_links_still_take_the_link_cap(): void
    {
        $this->on();
        $links = [];
        for ($i = 1; $i <= 12; $i++) { $links[] = ['title' => "Directory $i", 'link' => "https://dir$i.test/list", 'position' => $i]; }
        $serp = $this->serp([1 => $links]);
        $c = new Cursor(Cursor::SERP_QUERY, 'clinics directory', '', ['search_type' => 'search']);
        $found = $this->disc($serp)->step($c, 1, [], fn(array $rows): int => count($rows));

        $this->assertCount(8, $found, 'links to walk keep their cap');
        $this->assertSame(Cursor::EXHAUSTED, $c->state, 'a web search is searched once');
    }

    public function test_on_a_search_over_several_places_is_not_paged(): void
    {
        $this->on();
        $serp = $this->serp([1 => self::places(20)]);
        $c = self::mapsCursor();
        $this->disc($serp)->step($c, 1, ['locations' => ['Town A', 'Town B']], fn(array $rows): int => count($rows));
        $this->assertSame(Cursor::EXHAUSTED, $c->state, 'its pages would not line up across places');
    }
}
