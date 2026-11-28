<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\ActionLoop;
use App\Lib\Engine\Run\ActionModel;
use App\Lib\Engine\Run\ChangeSort;
use App\Lib\Engine\Run\PlanPriors;
use App\Lib\Engine\Run\Reconsider;
use App\Lib\Engine\Run\Reconsideration;
use App\Lib\Engine\Run\StepOutcome;
use App\Lib\Engine\Run\StopRules;
use App\Lib\Engine\Run\Suggestion;
use App\Lib\Engine\Run\SuggestionBox;
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Steering\SteeringProfile;
use PHPUnit\Framework\TestCase;

/**
 * A reconsideration's suggestions as cards (reconsider_cards): typed by code with their expected effect, kept in a box for
 * the person, never applied unasked; the ones accepted are applied at the start of the next round, by code. Without a box,
 * the prompt, the schema and the Log lines are as before.
 */
final class ReconsiderCardsTest extends TestCase
{
    public function test_code_types_each_suggestion_with_its_expected_effect_and_keeps_the_log_words(): void
    {
        $f = new Frontier();
        $m = new ActionModel(new PlanPriors());
        // A maps family in French that kept 12 rows from 2 searches for 40 credits, and a web family that kept none once.
        foreach (['maps one', 'maps two'] as $q) {
            $c = Cursor::forInput(new DiscoveryInput('query', $q, ['search_type' => 'maps', 'lang' => 'fr', 'location' => 'Lille']));
            $f->add($c);
            $c->pagesRead++;
            $c->close(Cursor::EXHAUSTED);
            $m->observe($c, $f, new StepOutcome(20.0, 6, 1, 0, true, true));
        }
        $web = Cursor::forInput(new DiscoveryInput('query', 'web one'));
        $f->add($web);
        $web->pagesRead++;
        $web->close(Cursor::EXHAUSTED);
        $m->observe($web, $f, new StepOutcome(30.0, 0, 1, 0, true, true));

        $max = (int) \App\Lib\Engine\Thresholds::get('reconsider.max_more');
        $done = ChangeSort::apply($f, $m, [
            ['type' => 'more', 'family' => 'search:maps:fr', 'queries' => array_map(static fn(int $i): string => 'maps q' . $i, range(1, $max + 2)), 'why' => 'maps keeps rows'],
            ['type' => 'leave', 'family' => 'search:search', 'why' => 'web keeps nothing'],
            ['type' => 'suggest', 'what' => 'jobs searches in German', 'queries' => ['zahnarzt stellen'], 'search_type' => 'jobs', 'language' => 'de', 'why' => 'clinics hire'],
            ['type' => 'suggest', 'what' => 'read the dental board list', 'url' => 'https://board.example/members', 'why' => 'it lists every practice'],
            ['type' => 'suggest', 'what' => 'add an opening hours column', 'why' => 'the pages show them'],
        ]);
        $this->assertSame([
            'more maps searches in fr: maps q' . ($max + 1) . '; maps q' . ($max + 2),
            'stop search searches: web keeps nothing',
            'jobs searches in German',
            'read the dental board list',
            'add an opening hours column',
        ], $done['suggested'], 'the Log says what it said before');
        $s = array_map(static fn(Suggestion $x): array => $x->toArray(), $done['suggestions']);
        $this->assertCount(5, $s);
        $this->assertSame(['searches', 'leave', 'searches', 'site', 'note'], array_column($s, 'kind'));
        $this->assertSame("Also search Maps in French: maps q" . ($max + 1) . ", maps q" . ($max + 2), $s[0]['label']);
        $this->assertSame('search:maps:fr', $s[0]['family']);
        $this->assertSame('About 12 more rows for about 40 credits, at its searches\' rate so far.', $s[0]['effect'], '6 rows and 20 credits a search, times 2');
        $this->assertSame('Stop web searches', $s[1]['label']);
        $this->assertSame('Saves the credits of its next steps. So far it kept 0 rows for 30 credits.', $s[1]['effect']);
        $this->assertSame(['jobs', 'de'], [$s[2]['search_type'], $s[2]['lang']]);
        $this->assertSame("Also search Jobs in German: zahnarzt stellen", $s[2]['label']);
        $this->assertSame('Not tried in this run: about 23 credits for 1 search.', $s[2]['effect'], 'the run\'s 70 credits over its 3 searches');
        $this->assertSame(["Read board.example's pages", 'https://board.example/members'], [$s[3]['label'], $s[3]['url']]);
        $this->assertSame(['add an opening hours column', ''], [$s[4]['label'], $s[4]['effect']]);
        $this->assertNotSame($s[0]['id'], $s[2]['id']);
        $this->assertSame($done['suggestions'][0]->id(), Suggestion::searches(['maps q' . ($max + 1), 'maps q' . ($max + 2)], 'another reason', 'another effect', 'search:maps:fr')->id(),
            'the same change suggested twice, for another reason, is one suggestion');
    }

