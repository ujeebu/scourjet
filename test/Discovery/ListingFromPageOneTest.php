<?php
namespace App\Test\Discovery;

use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Paginate\ParamPaginator;
use App\Lib\Harvester\Provider\SerpProvider;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * The parked change listing_from_page_one: a search result that is a later page of a paginated
 * list starts the list at its first page, so the walk reads the list in order from its start.
 */
class ListingFromPageOneTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void { $this->clearSwitches(); }

    protected function tearDown(): void { $this->restoreSwitches(); }

    public function test_the_first_page_of_a_later_page(): void
    {
        $this->assertSame(['url' => 'https://dir.test/list?city=x&page=1', 'path' => false], ParamPaginator::firstPage('https://dir.test/list?city=x&page=4'));
        $this->assertSame(['url' => 'https://dir.test/list?pg=1', 'path' => false], ParamPaginator::firstPage('https://dir.test/list?pg=12'));
        $this->assertSame(['url' => 'https://dir.test/en/dentist/town/', 'path' => true], ParamPaginator::firstPage('https://dir.test/en/dentist/town/page/12'));
        $this->assertSame(['url' => 'https://dir.test/x/?sort=a', 'path' => true], ParamPaginator::firstPage('https://dir.test/x/page/3/?sort=a'));
        $this->assertNull(ParamPaginator::firstPage('https://dir.test/list?page=1'), 'page 1 already');
        $this->assertNull(ParamPaginator::firstPage('https://dir.test/list'));
        $this->assertNull(ParamPaginator::firstPage('https://dir.test/page/2-of-my-story-about-pages/intro'), 'a word, not a page number segment');
        $this->assertSame('https://dir.test/en/dentist/town/page/2', ParamPaginator::pathPage('https://dir.test/en/dentist/town/', 2));
        $this->assertSame('https://dir.test/x/page/3?sort=a', ParamPaginator::pathPage('https://dir.test/x/?sort=a', 3));
    }

    /** @param list<array<string,mixed>> $links */
    private function step(array $links): array
    {
        $serp = new class($links) implements SerpProvider {
            public function __construct(private array $links) {}
            public function search(string $query, array $opts = []): array { return $this->links; }
        };
        $disc = new Discoverer($serp, new FakePageReader());
        return $disc->step(new Cursor(Cursor::SERP_QUERY, 'clinics directory'), 1, [], fn(array $rows): int => count($rows));
    }

    public function test_a_result_on_a_later_page_starts_its_list_at_page_one_with_the_switch_on(): void
    {
        $links = [
            ['title' => 'Clinics, page 12', 'link' => 'https://dir.test/en/clinic/town/page/12', 'position' => 1],
            ['title' => 'Clinics', 'link' => 'https://other.test/list?page=4', 'position' => 2],
            ['title' => 'Clinic A', 'link' => 'https://clinic-a.test/', 'position' => 3],
        ];
        $off = array_map(static fn(Cursor $c): string => $c->value, $this->step($links));
        $this->assertSame(['https://dir.test/en/clinic/town/page/12', 'https://other.test/list?page=4', 'https://clinic-a.test/'], $off);

        putenv('SJ_PARKED_ON=listing_from_page_one');
        $on = $this->step($links);
        $this->assertSame(['https://dir.test/en/clinic/town/', 'https://other.test/list?page=1', 'https://clinic-a.test/'],
            array_map(static fn(Cursor $c): string => $c->value, $on));
        $this->assertTrue($on[0]->params['page_path'] ?? false, 'its later pages are /page/N');
        $this->assertArrayNotHasKey('page_path', $on[1]->params);
    }

    public function test_two_results_on_pages_of_one_list_are_one_walk(): void
    {
        putenv('SJ_PARKED_ON=listing_from_page_one');
        $on = $this->step([
            ['title' => 'Clinics p4', 'link' => 'https://dir.test/list?page=4', 'position' => 1],
            ['title' => 'Clinics p9', 'link' => 'https://dir.test/list?page=9', 'position' => 2],
        ]);
        $this->assertSame(['https://dir.test/list?page=1'], array_map(static fn(Cursor $c): string => $c->value, $on));
    }

    public function test_the_walk_numbers_the_later_pages_of_a_path_list_when_the_page_names_no_next_link(): void
    {
        putenv('SJ_PARKED_ON=listing_from_page_one');
        $reader = new FakePageReader([[['name' => 'Clinic A'], ['name' => 'Clinic B']], [['name' => 'Clinic C']]]);
        $disc = new Discoverer(new class implements SerpProvider { public function search(string $q, array $o = []): array { return []; } }, $reader);
        $c = new Cursor(Cursor::LISTING, 'https://dir.test/en/clinic/town/', 'dir.test', ['query' => 'q', 'page_path' => true]);
        $disc->step($c, 2, [], fn(array $rows): int => count($rows));
        $this->assertSame(['https://dir.test/en/clinic/town/', 'https://dir.test/en/clinic/town/page/2'], array_column($reader->calls, 'url'));
    }
}
