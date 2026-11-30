<?php

declare(strict_types=1);

namespace App\Test\Discovery;

use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\SerpProvider;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/** A web search's result pages: each is its address and its search, its id its address alone. */
final class ResultPagesTest extends TestCase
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

    public function test_a_result_page_is_its_address_and_its_search(): void
    {
        $pages = self::found();
        $this->assertCount(2, $pages);
        $this->assertSame('https://guide.test/yoga', $pages[0]->value);
        $this->assertSame(['query' => 'yoga studios barcelona'], $pages[0]->params);
        $this->assertSame(Cursor::idFor(Cursor::LISTING, 'https://guide.test/yoga'), $pages[0]->id(), 'its id is its address alone');
    }
}