    public function test_with_a_box_the_suggestions_wait_as_cards_and_the_prompt_asks_for_their_typed_parts(): void
    {
        $rig = LoopRig::make([], []);
        $box = new MemoryBox();
        $llm = (new FakeLlm())->pushExtract(['changes' => [
            ['type' => 'suggest', 'what' => 'maps searches', 'queries' => ['dentist anfa'], 'search_type' => 'maps', 'why' => 'practices are on maps'],
        ]]);
        $r = $this->reconsider($llm, $box);
        $this->assertSame(0, $r->between($rig->parts(), new ActionModel(new PlanPriors()), Reconsideration::NOTHING_LEFT));
        $this->assertCount(1, $box->stored, 'kept for the person');
        $this->assertSame([], $rig->frontier->all(), 'never applied unasked');
        $this->assertContains("Suggested for your answer: Also search Maps: dentist anfa", $rig->notices);
        $this->assertStringContainsString('A suggestion is shown to the person, who may accept it', $llm->lastSystemMessage());
        $this->assertArrayHasKey('search_type', $llm->calls[0]['schema']['properties']['changes']['items']['properties']);

        // Suggested again: one card still, and no new line in the Log.
        $llm->pushExtract(['changes' => [['type' => 'suggest', 'what' => 'maps searches', 'queries' => ['dentist anfa'], 'search_type' => 'maps', 'why' => 'again']]]);
        $before = count($rig->notices);
        $r->between($rig->parts(), new ActionModel(new PlanPriors()), Reconsideration::NOTHING_LEFT);
        $this->assertCount(1, $box->stored);
        $this->assertSame([], array_values(array_filter(array_slice($rig->notices, $before), static fn(string $n): bool => str_starts_with($n, 'Suggested'))));
    }

    public function test_without_a_box_the_prompt_the_schema_and_the_log_are_as_before(): void
    {
        $rig = LoopRig::make([], []);
        $llm = (new FakeLlm())->pushExtract(['changes' => [['type' => 'suggest', 'what' => 'maps searches', 'why' => 'x']]]);
        $this->reconsider($llm, null)->between($rig->parts(), new ActionModel(new PlanPriors()), Reconsideration::NOTHING_LEFT);
        $this->assertStringNotContainsString('A suggestion is shown to the person', $llm->lastSystemMessage());
        $this->assertSame(['type', 'family', 'queries', 'what', 'why'], array_keys($llm->calls[0]['schema']['properties']['changes']['items']['properties']));
        $this->assertContains('Suggested, not applied: maps searches', $rig->notices);
        $this->assertSame(Reconsider::promptVersion(false), Reconsider::promptVersion(), 'the switch is off as committed');
        $this->assertNotSame(Reconsider::promptVersion(false), Reconsider::promptVersion(true));
        $this->assertSame(0, $this->reconsider(new FakeLlm(), null)->beforeRound($rig->parts(), new ActionModel(new PlanPriors()), 1), 'no box: nothing to take');
    }

