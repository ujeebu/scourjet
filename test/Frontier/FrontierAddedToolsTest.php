<?php
namespace Test\Frontier;

use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use PHPUnit\Framework\TestCase;

/**
 * The tool evaluation's Lyon accountants pass (tool_policy, 2026-11-16): an answer engine and its 20
 * name checks ran first and took the round's four searches, so the plan's maps search, the best tool
 * there, ran three minutes into the pass. A tool the policy adds now runs on a share of its own
 * (Frontier::nextStep's $added), never on the plan's: the plan's searches all run in the round, and
 * the added tool's steps come after them (no evidence) or take turns with them (earned).
 */
final class FrontierAddedToolsTest extends TestCase
{
    /** Four plan searches (two on the web, two on maps), then the policy's answer prompt. */
    private static function frontier(): Frontier
    {
        $f = new Frontier('s1');
        foreach (['web a', 'web b'] as $q) { $f->add(new Cursor(Cursor::SERP_QUERY, $q, '', ['search_type' => 'search'])); }
        foreach (['maps a', 'maps b'] as $q) { $f->add(new Cursor(Cursor::MAPS_QUERY, $q, '', [])); }
        $f->add(new Cursor(Cursor::SERP_QUERY, 'name some firms', '', ['answer_engine' => 'chatgpt', 'max' => 20], Cursor::FROM_POLICY));
        return $f;
    }

    /** A share for every cursor the policy added, and for every lead follow-up under one (as ToolPolicy::share tells them). */
    private static function share(int $share, bool $ahead): callable
    {
        return static function (Cursor $c, Frontier $f) use ($share, $ahead): ?array {
            $root = $c;
            while ($root->parent !== null && ($up = $f->get($root->parent)) !== null) { $root = $up; }
            return $root->origin === Cursor::FROM_POLICY ? ['tool' => 'answer:chatgpt', 'share' => $share, 'ahead' => $ahead] : null;
        };
    }

    /** One round: a step reads one page; the answer prompt names 6 candidates, each a lead's search under it. @return list<string> */
    private static function round(Frontier $f, ?callable $added): array
    {
        $steps = [];
        $f->beginRound();
        while (($s = $f->nextStep(2, static fn() => true, 4, null, $added)) !== null) {
            [$c] = $s;
            $c->pagesRead += 1;
            $f->stepped($c, 1);
            if ($c->isQuery()) { $c->close(Cursor::EXHAUSTED); }   // a search is read once
            // A plan search finds one listing page on its own host.
            if ($c->isQuery() && $c->origin === Cursor::FROM_PLAN && $c->parent === null) {
                $f->add(new Cursor(Cursor::LISTING, 'https://dir-' . md5($c->value) . '.test/list', 'dir-' . md5($c->value) . '.test', ['query' => $c->value], Cursor::FROM_PLAN, $c->id()));
            } elseif ($c->kind === Cursor::LISTING) { $c->close(Cursor::EXHAUSTED); }
            if (isset($c->params['answer_engine'])) {
                foreach (range(1, 6) as $i) { $f->add(new Cursor(Cursor::SERP_QUERY, "\"Firm $i\"", '', ['lead' => "Firm $i"], Cursor::FROM_POLICY, $c->id())); }
            }
            $steps[] = $c->value;
        }
        return $steps;
    }

    public function test_an_added_tool_with_no_evidence_runs_after_the_plan_s_searches_on_its_own_small_share(): void
    {
        $f = self::frontier();
        $r1 = self::round($f, self::share(2, false));
        $this->assertSame(['web a', 'web b', 'maps a', 'maps b'], array_slice($r1, 0, 4), 'every one of the plan\'s searches first, the maps ones included');
        $this->assertCount(4, array_filter(array_slice($r1, 4, 4), static fn(string $s): bool => str_starts_with($s, 'https://dir-')), 'then the pages they found');
        $this->assertSame('name some firms', $r1[8], 'the answer engine after the plan\'s whole round, in the same round');
        $this->assertSame(['"Firm 1"'], array_values(array_filter($r1, static fn(string $s): bool => str_starts_with($s, '"Firm'))),
            'its share of the round is two steps: the prompt and one name check');
        $r2 = self::round($f, self::share(2, false));
        $this->assertSame(['"Firm 2"', '"Firm 3"'], array_values(array_filter($r2, static fn(string $s): bool => str_starts_with($s, '"Firm'))), 'two more the next round');
    }

