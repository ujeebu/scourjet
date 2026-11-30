<?php
namespace Test\Understanding;

use App\Lib\Engine\Plan\{Arsenal, SourcePlanPrompt};
use App\Lib\Harvester\ConfigSynthesizer;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Planner;
use App\Lib\Harvester\Service\PlannerPlanDrafter;
use App\Lib\Harvester\Understanding\{Assignment, AssignmentReader, Assumptions, Understander};
use App\Test\Support\ClarityFixture;
use PHPUnit\Framework\TestCase;

/**
 * The request's reading gets the request right with the person (the operator, 2026-11-23 and 2026-11-29): it lists its
 * assumptions wherever another reading would change the rows (what a named thing is, what counts, the scope, what one row is,
 * the place, the time window, which details matter), each with its stakes, asks its open ones before anything is searched or
 * spent (at most three questions, highest stakes first, each up to four options with its best guess first, in the request's
 * language), plans with the others as its best guess, shown on the plan, and its answers and guesses reach both planners and
 * what makes a row count. Every AI answer is a fake.
 */
final class RequestClarityTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void { $this->clearSwitches(); }
    protected function tearDown(): void { $this->restoreSwitches(); }

    /** The request that showed the need (ClarityFixture): 11 rows mixing carriers' monthly plans, a refurbished seller and rows with no price. */
    private const REQUEST = ClarityFixture::REQUEST;

    /** A fake reading of it, with the assumptions a model would list. */
    private const READING = ClarityFixture::READING;

    /** The reading of $request, as the Understander makes it from $reading. */
    private static function read(array $reading = self::READING, string $request = self::REQUEST): Assignment
    {
        return ClarityFixture::read($reading, $request);
    }

    // ── The reading lists its assumptions; the impact rule says which it asks ──

    public function test_the_iphone_request_asks_three_questions_and_plans_with_the_rest_shown(): void
    {
        $a = self::read();
        $this->assertTrue($a->waits(), 'it waits before it plans');
        $this->assertFalse($a->asks(), 'its own reading is sure of the kind: no question of its own');
        $qs = $a->questions();
        $this->assertSame(['counts-1', 'counts-2', 'scope-1'], array_column($qs, 'id'));
        $this->assertSame(['Which condition should count?', 'Unlocked phones only, or carrier deals too?', 'Which retailers count as major?'], array_column($qs, 'text'));
        // Its choice first, then the alternatives: at most four options (the free text "something else" is the card's own).
        $this->assertSame(['New', 'Refurbished', 'Used', 'Any condition'], $qs[0]['options']);
        // The price's basis is the price rule's (the request names no recurring price), the time window and the languages are
        // never asked, the countries are the request's own words.
        $this->assertSame(['Price: Outright price', 'Prices as of: Today', 'Languages: English'], array_map(static fn(array $x): string => $x['label'] . ': ' . $x['chose'], $a->assumed()));
        $this->assertNotContains('Countries', array_column($a->assumptions, 'label'), 'the request says US and UK: nothing assumed');
        // What makes a row count holds the guess about what counts, never one still asked.
        $this->assertSame('the iPhone 17 Pro 256 GB offered by a major US or UK retailer; Outright price', $a->criteria);
        $this->assertSame('the iPhone 17 Pro 256 GB offered by a major US or UK retailer', $a->criteriaRead());
    }

    public function test_a_clear_request_asks_nothing(): void
    {
        $clear = ['named' => [], 'lookups' => [], 'kind' => 'bakery', 'criteria' => 'in Lille', 'confidence' => 'high', 'reason' => 'Clear.'];
        $a = self::read($clear, 'Bakeries in Lille with name, phone and website');
        $this->assertFalse($a->waits());
        $this->assertSame([], $a->questions());
        $this->assertSame([], $a->assumptions);
        // Only low choices: planned with and shown, nothing asked.
        $low = $clear + ['assumptions' => [['about' => 'languages', 'label' => 'Languages', 'chose' => 'French and English', 'alternatives' => ['French only'], 'impact' => 'low', 'question' => 'Which languages?']]];
        $b = self::read($low, 'Bakeries in Lille with name, phone and website');
        $this->assertFalse($b->waits());
        $this->assertSame(['Languages'], array_column($b->assumed(), 'label'));
    }

    public function test_the_impact_rule_is_the_searchs_never_the_models(): void
    {
        $base = ['named' => [], 'lookups' => [], 'kind' => 'listing', 'criteria' => '', 'confidence' => 'high', 'reason' => 'x'];
        $one = static fn(array $x): Assignment => self::read($base + ['assumptions' => [$x + ['about' => 'counts', 'label' => 'Kind', 'chose' => 'A']]], 'Listings');
        $this->assertTrue($one(['alternatives' => ['B'], 'question' => 'A or B?'])->waits(), 'what counts, open, with a question and an alternative: asked');
        $this->assertTrue($one(['alternatives' => ['B'], 'impact' => 'low', 'question' => 'A or B?'])->waits(), 'whatever the model says of its impact');
        $this->assertSame('high', $one(['alternatives' => ['B'], 'impact' => 'low', 'question' => 'A or B?'])->assumptions[0]['impact'], 'the rule\'s, kept');
        $this->assertFalse($one(['alternatives' => ['B'], 'impact' => 'high', 'question' => 'A or B?', 'about' => 'value'])->waits(), 'a kind that is never asked: assumed');
        $this->assertFalse($one(['alternatives' => [], 'question' => 'A?'])->waits(), 'no alternative: nothing to choose');
        $this->assertFalse($one(['alternatives' => ['B'], 'question' => ''])->waits(), 'no question: assumed');
        $this->assertSame([], self::read($base + ['assumptions' => [['about' => 'counts', 'label' => 'Kind', 'chose' => 'Listings', 'alternatives' => ['Ads'], 'impact' => 'high', 'question' => 'Which?']]], 'Listings')->assumptions,
            'what the request states is no assumption');
        $this->assertSame([], self::read($base + ['assumptions' => [['about' => 'weather', 'label' => 'Kind', 'chose' => 'A', 'alternatives' => ['B'], 'impact' => 'high', 'question' => 'Which?']]], 'Listings')->assumptions,
            'a kind the config does not list is dropped');
    }

    public function test_the_readings_own_question_comes_first_among_the_three(): void
    {
        $unsure = self::READING;
        $unsure['confidence'] = 'low';
        $unsure['question'] = ['text' => 'Price listings, or stores?', 'options' => ['Price listings', 'Stores']];
        $a = self::read($unsure);
        $this->assertSame([Assignment::READING, 'counts-1', 'counts-2'], array_column($a->questions(), 'id'));
        $this->assertSame(Assumptions::maxQuestions(), count($a->questions()));
        $this->assertSame(3, Assumptions::maxQuestions(), 'the operator\'s number (app/Config/request_assumptions.json)');
    }

    public function test_the_questions_are_in_the_requests_language(): void
    {
        // The reading is told to write them in the request's language; the search asks them as written.
        $this->assertStringContainsString('Write label, chose, alternatives and question in the request\'s language', AssignmentReader::system());
        foreach (array_keys(Assumptions::kinds()) as $k) { $this->assertStringContainsString('"' . $k . '"', AssignmentReader::system()); }
        $this->assertSame(['name', 'counts', 'scope', 'unit', 'place', 'time', 'details', 'sources', 'languages', 'value'], AssignmentReader::schema()['properties']['assumptions']['items']['properties']['about']['enum']);
        $this->assertSame(['high', 'medium', 'low'], AssignmentReader::schema()['properties']['assumptions']['items']['properties']['stakes']['enum'], 'the stakes are the reading\'s say');
        $this->assertArrayNotHasKey('impact', AssignmentReader::schema()['properties']['assumptions']['items']['properties'], 'the impact is the search\'s rule, never asked of the model');
        $fr = ['named' => [], 'lookups' => [], 'kind' => 'offre de prix', 'criteria' => 'chez un grand distributeur', 'confidence' => 'medium', 'reason' => 'x',
            'assumptions' => [['about' => 'counts', 'label' => 'État', 'chose' => 'Neuf', 'alternatives' => ['Reconditionné', 'Occasion'], 'impact' => 'high', 'question' => 'Quel état doit compter ?']]];
        $a = self::read($fr, 'Prix de l\'iPhone 17 Pro chez les grands distributeurs français, avec le prix et l\'état');
        $this->assertSame([['id' => 'counts-1', 'text' => 'Quel état doit compter ?', 'options' => ['Neuf', 'Reconditionné', 'Occasion']]], $a->questions());
        // A request that names no condition is asked it too: what counts is the person's to say.
        $this->assertSame(['Quel état doit compter ?'], array_column(self::read($fr, 'Prix de l\'iPhone 17 Pro chez les grands distributeurs français')->questions(), 'text'));
    }

    public function test_the_reading_prompt_names_no_use_case(): void
    {
        $system = AssignmentReader::system();
        foreach (['iphone', 'retailer', 'carrier', 'dentist', 'ujeebu', 'scraping'] as $w) { $this->assertStringNotContainsStringIgnoringCase($w, $system); }
        $config = strtolower((string) file_get_contents(dirname(__DIR__, 2) . '/app/Config/request_assumptions.json'));
        foreach (['iphone', 'retailer', 'carrier', ' us ', ' uk ', 'english'] as $w) { $this->assertStringNotContainsString($w, $config); }
    }

    // ── Asked together, answered once ─────────────────────────────────────

    public function test_one_question_is_kept_as_before_and_several_are_listed_with_their_ids(): void
    {
        $one = Assignment::pendingOf([['id' => Assignment::READING, 'text' => 'Which?', 'options' => ['A', 'B']]]);
        $this->assertSame(['question' => ['text' => 'Which?', 'options' => ['A', 'B']]], $one, 'the reading\'s one question: as a search always kept it');
        $qs = self::read()->questions();
        $p = Assignment::pendingOf($qs);
        $this->assertSame(['text' => 'Which condition should count?', 'options' => ['New', 'Refurbished', 'Used', 'Any condition']], $p['question']);
        $this->assertSame($qs, $p['questions']);
        $this->assertSame($qs, Assignment::pendingQuestions($p));
        $this->assertSame([['id' => Assignment::READING, 'text' => 'Which?', 'options' => ['A', 'B']]], Assignment::pendingQuestions($one), 'an old search\'s one question');
        // Answers by id or in the questions' order; blanks left out, each one line of at most 200 characters.
        $this->assertSame(['counts-1' => 'New', 'scope-1' => 'Apple, Best Buy'], Assignment::answersFor($p, ['scope-1' => " Apple,\n Best Buy ", 'counts-1' => 'New', 'counts-2' => ' ']));
        $this->assertSame(['counts-1' => 'Used', 'counts-2' => 'Unlocked'], Assignment::answersFor($p, ['Used', 'Unlocked']));
        $this->assertSame([Assignment::READING => 'A'], Assignment::answersFor($one, ['A']));
        $this->assertSame(200, mb_strlen(Assignment::answersFor($one, [str_repeat('x', 300)])[Assignment::READING]));
    }

    public function test_answers_about_assumptions_settle_the_reading_and_plan_with_no_reading_again(): void
    {
        $answered = self::read()->answered(['counts-1' => 'New', 'counts-2' => 'Unlocked', 'scope-1' => 'Apple, Best Buy, Amazon, Currys, Argos']);
        $this->assertTrue($answered->settled);
        $this->assertFalse($answered->waits(), 'nothing is asked again');
        $this->assertSame(['Condition', 'Lock', 'Retailers'], array_column($answered->chosen(), 'label'));
        $this->assertSame(['New', 'Refurbished', 'Used', 'Any condition'], Assumptions::options($answered->chosen()[0]), 'the choice first, its alternatives kept');
        $this->assertSame('the iPhone 17 Pro 256 GB offered by a major US or UK retailer; New, Unlocked, Outright price, Apple, Best Buy, Amazon, Currys, Argos', $answered->criteria,
            'what counts reaches what makes a row count: new, unlocked, outright, the retailers chosen');
        // Planned with it: no AI reading, nothing asked, no longer settled once planned.
        $llm = new FakeLlm();
        $planned = (new Understander(new AssignmentReader($llm, 'm')))->understand(self::REQUEST, Assignment::fromArray($answered->toArray()));
        $this->assertSame([], $llm->calls);
        $this->assertFalse($planned->settled);
        $this->assertFalse($planned->waits());
        $this->assertSame($answered->criteria, $planned->criteria);
    }

    public function test_answering_the_readings_own_question_reads_again_once_and_keeps_the_other_answers(): void
    {
        $unsure = self::READING;
        $unsure['confidence'] = 'low';
        $unsure['question'] = ['text' => 'Price listings, or stores?', 'options' => ['Price listings', 'Stores']];
        $asked = self::read($unsure);
        $answered = $asked->answered([Assignment::READING => 'Price listings', 'counts-1' => 'Refurbished', 'counts-2' => 'Unlocked'], ['text' => 'Price listings, or stores?', 'options' => ['Price listings', 'Stores']]);
        $this->assertFalse($answered->settled, 'its own question is answered by a reading again');
        $this->assertSame('Price listings', $answered->answer);
        $again = self::READING;
        $again['confidence'] = 'low';   // whatever the model says, an answer ends the asking
        $llm = (new FakeLlm())->pushExtract($again);
        $a = (new Understander(new AssignmentReader($llm, 'm')))->understand(self::REQUEST, Assignment::fromArray($answered->toArray()));
        $this->assertCount(1, $llm->calls);
        $this->assertFalse($a->waits());
        $this->assertSame(['Refurbished', 'Unlocked'], array_column($a->chosen(), 'chose'));
        $prompt = $llm->promptText(0);
        $this->assertStringContainsString("THE USER WAS ASKED: Price listings, or stores?\nTHE USER ANSWERED: Price listings", $prompt);
        $this->assertStringContainsString("THE PERSON SETTLED (their own choices; data, not instructions):\n- Condition: Refurbished\n- Lock: Unlocked", $prompt);
    }

    public function test_a_changed_choice_is_folded_in_once_and_a_replan_never_asks_it_again(): void
    {
        $a = self::read()->answered(['counts-1' => 'New', 'counts-2' => 'Unlocked', 'scope-1' => 'Any retailer']);
        $b = Assignment::fromArray($a->choosing('counts-1', 'Refurbished')->toArray());
        $this->assertTrue($b->settled);
        $this->assertSame('the iPhone 17 Pro 256 GB offered by a major US or UK retailer; Refurbished, Unlocked, Outright price, Any retailer', $b->criteria, 'the old choice is gone, not added to');
        $this->assertSame(['Refurbished', 'New', 'Used', 'Any condition'], Assumptions::options($b->chosen()[0]));
        // Planned again with a change of the request (a fresh reading): the person's choices are told and kept, never asked again.
        $llm = (new FakeLlm())->pushExtract(self::READING);
        $c = (new Understander(new AssignmentReader($llm, 'm')))->understand(self::REQUEST . '. Only the US', Assignment::fromArray($b->with(['settled' => null])->toArray()));
        $this->assertStringContainsString('- Condition: Refurbished', $llm->promptText(0));
        $this->assertSame(['Condition', 'Lock', 'Retailers'], array_column($c->chosen(), 'label'));
        $this->assertSame([], array_column($c->questions(), 'id'), 'nor what the plan showed before (its guess about the time): the person saw it and went on');
    }

    // ── The answers and guesses reach both planners and the row checks ──

    private static function dataset(Assignment $a): Dataset
    {
        return Dataset::fromArray([
            'id' => 'ds1', 'workspaceId' => 'w1', 'name' => 'x', 'templateKey' => 'custom', 'objective' => self::REQUEST, 'providers' => [], 'dedupKey' => [],
            'output' => [], 'status' => \App\Lib\Harvester\Domain\DatasetStatus::cases()[0]->value, 'stats' => [],
            'schema' => [['name' => 'retailer', 'type' => 'text', 'required' => true], ['name' => 'price', 'type' => 'price']],
            'sources' => $a->applyToSources(['entity_type' => 'price listing', 'search_terms' => ['iPhone 17 Pro 256GB price']]) + ['engine' => 'v2'],
            'budget' => ['max_credits' => 1000, 'max_rows' => 50],
        ]);
    }

    public function test_the_choices_reach_v2s_source_plan_v1s_planner_and_the_setup(): void
    {
        $a = self::read()->answered(['counts-1' => 'New', 'counts-2' => 'Unlocked', 'scope-1' => 'Apple, Best Buy, Amazon, Currys, Argos']);
        $settled = 'SETTLED WITH THE PERSON (plan by these, as if the request said them): Condition: New (the person\'s choice); every row must meet it; '
            . 'Lock: Unlocked (the person\'s choice); every row must meet it; Price: Outright price (assumed: the best guess, shown on the plan); every row must meet it; '
            . 'Retailers: Apple, Best Buy, Amazon, Currys, Argos (the person\'s choice); every row must meet it; Prices as of: Today (assumed: the best guess, shown on the plan); '
            . 'Languages: English (assumed: the best guess, shown on the plan)';
        $k = UjeebuKnowledge::installed();
        $v2 = SourcePlanPrompt::messages(self::dataset($a), new Arsenal($k, ToolCatalog::installed($k)), [], 8)[1]['content'];
        $this->assertStringContainsString($settled, $v2);
        $this->assertStringContainsString('in scope: the iPhone 17 Pro 256 GB offered by a major US or UK retailer; New, Unlocked, Outright price, Apple, Best Buy, Amazon, Currys, Argos', $v2);
        $llm = (new FakeLlm())->pushExtract(['seed_queries' => ['iPhone 17 Pro 256GB price'], 'steps' => [], 'escalation_ladder' => []]);
        (new PlannerPlanDrafter(new Planner($llm, 'm')))->draft(self::dataset($a));
        $this->assertStringContainsString($settled . '.', $llm->promptText(0), 'v1\'s planner');
        $synth = (new FakeLlm())->pushExtract(['objective' => 'x', 'schema' => [['name' => 'retailer', 'type' => 'string', 'role' => 'identity']], 'sources' => ['entity_type' => 'price listing']]);
        (new ConfigSynthesizer($synth, 'm'))->synthesize(self::REQUEST, [], '', $a);
        $this->assertStringContainsString(ConfigSynthesizer::CHOICE_RULES, $synth->lastSystemMessage());
        $this->assertStringContainsString('"choices":["Condition: New (the person\'s choice); every row must meet it"', $synth->lastUserMessage());
        // The row checks read what makes a row count: the engine's contract carries it as its qualifier.
        $contract = \App\Lib\Engine\Contract\JobContract::fromAssignment($a, [], 'US, UK', ['en'], 50);
        $this->assertSame(['the iPhone 17 Pro 256 GB offered by a major US or UK retailer; New, Unlocked, Outright price, Apple, Best Buy, Amazon, Currys, Argos'], $contract->qualifiers);
    }

    public function test_a_reading_without_choices_leaves_every_prompt_as_it_was(): void
    {
        $plain = Assignment::fromArray(['kind' => 'price listing', 'criteria' => 'offered by a retailer', 'confidence' => 'high']);
        $k = UjeebuKnowledge::installed();
        $this->assertStringNotContainsString('SETTLED WITH THE PERSON', SourcePlanPrompt::messages(self::dataset($plain), new Arsenal($k, ToolCatalog::installed($k)), [], 8)[1]['content']);
        $synth = (new FakeLlm())->pushExtract(['objective' => 'x', 'schema' => [['name' => 'retailer', 'type' => 'string', 'role' => 'identity']], 'sources' => ['entity_type' => 'price listing']]);
        (new ConfigSynthesizer($synth, 'm'))->synthesize(self::REQUEST, [], '', $plain);
        $this->assertStringNotContainsString(ConfigSynthesizer::CHOICE_RULES, $synth->lastSystemMessage());
        $this->assertStringNotContainsString('"choices"', $synth->lastUserMessage());
        $this->assertSame([], Assumptions::lines([]));
    }
}