    public function test_an_accepted_suggestion_is_applied_by_code_at_the_start_of_the_next_round(): void
    {
        $rig = LoopRig::make([], []);
        $rig->frontier->add(Cursor::forInput(new DiscoveryInput('query', 'news one', ['search_type' => 'news']), [], Cursor::FROM_PLAN));
        $named = new ActionModel(new PlanPriors([['tool' => 'news_search', 'query' => 'news one', 'pinned' => true]]));
        $named->next($rig->frontier, static fn(): bool => true);   // the model sees the named search: its family is the person's
        $box = new MemoryBox();
        $box->accepted = [
            Suggestion::searches(['dentist anfa'], 'x', '', null, 'maps', 'fr', 'Casablanca')->toArray(),
            Suggestion::site('https://board.example/members', 'x', '')->toArray(),
            Suggestion::leave('search:news', 'news searches', 'x', '')->toArray(),
        ];
        $r = $this->reconsider(new FakeLlm(), $box);
        $this->assertSame(2, $r->beforeRound($rig->parts(), $named, 3));
        $this->assertSame([3], $box->takenIn);
        $maps = array_values(array_filter($rig->frontier->all(), static fn(Cursor $c): bool => $c->value === 'dentist anfa'))[0];
        $this->assertSame([Cursor::MAPS_QUERY, ['search_type' => 'maps', 'lang' => 'fr', 'location' => 'Casablanca'], Cursor::FROM_EVALUATOR], [$maps->kind, $maps->params, $maps->origin]);
        $this->assertNotNull($rig->frontier->get(Cursor::idFor(Cursor::SEED_URL, 'https://board.example/members')));
        $this->assertTrue($named->families()['search:news']->left(), 'the person may stop a family they named');
        // The card's place is said too (the iPhone re-canary's line named its language, not its United Kingdom).
        $this->assertContains("Applied the change you accepted: Also search Maps in French: dentist anfa (in Casablanca)", $rig->notices);
        $this->assertContains('Applied the change you accepted: Stop news searches', $rig->notices);
        $this->assertSame(0, $r->beforeRound($rig->parts(), $named, 4), 'taken once');
    }

    /**
     * The iPhone re-canary's second run (2026-11-24): its reconsideration suggested again the searches of the card the person
     * had accepted, which that run had just added (one ran, the cap stopped the others). A suggestion never holds a search
     * the run holds already, in the same search type, language and place; one left with none is no card.
     */
    public function test_a_suggestion_never_repeats_the_searches_an_accepted_card_just_added(): void
    {
        $f = new Frontier();
        $m = new ActionModel(new PlanPriors());
        $accepted = Suggestion::searches(['iPhone 17 Pro 256GB price Currys', 'iPhone 17 Pro 256GB price Argos'], 'x', '', null, 'search', 'en', 'United Kingdom')->toArray();
        $this->assertSame(2, Reconsider::applyAccepted($f, $m, $accepted));
        $done = ChangeSort::apply($f, $m, [
            ['type' => 'searches', 'queries' => ['iPhone 17 Pro 256GB price Currys', 'iPhone 17 Pro 256GB SIM free price Argos'], 'search_type' => 'web',
                'language' => 'en', 'place' => 'United Kingdom', 'what' => 'UK retailers', 'why' => 'thin UK coverage'],
            ['type' => 'searches', 'queries' => ['iPhone 17 Pro 256GB price Argos'], 'search_type' => 'web', 'language' => 'en', 'place' => 'United Kingdom',
                'what' => 'Argos', 'why' => 'x'],
            ['type' => 'searches', 'queries' => ['iPhone 17 Pro 256GB price Currys'], 'search_type' => 'web', 'language' => 'en', 'place' => 'Ireland',
                'what' => 'Currys in Ireland', 'why' => 'another place'],
        ]);
        $cards = array_map(static fn(Suggestion $s): array => $s->toArray(), $done['suggestions']);
        $this->assertSame([['iPhone 17 Pro 256GB SIM free price Argos'], ['iPhone 17 Pro 256GB price Currys']], array_column($cards, 'queries'),
            'the search the run holds is left out; one left with none is no card; the same words in another place are another search');
        $this->assertSame(['United Kingdom', 'Ireland'], array_column($cards, 'place'));
    }

    public function test_the_loop_takes_what_was_accepted_before_its_first_round_and_runs_it(): void
    {
        $rig = LoopRig::make(['dentists casablanca' => ['https://a.example/list'], 'dentist maarif' => ['https://b.example/list']], [
            'https://a.example/list' => [['name' => 'Dr A', 'phone' => '0522000001']],
            'https://b.example/list' => [['name' => 'Dr B', 'phone' => '0522000002']],
        ]);
        $rig->frontier->add(Cursor::forInput(new DiscoveryInput('query', 'dentists casablanca'), [], Cursor::FROM_PLAN));
        $box = new MemoryBox();
        $box->accepted = [Suggestion::searches(['dentist maarif'], 'x', '')->toArray()];
        $loop = new ActionLoop(new ActionModel(new PlanPriors()), new StopRules(), $this->reconsider(new FakeLlm(), $box));
        $loop->run($rig->parts());
        $this->assertSame(1, $box->takenIn[0], 'taken by the first round');
        $this->assertContains('https://b.example/list', $rig->read, 'the accepted search ran in this run');
        $this->assertSame(['Dr A', 'Dr B'], array_values(array_map(static fn($r): string => (string) $r->fields['name'], $rig->rows->rows)));
    }

