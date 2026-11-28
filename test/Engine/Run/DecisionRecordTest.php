<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\ActionModel;
use App\Lib\Engine\Run\PlanPriors;
use App\Lib\Engine\Run\StepOutcome;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Frontier\Frontier;
use PHPUnit\Framework\TestCase;

/**
 * The action model's choices, as the planning log records them (ActionModel::lastDecision): every runnable candidate,
 * recorded before the selection in the model's own order, the chosen one first at probability 1, the tier that decided;
 * and recording changes no choice and no family's numbers.
 */
final class DecisionRecordTest extends TestCase
{
    private static function query(string $q, array $params = []): Cursor
    {
        return Cursor::forInput(new \App\Lib\Harvester\Discovery\DiscoveryInput('query', $q, $params));
    }

    private static function page(string $url, ?Cursor $parent = null): Cursor
    {
        return new Cursor($parent === null ? Cursor::SEED_URL : Cursor::LISTING, $url, Cursor::hostOf($url), [], Cursor::FROM_PLAN, $parent?->id());
    }

    /** A frontier of several kinds of action, with pages found by a search. */
    private static function frontier(): Frontier
    {
        $f = new Frontier();
        $web = self::query('web words');
        foreach ([$web, self::query('maps words', ['search_type' => 'maps']), self::query('more web words', ['lang' => 'fr']),
            self::page('https://a.test/list'), self::page('https://a.test/list2'), self::page('https://b.test/list')] as $c) { $f->add($c); }
        $f->add(self::page('https://c.test/found', $web));
        $f->add(self::page('https://d.test/found', $web));
        return $f;
    }

    /** The model's picks, each step keeping $rows[$i] rows; and its trace. @return array{0: list<string>, 1: array, 2: list<?array>} */
    private static function picks(bool $record, array $rows): array
    {
        $f = self::frontier();
        $m = new ActionModel(new PlanPriors([['tool' => 'web_search', 'query' => 'more web words'], ['tool' => 'read_listing', 'url' => 'https://b.test/list']]));
        if ($record) { $m->recordDecisions(3); }
        $order = [];
        $decisions = [];
        foreach ($rows as $kept) {
            $next = $m->next($f, static fn(Cursor $c): bool => true);
            if ($next === null) { break; }
            [$c] = $next;
            $decisions[] = $m->lastDecision();
            $c->pagesRead++;
            $c->close(Cursor::EXHAUSTED);
            $m->observe($c, $f, new StepOutcome(4.0, $kept, 1, 0, true, true));
            $order[] = $c->value;
        }
        return [$order, $m->trace(), $decisions];
    }

    public function test_recording_changes_no_choice_and_no_number(): void
    {
        $rows = [0, 3, 0, 5, 1, 0, 2];
        [$plain, $plainTrace, $none] = self::picks(false, $rows);
        [$recorded, $recordedTrace, $decisions] = self::picks(true, $rows);
        $this->assertSame($plain, $recorded);
        $this->assertSame($plainTrace, $recordedTrace);
        $this->assertSame(array_fill(0, count($none), null), $none, 'nothing is kept when the log is off');
        $this->assertCount(count($recorded), array_filter($decisions));
    }

    public function test_each_decision_lists_the_candidates_in_the_models_order_the_chosen_first(): void
    {
        [$order, , $decisions] = self::picks(true, [0, 3, 0, 5, 1, 0, 2]);
        foreach ($decisions as $i => $d) {
            $this->assertNotNull($d);
            $chosen = $d['candidates'][0];
            $this->assertTrue($chosen['selected']);
            $this->assertSame(1.0, $chosen['selection_probability']);
            $this->assertSame($order[$i], $chosen['query'] ?? $chosen['url'], 'the chosen one is the action that ran');
            $this->assertLessThanOrEqual(3, count($d['candidates']), 'at most the cap');
            $this->assertGreaterThanOrEqual(count($d['candidates']), $d['total']);
            foreach (array_slice($d['candidates'], 1) as $other) {
                $this->assertFalse($other['selected']);
                $this->assertSame(0.0, $other['selection_probability']);
            }
            foreach ($d['candidates'] as $c) { $this->assertFalse($c['exploration']); }
        }
    }

    public function test_the_tier_that_decided_the_plans_rank_and_the_scores_are_said(): void
    {
        [$order, , $decisions] = self::picks(true, [0, 3, 0, 5, 1, 0, 2, 4, 0]);
        $first = $decisions[0];
        $this->assertSame(['more web words', 'untried_tool', 0], [$order[0], $first['decided_by'], $first['candidates'][0]['rank']],
            'the cold start runs the plan\'s first action first');
        $this->assertSame(1, $first['candidates'][1]['rank'], 'the plan\'s second');
        $this->assertNull($first['candidates'][2]['rank'], 'an action the plan does not rank');
        $tiers = array_column($decisions, 'decided_by');
        $this->assertContains('untried_family', $tiers);
        $this->assertContains('score', $tiers, 'a host read once is weighed by its expected rate');
        foreach ($decisions as $d) {
            foreach ($d['candidates'] as $c) {
                $this->assertIsFloat($c['score']);
                $this->assertIsFloat($c['prior_score']);
                $this->assertSame(['rows', 'value', 'cost', 'pages', 'steps', 'settled', 'dry_streak'], array_keys($c['evidence']));
            }
        }
        $this->assertSame(7 + 1, $decisions[0]['total'], 'every runnable candidate is counted, the cap aside');
    }
}