    public function test_an_added_tool_with_no_evidence_is_held_while_the_plan_s_searches_have_links_to_resolve(): void
    {
        $f = self::frontier();
        $f->beginRound();
        $seen = [];
        while (($s = $f->nextStep(2, static fn() => true, 4, null, self::share(2, false), true)) !== null) {
            [$c] = $s;
            $c->pagesRead += 1;
            $f->stepped($c, 1);
            $c->close(Cursor::EXHAUSTED);
            $seen[] = $c->value;
        }
        $this->assertSame(['web a', 'web b', 'maps a', 'maps b'], $seen, 'held: the round goes to the links first (the stepper resolves them when nothing else is given)');
        $this->assertSame('name some firms', $f->nextStep(2, static fn() => true, 4, null, self::share(2, false), false)[0]->value, 'given once they are resolved');
    }

    /**
     * The tool evaluation's iPhone 17 Pro pass (understand_policy, 2026-11-16, at 3a227bf): after the plan's four shopping
     * searches and its Best Buy site search, the own searches of etsy.com and traderjoes.com the policy only explored ran
     * before the Amazon pages the shopping searches had found: a site's own search was no search to the share (only web,
     * maps and jobs searches were), so an unread one ranked as the plan's own site searches do, before the pages.
     */
    public function test_a_site_search_the_policy_only_explores_waits_for_the_pages_the_plan_s_searches_found(): void
    {
        $f = new Frontier('s1');
        foreach (['iphone price', 'iphone buy online', 'iphone retailers', 'where to buy iphone'] as $q) {
            $f->add(new Cursor(Cursor::SERP_QUERY, $q, '', ['search_type' => 'shopping']));
        }
        $f->add(new Cursor(Cursor::SITE_SEARCH, 'bestbuy.com: query=iphone', 'bestbuy.com', ['site' => 'bestbuy.com', 'search' => ['query' => 'iphone']]));
        foreach (['etsy.com', 'traderjoes.com'] as $h) {
            $f->add(new Cursor(Cursor::SITE_SEARCH, "$h: query=iphone", $h, ['site' => $h, 'search' => ['query' => 'iphone']], Cursor::FROM_POLICY));
        }
        // As ToolPolicy::share tells them: no evidence for those sites, one step a round once the plan's round is done.
        $added = static function (Cursor $c, Frontier $f): ?array {
            $root = $c;
            while ($root->parent !== null && ($up = $f->get($root->parent)) !== null) { $root = $up; }
            return $root->origin === Cursor::FROM_POLICY ? ['tool' => 'site_search:' . $root->host, 'share' => 1, 'ahead' => false] : null;
        };
        // The search's own type is shopping: its typed searches are its site searches (the policy's preferred()).
        $typed = \App\Lib\Harvester\Campaign\CampaignStepper::typedSearches('shopping');
        $f->beginRound();
        $steps = [];
        while (($s = $f->nextStep(2, static fn() => true, 4, $typed, $added)) !== null) {
            [$c] = $s;
            $c->pagesRead += 1;
            $f->stepped($c, 1);
            $c->close(Cursor::EXHAUSTED);
            // Each shopping search finds one offer page on amazon.com.
            if ($c->isQuery()) {
                $f->add(new Cursor(Cursor::LISTING, 'https://www.amazon.com/dp/' . md5($c->value), 'www.amazon.com', ['query' => $c->value], Cursor::FROM_PLAN, $c->id()));
            }
            $steps[] = $c->kind === Cursor::LISTING ? 'amazon page' : $c->value;
        }
        $this->assertSame(['iphone price', 'iphone buy online', 'iphone retailers', 'where to buy iphone', 'bestbuy.com: query=iphone'], array_slice($steps, 0, 5),
            'the plan\'s searches, then its own site search before the pages (as in the live pass)');
        $this->assertSame(['amazon page', 'amazon page'], array_slice($steps, 5, 2), 'then the pages they found (two a round on one host)');
        $this->assertSame(['etsy.com: query=iphone', 'traderjoes.com: query=iphone'], array_slice($steps, 7), 'the explored site searches last, one step each');
    }