    /**
     * The iPhone canary's reconsideration of 2026-11-24 (planning log, run 28a48605c9f39ad8): what each family had cost and
     * kept when it was asked. $amazonCost: page:amazon.com's cost (83 live; a replay that asked one more call saw more).
     */
    private static function iphoneRun(float $amazonCost = 83.0): array
    {
        $f = new Frontier();
        $m = new ActionModel(new PlanPriors());
        $web = Cursor::forInput(new DiscoveryInput('query', 'iPhone 17 Pro 256GB price US UK retailers'), [], Cursor::FROM_PLAN);
        $f->add($web);
        $web->pagesRead++;
        $web->close(Cursor::EXHAUSTED);
        $m->observe($web, $f, new StepOutcome(5.0, 0, 1, 1, true, true));
        $amazon = Cursor::forInput(new DiscoveryInput('url', 'https://www.amazon.com/s?k=iphone+17+pro'), [], Cursor::FROM_PLAN);
        $f->add($amazon);
        foreach (range(1, 10) as $i) {
            // Its 5 rows over its 10 steps, each filling half the wanted columns.
            $m->observe($amazon, $f, new StepOutcome($amazonCost / 10, $i % 2, 1, 0, $i === 1, true, $i % 2 * 0.5));
        }
        return [$f, $m];
    }

    /** The answers the canary's reconsiderations gave, in the typed form the prompt with cards asks for. */
    private const IPHONE_ANSWER = ['changes' => [
        ['type' => 'leave', 'family' => 'page:amazon.com', 'why' => '10 steps and 83 credits kept only 5 rows, many of them renewed or odd-priced listings, so it has stopped adding useful rows.'],
        ['type' => 'searches', 'what' => 'Add searches for UK retailers such as Currys, Argos and AO.', 'queries' => ['iPhone 17 Pro 256GB Currys', 'iPhone 17 Pro 256GB Argos', 'iPhone 17 Pro 256GB AO'],
            'search_type' => 'web', 'language' => 'en', 'place' => 'United Kingdom', 'why' => "No UK retailer rows have been kept yet, so the request's UK half is unmet."],
        ['type' => 'site', 'what' => "Read Currys' iPhone page", 'url' => 'https://www.currys.co.uk/phones-broadband-and-sat-nav/mobile-phones-and-accessories/mobile-phones/apple', 'why' => 'It lists the UK prices.'],
        ['type' => 'note', 'what' => 'Require the product link and drop pre-owned or implausibly cheap listings (under about 500 USD).',
            'why' => 'Walmart rows include accessories and cheap, implausible prices, and no product links or UK rows exist yet.'],
    ]];

    public function test_the_canarys_suggestions_come_back_typed_so_that_each_can_be_accepted(): void
    {
        [$f, $m] = self::iphoneRun();
        $done = ChangeSort::apply($f, $m, self::IPHONE_ANSWER['changes']);
        $s = array_map(static fn(Suggestion $x): array => $x->toArray(), $done['suggestions']);
        $this->assertSame([Suggestion::LEAVE, Suggestion::SEARCHES, Suggestion::SITE, Suggestion::NOTE], array_column($s, 'kind'), 'a note only for what is none of the others');
        $this->assertSame(['search', 'en', 'United Kingdom'], [$s[1]['search_type'], $s[1]['lang'], $s[1]['place']]);
        $this->assertSame('Also search the web in English: iPhone 17 Pro 256GB Currys, iPhone 17 Pro 256GB Argos, iPhone 17 Pro 256GB AO', $s[1]['label']);
        $this->assertSame("Read currys.co.uk's pages", $s[2]['label']);
        $this->assertSame([true, true, true, false], array_map(static fn(Suggestion $x): bool => $x->appliable(), $done['suggestions']));
        $this->assertSame(['stop amazon.com\'s pages: 10 steps and 83 credits kept only 5 rows, many of them renewed or odd-priced listings, so it has stopped adding useful rows.',
            'Add searches for UK retailers such as Currys, Argos and AO.', "Read Currys' iPhone page",
            'Require the product link and drop pre-owned or implausibly cheap listings (under about 500 USD).'], $done['suggested'], 'the Log says each as before');
        // Accepted, the typed searches run as typed.
        $search = Reconsider::applyAccepted($f, $m, $s[1]);
        $this->assertSame(3, $search);
        $added = array_values(array_filter($f->all(), static fn(Cursor $c): bool => $c->value === 'iPhone 17 Pro 256GB Currys'))[0];
        $this->assertSame(['lang' => 'en', 'location' => 'United Kingdom'], $added->params);
    }

