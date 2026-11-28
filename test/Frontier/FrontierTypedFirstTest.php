<?php
namespace Test\Frontier;

use App\Lib\Harvester\Campaign\CampaignStepper;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use PHPUnit\Framework\TestCase;

/**
 * The operator's remote PHP jobs search (5939169d076c12db) planned 8 jobs searches after 79 web
 * searches; a round runs 4 new searches and its 30-minute pass ran one round: no jobs search ran.
 * With typed searches told (Frontier::nextStep's $typed, the parked change typed_searches_first),
 * they take turns with the web searches from each round's first new search.
 */
final class FrontierTypedFirstTest extends TestCase
{
    /** 6 web searches, then a site search, then 3 jobs searches, as a plan composes them. */
    private static function frontier(): Frontier
    {
        $f = new Frontier('s1');
        $f->add(new Cursor(Cursor::SITE_SEARCH, 'board.test: tag=php', 'board.test', ['site' => 'board.test', 'search' => ['tag' => 'php']]));
        foreach (range(1, 6) as $i) { $f->add(new Cursor(Cursor::SERP_QUERY, "web $i")); }
        foreach (range(1, 3) as $i) { $f->add(new Cursor(Cursor::JOBS_QUERY, "jobs $i", '', ['search_type' => 'jobs', 'remote' => true])); }
        return $f;
    }

    /** One round: every step reads one page; a search's step adds one listing on its own host. @return list<string> */
    private static function round(Frontier $f, ?callable $typed): array
    {
        $steps = [];
        $f->beginRound();
        while (($s = $f->nextStep(2, static fn() => true, 4, $typed)) !== null) {
            [$c] = $s;
            $c->pagesRead += 1;
            $f->stepped($c, 1);
            if ($c->isQuery()) { $f->add(new Cursor(Cursor::LISTING, 'https://found.test/' . rawurlencode($c->value), 'found.test', ['query' => $c->value], Cursor::FROM_PLAN, $c->id())); }
            $steps[] = $c->value;
        }
        return $steps;
    }

    private static function typed(string $own = 'search'): callable
    {
        return CampaignStepper::typedSearches($own);
    }

    public function test_without_typed_searches_told_the_order_is_as_before(): void
    {
        $this->assertSame(['web 1', 'web 2', 'web 3', 'web 4', 'board.test: tag=php', 'https://found.test/web%201', 'https://found.test/web%202'],
            array_slice(self::round(self::frontier(), null), 0, 7), 'four web searches, then the site search and the pages they found');
    }

    public function test_typed_searches_take_turns_with_web_searches_from_each_round_s_first_search(): void
    {
        $f = self::frontier();
        $typed = self::typed();
        $r1 = self::round($f, $typed);
        $this->assertSame(['jobs 1', 'web 1', 'jobs 2', 'web 2', 'board.test: tag=php'], array_slice($r1, 0, 5),
            'round 1: a jobs search first, taking turns with the web searches; the site search before the pages they found');
        $r2 = self::round($f, $typed);
        $this->assertSame(['jobs 3', 'web 3', 'web 4', 'web 5'], array_slice($r2, 0, 4), 'round 2 starts with the last jobs search; then only web searches wait');
        $this->assertSame(['web 6'], array_slice(self::round($f, $typed), 0, 1));
    }

    public function test_a_search_of_the_search_s_own_type_a_web_search_and_a_lead_search_are_not_typed(): void
    {
        $typed = self::typed('search');
        $this->assertTrue($typed(new Cursor(Cursor::JOBS_QUERY, 'q', '', ['search_type' => 'jobs'])));
        $this->assertTrue($typed(new Cursor(Cursor::SERP_QUERY, 'q', '', ['search_type' => 'news'])));
        $this->assertTrue($typed(new Cursor(Cursor::SITE_SEARCH, 'x', 'board.test', ['site' => 'board.test', 'search' => []])));
        $this->assertFalse($typed(new Cursor(Cursor::SERP_QUERY, 'q')));
        $this->assertFalse($typed(new Cursor(Cursor::SERP_QUERY, 'q', '', ['search_type' => 'search'])));
        $this->assertFalse($typed(new Cursor(Cursor::SERP_QUERY, '"Paper" paper', '', ['lead' => 'Paper', 'search_type' => 'news'])), 'a lead follow-up keeps its own order');
        $this->assertFalse($typed(new Cursor(Cursor::LISTING, 'https://found.test/a', 'found.test', ['query' => 'q'])));
        // On a maps search, every web search runs on maps too: a maps search there is not held back, so it is not typed.
        $maps = self::typed('maps');
        $this->assertFalse($maps(new Cursor(Cursor::MAPS_QUERY, 'dentist Maarif', '', ['search_type' => 'maps'])));
        $this->assertTrue($maps(new Cursor(Cursor::JOBS_QUERY, 'q', '', ['search_type' => 'jobs'])));
    }
}
