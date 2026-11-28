<?php

declare(strict_types=1);

namespace App\Test\Discovery;

use App\Lib\Engine\Run\PageRanker;
use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\SerpProvider;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/** With the parked model_rank, a search's result pages keep the result as the search showed it (for the local reranker). */
final class ResultTextTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void { $this->clearSwitches(); }

    protected function tearDown(): void { $this->restoreSwitches(); }

    /** @return list<Cursor> the listings one web search's step found */
    private static function found(): array
    {
        $serp = new class implements SerpProvider {
            public function search(string $query, array $opts = []): array
            {
                return [['link' => 'https://guide.test/yoga', 'title' => 'The 15 best yoga studios in Barcelona', 'description' => 'Addresses and prices', 'position' => 1],
                    ['link' => 'https://pizza.test/', 'title' => 'Pizza in Barcelona', 'position' => 2]];
            }
        };
        $noNext = new class implements Paginator {
            public function next(string $currentUrl, int $currentPage, ?string $currentHtml = null): ?string { return null; }
        };
        $search = new Cursor(Cursor::SERP_QUERY, 'yoga studios barcelona');
        return array_values(array_filter((new Discoverer($serp, new FakePageReader(), $noNext))->step($search, 1, [], static fn(array $rows): int => 0),
            static fn($c): bool => $c instanceof Cursor && $c->kind === Cursor::LISTING));
    }

    public function test_off_a_result_page_is_its_address_and_its_search_as_before(): void
    {
        $pages = self::found();
        $this->assertCount(2, $pages);
        $this->assertArrayNotHasKey(PageRanker::PARAM, $pages[0]->params);
    }

    public function test_on_it_keeps_the_results_title_and_snippet_and_names_the_same_page(): void
    {
        putenv('SJ_PARKED_ON=model_rank');
        $pages = self::found();
        $this->assertSame("The 15 best yoga studios in Barcelona\nAddresses and prices", $pages[0]->params[PageRanker::PARAM]);
        $this->assertSame("Pizza in Barcelona", $pages[1]->params[PageRanker::PARAM], "a result with no snippet: its title");
        $this->assertSame(Cursor::idFor(Cursor::LISTING, 'https://guide.test/yoga'), $pages[0]->id(), 'its id is its address alone');
    }
}