    public function test_with_cards_the_prompt_asks_for_typed_suggestions_and_without_them_it_is_as_before(): void
    {
        $rig = LoopRig::make([], []);
        [, $m] = self::iphoneRun();
        $llm = (new FakeLlm())->pushExtract(self::IPHONE_ANSWER);
        $this->reconsider($llm, new MemoryBox())->between($rig->parts(), $m, Reconsideration::NOTHING_LEFT);
        $system = $llm->lastSystemMessage();
        foreach (['- searches:', '- site:', '- note: only what is none of these'] as $kind) { $this->assertStringContainsString($kind, $system); }
        $this->assertStringNotContainsString('- suggest:', $system);
        $this->assertSame(['leave', 'more', 'searches', 'site', 'note'], $llm->calls[0]['schema']['properties']['changes']['items']['properties']['type']['enum']);
        // Without cards the system prompt and the schema are as before; the figures it is given are rounded since 2026-11-24
        // (the re-canaries' exact replays missed it), so its version moved from 54fbaf62191a.
        $this->assertSame('ff614298b7fa', Reconsider::promptVersion(false));
    }

    public function test_the_prompts_figures_hold_when_a_replay_spends_a_few_credits_more_with_cards_or_without(): void
    {
        // The canary's own replay asked one more link resolution than the live run: page:amazon.com cost a few credits more
        // when the reconsideration was asked, and its exact replay missed the call. Without cards (the switch as committed) the
        // conferences re-canary's replay metered 10 credits less (290 of 300) and missed it the same way: rounded too since.
        $prompt = function (float $cost, ?SuggestionBox $box): string {
            $rig = LoopRig::make([], []);
            [, $m] = self::iphoneRun($cost);
            $llm = (new FakeLlm())->pushExtract(['changes' => []]);
            $this->reconsider($llm, $box)->between($rig->parts(), $m, Reconsideration::NOTHING_LEFT);
            return (string) $llm->calls[0]['messages'][1]['content'];
        };
        $live = $prompt(83.0, new MemoryBox());
        $this->assertSame($live, $prompt(88.0, new MemoryBox()), 'the same prompt: the replay answers it');
        $this->assertStringContainsString('- page:amazon.com: 10 steps, 10 pages, about 100 credits, 5 rows kept filling 50% of the wanted columns', $live,
            'what each family read, cost (rounded) and kept');
        $off = $prompt(83.0, null);
        $this->assertSame($off, $prompt(88.0, null), 'without cards too: the replay answers it');
        $this->assertSame($off, $prompt(73.0, null), 'and with 10 credits less');
        $this->assertSame($live, $off, 'the same figures with cards or without (only the system prompt and the schema differ)');
        $this->assertStringContainsString("FAMILIES SO FAR (credits rounded, AI included at the person's price):", $off);
    }

    private function reconsider(FakeLlm $llm, ?SuggestionBox $box): Reconsider
    {
        return new Reconsider($llm, 'claude-fable-5-2', ['queries' => ['dentists casablanca']], 'Dentists in Casablanca', static fn(): SteeringProfile => SteeringProfile::empty(),
            static fn(): array => [], 5.0, 1000, null, null, $box);
    }
}

/** A suggestion box in memory: what was stored, and the accepted ones a round takes. */
final class MemoryBox implements SuggestionBox
{
    /** @var array<string, array<string, mixed>> */
    public array $stored = [];
    /** @var list<array<string, mixed>> */
    public array $accepted = [];
    /** @var list<int> the rounds that took some */
    public array $takenIn = [];

    public function propose(array $suggestions): array
    {
        $added = [];
        foreach ($suggestions as $s) {
            $a = $s->toArray();
            if (isset($this->stored[$a['id']])) { continue; }
            $this->stored[$a['id']] = $a;
            $added[] = $a;
        }
        return $added;
    }

    public function takeAccepted(int $round): array
    {
        $out = $this->accepted;
        $this->accepted = [];
        if ($out !== []) { $this->takenIn[] = $round; }
        return $out;
    }
}