    /**
     * A share of each round, given once the plan's own work of the round is done, never comes when the round lasts the
     * whole pass (the crawl tool's failure 2 in its live evaluation; the tool policy's exploring tools had the same blind
     * spot). Its share of the pass's steps due (ToolPolicy::due), an added tool's step runs after the round's new
     * searches, before the plan's other pages, and outside its share of the round; not due, it waits as before.
     */
    public function test_an_added_tool_whose_share_of_the_pass_s_steps_is_due_runs_before_the_plan_s_pages_and_beyond_its_round_share(): void
    {
        $f = self::frontier();
        // Due from the round's fifth step on (after the plan's four searches), as ToolPolicy::due says with a quarter of the steps.
        $steps = 0;
        $added = static function (Cursor $c, Frontier $f) use (&$steps): ?array {
            $root = $c;
            while ($root->parent !== null && ($up = $f->get($root->parent)) !== null) { $root = $up; }
            return $root->origin === Cursor::FROM_POLICY ? ['tool' => 'answer:chatgpt', 'share' => 1, 'ahead' => false, 'due' => $steps >= 4] : null;
        };
        $f->beginRound();
        $r = [];
        while (($s = $f->nextStep(2, static fn() => true, 4, null, $added)) !== null) {
            [$c] = $s;
            $c->pagesRead += 1;
            $f->stepped($c, 1);
            $steps++;
            if ($c->isQuery()) { $c->close(Cursor::EXHAUSTED); }
            if ($c->isQuery() && $c->origin === Cursor::FROM_PLAN && $c->parent === null) {
                $f->add(new Cursor(Cursor::LISTING, 'https://dir-' . md5($c->value) . '.test/list', 'dir-' . md5($c->value) . '.test', ['query' => $c->value], Cursor::FROM_PLAN, $c->id()));
            } elseif ($c->kind === Cursor::LISTING) { $c->close(Cursor::EXHAUSTED); }
            if (isset($c->params['answer_engine'])) {
                foreach (range(1, 3) as $i) { $f->add(new Cursor(Cursor::SERP_QUERY, "\"Firm $i\"", '', ['lead' => "Firm $i"], Cursor::FROM_POLICY, $c->id())); }
            }
            $r[] = $c->value;
        }
        $this->assertSame(['web a', 'web b', 'maps a', 'maps b', 'name some firms'], array_slice($r, 0, 5), 'the plan\'s searches first, then the due answer prompt, before the pages');
        $this->assertSame(3, count(array_filter($r, static fn(string $s): bool => str_starts_with($s, '"Firm'))), 'due, its name checks run beyond its round share of one step');
        $this->assertCount(4, array_filter($r, static fn(string $s): bool => str_starts_with($s, 'https://dir-')), 'and the plan\'s pages all run in the round');

        // Not due: as before, after the plan's whole round, one step (its round share).
        $f2 = self::frontier();
        $r2 = self::round($f2, static fn(Cursor $c, Frontier $f): ?array => ($sh = self::share(1, false)($c, $f)) === null ? null : $sh + ['due' => false]);
        $this->assertSame('name some firms', $r2[8]);
        $this->assertCount(9, $r2, 'its one step of the round, after the plan\'s searches and pages');
    }

    public function test_an_added_tool_that_earned_it_takes_turns_with_the_plan_s_searches_and_never_takes_their_slots(): void
    {
        $f = self::frontier();
        $r1 = self::round($f, self::share(20, true));
        $this->assertSame('name some firms', $r1[0], 'it earned it: it takes turns with the plan\'s searches from the round\'s first');
        foreach (['web a', 'web b', 'maps a', 'maps b'] as $q) { $this->assertContains($q, $r1, 'the plan\'s searches all run in the round: ' . $q); }
        $this->assertCount(6, array_filter($r1, static fn(string $s): bool => str_starts_with($s, '"Firm')), 'and its name checks, within its share');
    }
}
