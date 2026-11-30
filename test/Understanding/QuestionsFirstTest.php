<?php
namespace Test\Understanding;

use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Understanding\{Assignment, AssignmentReader, NameLookup, Understander};
use PHPUnit\Framework\TestCase;

/**
 * Questions before anything is searched, looked up or spent (the operator, 2026-11-29, after a production search:
 * "Get me the list of ScourJet/Exa/Parallel competitors. Commerical and open source" looked ScourJet up on the web first, found
 * a plumbing hydro-jet service, guessed and asked nothing). The reading, AI only, ends with one to three multiple-choice
 * questions, its highest stakes first, each with its best guess first; a name it does not know is one of them. It asks none
 * only when the request leaves nothing to guess, and says why. The names it needs are looked up after the answers, only those
 * the answers left unclear, or all of them when the person chose "Use your best guesses". Every AI answer is a fake.
 */
final class QuestionsFirstTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private const REQUEST = 'Get me the list of ScourJet/Exa/Parallel competitors. Commerical and open source';

    protected function setUp(): void { $this->clearSwitches(); }
    protected function tearDown(): void { $this->restoreSwitches(); }

    /** A reading of the production request as the questions-first prompt has it answered: ScourJet unknown, its open choices listed. */
    private static function reading(array $patch = []): array
    {
        return $patch + [
            'named' => [['name' => 'ScourJet', 'known' => false], ['name' => 'Exa', 'what' => 'an AI web search API', 'known' => true],
                ['name' => 'Parallel', 'what' => 'a web search API for AI agents', 'known' => true]],
            'lookups' => ['ScourJet'], 'kind' => 'web search API', 'kind_plural' => 'web search APIs',
            'criteria' => 'offers a web search or retrieval API for AI agents, like Exa and Parallel, commercial or open source',
            'relation' => 'competitors', 'subject' => 'ScourJet/Exa/Parallel', 'confidence' => 'medium',
            'reason' => 'Exa and Parallel are AI web search APIs; ScourJet is not known.',
            'assumptions' => [
                ['about' => 'details', 'label' => 'Details', 'chose' => 'Name, website and pricing', 'alternatives' => ['Name, website, pricing and licence', 'Name and website only'],
                    'question' => 'Which details matter most for each competitor?', 'stakes' => 'medium'],
                ['about' => 'scope', 'label' => 'Tool types', 'chose' => 'Only AI web search APIs like Exa and Parallel',
                    'alternatives' => ['Also scrapers and crawlers', 'Also AI research agents'], 'question' => 'Which tools count as competitors?', 'stakes' => 'high'],
                ['about' => 'sources', 'label' => 'Where to look', 'chose' => 'Comparison sites and GitHub', 'alternatives' => ['Vendor sites only'],
                    'question' => 'Where should the search look?', 'stakes' => 'high'],
                ['about' => 'name', 'label' => 'ScourJet', 'chose' => 'An AI web search API like Exa', 'alternatives' => ['A web data harvesting tool', 'A plumbing hydro-jet service'],
                    'question' => 'What is ScourJet?', 'stakes' => 'high'],
                ['about' => 'time', 'label' => 'Active', 'chose' => 'Products available today', 'alternatives' => ['Also discontinued ones'],
                    'question' => 'Only products available today?', 'stakes' => 'low'],
            ],
        ];
    }

    /** A lookup that records each name it is asked and finds ScourJet's own site. */
    private static function lookup(): NameLookup
    {
        return new class implements NameLookup {
            public array $asked = [];
            public function lookup(string $name, array $opts = []): array
            {
                $this->asked[] = $name;
                return ['name' => $name, 'results' => [['title' => 'ScourJet: any list on the web, as a table', 'url' => 'https://scourjet.com/', 'description' => 'Web data harvesting.']],
                    'own_site' => 'https://scourjet.com/', 'page' => 'ScourJet turns a request into a table of rows from the web.', 'credits' => 10.0, 'reads' => 1];
            }
        };
    }

    public function test_the_production_request_asks_three_questions_highest_stakes_first_before_any_lookup(): void
    {
        $lookup = self::lookup();
        $llm = (new FakeLlm())->pushExtract(self::reading());
        $a = (new Understander(new AssignmentReader($llm, 'm'), static fn(): NameLookup => $lookup))->understand(self::REQUEST, null, ['credit_room' => 3000]);
        $this->assertTrue($a->waits());
        $this->assertSame([
            ['id' => 'name-1', 'text' => 'What is ScourJet?', 'options' => ['An AI web search API like Exa', 'A web data harvesting tool', 'A plumbing hydro-jet service']],
            ['id' => 'scope-1', 'text' => 'Which tools count as competitors?', 'options' => ['Only AI web search APIs like Exa and Parallel', 'Also scrapers and crawlers', 'Also AI research agents']],
            ['id' => 'details-1', 'text' => 'Which details matter most for each competitor?', 'options' => ['Name, website and pricing', 'Name, website, pricing and licence', 'Name and website only']],
        ], $a->questions(), 'at most three, highest stakes first, each with its best guess first; never where to look');
        $this->assertSame([], $lookup->asked, 'no web lookup before the answers');
        $this->assertCount(1, $llm->calls, 'one AI reading');
        $this->assertEquals(['ai_calls' => 1, 'credits' => 0.0, 'lookups' => 0, 'reads' => 0], array_intersect_key($a->cost, array_flip(['ai_calls', 'credits', 'lookups', 'reads'])));
        $this->assertSame(['ScourJet'], $a->lookupAfter);
        $this->assertSame('', $a->clear);
        // Where to look and the low-stakes time window are planned with, shown on the plan card.
        $this->assertSame(['Active', 'Where to look'], array_column($a->assumed(), 'label'));
        // The pending entry carries the questions in their order.
        $this->assertSame(['name-1', 'scope-1', 'details-1'], array_column(Assignment::pendingQuestions(Assignment::pendingOf($a->questions())), 'id'));
    }

    public function test_answers_that_settle_the_name_plan_with_no_lookup(): void
    {
        $lookup = self::lookup();
        $llm = (new FakeLlm())->pushExtract(self::reading());
        $u = new Understander(new AssignmentReader($llm, 'm'), static fn(): NameLookup => $lookup);
        $a = $u->understand(self::REQUEST, null, ['credit_room' => 3000]);
        $answered = $a->answered(['name-1' => 'An AI web search API like Exa', 'scope-1' => 'Also scrapers and crawlers']);
        $planned = $u->understand(self::REQUEST, Assignment::fromArray($answered->toArray()), ['credit_room' => 3000]);
        $this->assertSame([], $lookup->asked, 'ScourJet was answered: nothing to look up');
        $this->assertCount(1, $llm->calls, 'its best guess about the name: no reading again');
        $this->assertSame(['ScourJet: An AI web search API like Exa', 'Tool types: Also scrapers and crawlers'],
            array_map(static fn(array $x): string => $x['label'] . ': ' . $x['chose'], $planned->chosen()));
        $this->assertSame(['Active', 'Details', 'Where to look'], array_column($planned->assumed(), 'label'), 'the one left unanswered keeps its best guess, in the kinds\' order');
        $this->assertFalse($planned->waits());
        $this->assertSame([], $planned->lookupAfter);
    }

    public function test_use_your_best_guesses_skips_them_all_and_then_looks_the_unclear_name_up(): void
    {
        $lookup = self::lookup();
        $after = self::reading(['named' => [['name' => 'ScourJet', 'known' => true]], 'lookups' => [], 'kind' => 'web data harvesting tool',
            'facts' => [['name' => 'ScourJet', 'fact' => 'a tool that turns a request into a table of rows from the web', 'url' => 'https://scourjet.com/']], 'confidence' => 'high']);
        $llm = (new FakeLlm())->pushExtract(self::reading())->pushExtract($after);
        $u = new Understander(new AssignmentReader($llm, 'm'), static fn(): NameLookup => $lookup);
        $skipped = $u->understand(self::REQUEST, null, ['credit_room' => 3000])->answered([]);
        $this->assertTrue($skipped->settled);
        $this->assertSame([], $skipped->chosen(), 'nothing answered: every question keeps its best guess');
        $this->assertSame(['ScourJet'], $skipped->unclear());
        $planned = $u->understand(self::REQUEST, Assignment::fromArray($skipped->toArray()), ['credit_room' => 3000]);
        $this->assertSame(['ScourJet'], $lookup->asked, 'looked up after the questions were skipped');
        $this->assertCount(2, $llm->calls, 'read again with what was found');
        $this->assertStringContainsString('ScourJet: web search results', $llm->promptText(1));
        $this->assertSame('web data harvesting tool', $planned->kind);
        $this->assertSame(['https://scourjet.com/'], array_column($planned->facts, 'url'));
        $this->assertSame(10.0, $planned->cost['credits']);
        $this->assertFalse($planned->waits(), 'nothing is asked after a lookup');
        $this->assertSame([], $planned->lookupAfter);
        // Once looked up, a later change on the plan card looks nothing up again.
        $again = $u->understand(self::REQUEST, Assignment::fromArray($planned->choosing('scope-1', 'Also scrapers and crawlers')->toArray()), ['credit_room' => 3000]);
        $this->assertSame(['ScourJet'], $lookup->asked);
        $this->assertCount(2, $llm->calls);
        $this->assertSame('Also scrapers and crawlers', $again->chosen()[0]['chose']);
    }

    public function test_a_lookup_after_the_answers_is_only_for_a_name_they_left_unclear(): void
    {
        $two = self::reading(['lookups' => ['ScourJet', 'Parallel']]);
        $a = Assignment::fromArray((new Understander(new AssignmentReader((new FakeLlm())->pushExtract($two), 'm')))->understand(self::REQUEST)->toArray());
        $this->assertSame(['ScourJet', 'Parallel'], $a->lookupAfter);
        $this->assertSame(['Parallel'], $a->answered(['name-1' => 'A web data harvesting tool'])->unclear(), 'ScourJet answered; Parallel was never asked about');
        $this->assertSame(['ScourJet', 'Parallel'], $a->answered(['scope-1' => 'Also scrapers and crawlers'])->unclear(), 'answers about other things leave the names unclear');
        $this->assertSame(['ScourJet', 'Parallel'], $a->answered([])->unclear());
    }

    public function test_an_answer_that_changes_what_a_name_is_reads_the_request_again_with_the_ai_alone(): void
    {
        $lookup = self::lookup();
        $llm = (new FakeLlm())->pushExtract(self::reading())->pushExtract(self::reading(['kind' => 'web data harvesting tool', 'lookups' => []]));
        $u = new Understander(new AssignmentReader($llm, 'm'), static fn(): NameLookup => $lookup);
        $a = $u->understand(self::REQUEST, null, ['credit_room' => 3000]);
        $changed = $a->answered(['name-1' => 'A web data harvesting tool']);
        $this->assertTrue($changed->renamed());
        $this->assertFalse($a->answered(['name-1' => 'An AI web search API like Exa'])->renamed(), 'its best guess confirmed');
        $planned = $u->understand(self::REQUEST, Assignment::fromArray($changed->toArray()), ['credit_room' => 3000]);
        $this->assertSame([], $lookup->asked, 'the person said what it is: no web lookup');
        $this->assertCount(2, $llm->calls);
        $this->assertStringContainsString('- ScourJet: A web data harvesting tool', $llm->promptText(1));
        $this->assertSame('web data harvesting tool', $planned->kind);
        $this->assertFalse($planned->waits());
        $this->assertSame('high', $planned->confidence, 'the person settled it');
    }

    public function test_at_most_three_questions_and_none_only_with_the_reason(): void
    {
        $many = self::reading();
        $many['assumptions'][] = ['about' => 'place', 'label' => 'Where', 'chose' => 'Worldwide', 'alternatives' => ['US only'], 'question' => 'Which countries?', 'stakes' => 'high'];
        $many['assumptions'][] = ['about' => 'unit', 'label' => 'Row', 'chose' => 'One row per product', 'alternatives' => ['One row per company'], 'question' => 'Per product or per company?', 'stakes' => 'high'];
        $a = (new Understander(new AssignmentReader((new FakeLlm())->pushExtract($many), 'm')))->understand(self::REQUEST);
        $this->assertCount(3, $a->questions());
        $this->assertSame(['name-1', 'scope-1', 'unit-1'], array_column($a->questions(), 'id'), 'high stakes first, then the kinds\' order');
        // A reading that lists nothing: no question, and the reading's reason kept.
        $clear = (new Understander(new AssignmentReader((new FakeLlm())->pushExtract(['named' => [], 'lookups' => [], 'kind' => 'dentist', 'criteria' => 'in Casablanca',
            'confidence' => 'high', 'reason' => 'Clear.', 'clear' => 'It names the kind, the city and the details.']), 'm')))->understand('Dentists in Casablanca with phone and website');
        $this->assertSame([], $clear->questions());
        $this->assertSame('It names the kind, the city and the details.', $clear->clear);
        // A reading that lists only choices never asked: no question, and why from the rule.
        $method = (new Understander(new AssignmentReader((new FakeLlm())->pushExtract(['named' => [], 'lookups' => [], 'kind' => 'dentist', 'criteria' => 'in Casablanca',
            'confidence' => 'high', 'reason' => 'Clear.', 'assumptions' => [['about' => 'sources', 'label' => 'Directories', 'chose' => 'Local directories',
                'alternatives' => ['Google Maps'], 'question' => 'Which directories should be trusted?', 'stakes' => 'high']]]), 'm')))->understand('Dentists in Casablanca with phone and website');
        $this->assertSame([], $method->questions());
        $this->assertSame('Nothing to ask: Directories: its kind is never asked: planned with as the best guess.', $method->clear);
    }

    public function test_the_reading_is_told_to_ask_before_it_searches(): void
    {
        $system = AssignmentReader::system();
        $this->assertStringContainsString('before anything is searched, the person answers up to 3 multiple-choice questions', $system);
        $this->assertStringContainsString('Nothing is looked up before the person has answered your questions', $system);
        $this->assertStringContainsString('"What is <name>?"', $system);
        $this->assertStringContainsString('List them highest stakes first.', $system);
        $this->assertStringContainsString('Never one about how or where to search', $system);
        $this->assertStringContainsString('clear: when the request leaves nothing to guess', $system);
        $this->assertSame(['type' => 'string'], AssignmentReader::schema()['properties']['clear']);
    }
}
