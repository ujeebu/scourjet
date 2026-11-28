<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\ActionModel;
use App\Lib\Engine\Run\PlanPriors;
use App\Lib\Engine\Run\Reconsider;
use App\Lib\Engine\Run\ChangeSort;
use App\Lib\Engine\Run\StepOutcome;
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Frontier\Frontier;
use PHPUnit\Framework\TestCase;

final class ReconsiderTest extends TestCase
{
    private Frontier $f;
    private ActionModel $m;

    protected function setUp(): void
    {
        $this->f = new Frontier();
        $this->m = new ActionModel(new PlanPriors());
        // A news family with four dry settled searches (left by its streak) and a maps family in French that kept rows.
        foreach (range(1, 4) as $i) { $this->ran(Cursor::forInput(new DiscoveryInput('query', 'news ' . $i, ['search_type' => 'news'])), 0); }
        $this->ran(Cursor::forInput(new DiscoveryInput('query', 'maps one', ['search_type' => 'maps', 'lang' => 'fr', 'location' => 'Lille'])), 12);
        $this->ran(Cursor::forInput(new DiscoveryInput('query', 'web one')), 0);
    }

    private function ran(Cursor $c, int $rows): void
    {
        $this->f->add($c);
        $c->pagesRead++;
        $c->close(Cursor::EXHAUSTED);
        $this->m->observe($c, $this->f, new StepOutcome(5.0, $rows, 1, 0, true, true));
    }

    public function test_a_reconsideration_asks_the_deciding_model_with_an_output_room_of_its_own(): void
    {
        $this->assertSame(['model' => 'claude-fable-5-2', 'temperature' => 0.0, 'max_tokens' => 1500], Reconsider::callOptions('claude-fable-5-2'));
        $this->assertSame(1500, \App\Lib\Engine\Thresholds::get('reconsider.max_output_tokens'));
    }

    public function test_more_searches_copy_an_approved_ones_tool_language_and_place(): void
    {
        $done = ChangeSort::apply($this->f, $this->m, [
            ['type' => 'more', 'family' => 'search:maps:fr', 'queries' => ['maps two', 'maps three'], 'why' => 'maps keeps rows'],
        ]);
        $this->assertSame(2, $done['added']);
        $new = array_values(array_filter($this->f->all(), static fn(Cursor $c): bool => $c->value === 'maps two'));
        $this->assertCount(1, $new);
        $this->assertSame(Cursor::MAPS_QUERY, $new[0]->kind);
        $this->assertSame(['search_type' => 'maps', 'lang' => 'fr', 'location' => 'Lille'], $new[0]->params);
        $this->assertSame(Cursor::FROM_EVALUATOR, $new[0]->origin, 'a later plan version never prunes it as the plan\'s');
    }

    public function test_a_family_is_left_only_when_code_shows_it_dead(): void
    {
        // web kept nothing but settled once: not dead yet, so leaving it is only a suggestion.
        $done = ChangeSort::apply($this->f, $this->m, [['type' => 'leave', 'family' => 'search:search', 'why' => 'no rows']]);
        $this->assertSame([], $done['applied']);
        $this->assertCount(1, $done['suggested']);
        $this->assertFalse($this->m->families()['search:search']->left());
    }

    public function test_anything_new_is_a_suggestion_never_applied(): void
    {
        $before = count($this->f->all());
        $done = ChangeSort::apply($this->f, $this->m, [
            ['type' => 'suggest', 'what' => 'add jobs searches in German', 'why' => 'x'],
            ['type' => 'more', 'family' => 'search:videos', 'queries' => ['a family the plan never had'], 'why' => 'x'],
        ]);
        $this->assertSame(0, $done['added']);
        $this->assertSame($before, count($this->f->all()));
        $this->assertSame(['add jobs searches in German', 'searches a family the plan never had'], $done['suggested'], 'nothing asked is dropped without a word');
    }

    public function test_a_named_family_is_never_left_by_code_and_the_ask_is_said(): void
    {
        $f = new Frontier();
        $news = [];
        foreach (range(1, 4) as $i) { $f->add($news[] = Cursor::forInput(new DiscoveryInput('query', 'n' . $i, ['search_type' => 'news']))); }
        $m = new ActionModel(new PlanPriors([['tool' => 'news_search', 'query' => 'n1', 'pinned' => true]]));
        $m->next($f, static fn(): bool => true);   // the model sees the named action, so its family is named
        foreach ($news as $c) {
            $c->pagesRead++;
            $c->close(Cursor::EXHAUSTED);
            $m->observe($c, $f, new StepOutcome(5.0, 0, 1, 0, true, true));
        }
        $done = ChangeSort::apply($f, $m, [['type' => 'leave', 'family' => 'search:news', 'why' => 'no rows']]);
        $this->assertSame([], $done['applied']);
        $this->assertSame(['stop news searches: no rows'], $done['suggested'], 'what the model asked is said, never dropped');
    }

    public function test_more_searches_are_capped(): void
    {
        $done = ChangeSort::apply($this->f, $this->m, [
            ['type' => 'more', 'family' => 'search:maps:fr', 'queries' => array_map(static fn(int $i): string => 'q' . $i, range(1, 20)), 'why' => 'x'],
        ]);
        $this->assertSame((int) \App\Lib\Engine\Thresholds::get('reconsider.max_more'), $done['added']);
        $this->assertCount(1, $done['suggested'], 'the searches past the cap are a suggestion, not dropped');
    }
}
