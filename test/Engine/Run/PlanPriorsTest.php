<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Plan\PersonEdits;
use App\Lib\Engine\Run\PlanPriors;
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Frontier\Cursor;
use PHPUnit\Framework\TestCase;

final class PlanPriorsTest extends TestCase
{
    private static function q(string $words, array $params = []): Cursor
    {
        return Cursor::forInput(new DiscoveryInput('query', $words, $params));
    }

    public function test_a_maps_search_and_a_web_search_with_the_same_words_are_two_actions(): void
    {
        $p = new PlanPriors([['tool' => 'maps_search', 'query' => 'bakeries', 'pinned' => true], ['tool' => 'web_search', 'query' => 'bakeries']]);
        $this->assertTrue($p->pinned(self::q('bakeries', ['search_type' => 'maps'])));
        $this->assertFalse($p->pinned(self::q('bakeries')));
        $this->assertSame(1, $p->rank(self::q('bakeries')));
    }

    public function test_what_the_person_added_runs_first_and_is_pinned(): void
    {
        $body = ['v2' => ['actions' => [['tool' => 'web_search', 'query' => 'planned words']], 'person' => ['my own words', 'https://mine.test/list']]];
        $p = PlanPriors::fromPlanBody($body);
        $this->assertTrue($p->pinned(self::q('my own words')));
        $this->assertSame(-1, $p->rank(self::q('my own words')));
        $this->assertTrue($p->pinned(new Cursor(Cursor::SEED_URL, 'https://mine.test/list', 'mine.test')));
        $this->assertFalse($p->pinned(self::q('planned words')));
    }

    public function test_the_persons_edits_of_a_v2_plan_are_marked_theirs(): void
    {
        $before = ['queries' => ['planned words'], 'seeds' => [], 'v2' => ['actions' => []]];
        $after = PersonEdits::mark($before, ['queries' => ['planned words', 'My Own words'], 'seeds' => ['https://mine.test/'], 'v2' => ['actions' => []]], 'user');
        $this->assertSame(['My Own words', 'https://mine.test/'], $after['v2']['person']);
        $this->assertArrayNotHasKey('person', PersonEdits::mark($before, ['queries' => ['x'], 'v2' => []], 'self_check')['v2'], 'a self-check adds nothing of the person\'s');
        $this->assertArrayNotHasKey('v2', PersonEdits::mark(['queries' => []], ['queries' => ['x']], 'user'), 'a v1 plan is left as it is');
        $removed = PersonEdits::mark($after, ['queries' => ['planned words'], 'seeds' => [], 'v2' => $after['v2']], 'user');
        $this->assertSame([], $removed['v2']['person'], 'a source the person took out is no longer theirs to pin');
    }
}
