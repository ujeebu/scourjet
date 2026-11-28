<?php
namespace Test\Steering;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Row;
use App\Lib\Harvester\Service\ReviewWorkflow;
use App\Lib\Harvester\Steering\{FeedbackInterpreter, SteeringProfile};
use PHPUnit\Framework\TestCase;

/**
 * The person's own notes (kept as written in the notes store beside the profile: Steering\SteeringNotes) are read by the
 * row judge apart from the guidance the interpreter folds, never stored on the profile; rules on columns the search does not
 * have are dropped and said; the engine's own cuts are no marks. A profile with no note asks and stores as it always did.
 */
final class SteeringNotesTest extends TestCase
{
    public function test_a_profile_without_notes_is_stored_and_judged_as_before(): void
    {
        $p = SteeringProfile::fromArray(['guidance' => 'g', 'exclude_rules' => [['field' => 'name', 'contains' => 'x']]]);
        $this->assertSame(['guidance', 'exclude_rules', 'positives', 'negatives', 'reextract_rules'], array_keys($p->toArray()));
        $this->assertArrayNotHasKey('notes', $p->judgeContext());
        $withNote = $p->withNotes(['  only buyers, never sellers ']);
        $this->assertSame(['only buyers, never sellers'], $withNote->notes);
        $this->assertSame(['only buyers, never sellers'], $withNote->judgeContext()['notes']);
        // Never stored on the profile: the store keeps them, as records, under the same file's `notes` (read here as nothing).
        $this->assertArrayNotHasKey('notes', $withNote->toArray());
        $this->assertSame([], SteeringProfile::fromArray(['guidance' => 'g', 'notes' => [['id' => 'a1', 'text' => 'kept by the store', 'at' => '', 'run' => null]]])->notes);
        // The latest notes only, a repeated one kept once, at its latest place.
        $many = $p->withNotes(['only buyers, never sellers', 'a', 'b', 'c', 'd', 'e', 'only buyers, never sellers']);
        $this->assertSame(['b', 'c', 'd', 'e', 'only buyers, never sellers'], $many->notes);
    }

    public function test_rules_on_columns_the_search_lacks_are_dropped_kept_and_said_once(): void
    {
        $p = SteeringProfile::fromArray(['exclude_rules' => [['field' => 'company_type', 'equals' => 'API provider'], ['field' => 'use_case', 'contains' => 'scraping API']],
            'reextract_rules' => [['field' => 'company_description', 'contains' => 'x']]]);
        $on = $p->onColumns(['company_name', 'use_case']);
        $this->assertSame([['field' => 'use_case', 'contains' => 'scraping API']], $on->excludeRules);
        $this->assertSame([], $on->reextractRules);
        $this->assertCount(2, $on->droppedRules);
        $this->assertSame("2 rules of your note name columns this search doesn't have (company_type, company_description), so they were left out. "
            . 'The AI that judges rows still reads your note.', $on->droppedSaid($p));
        $this->assertSame('', $on->droppedSaid($on), 'said once');
        $this->assertSame($p, $p->onColumns([]), 'no columns given: unchanged');
        // A new profile from the interpreter carries the notes and the dropped rules of the one it replaces.
        $next = SteeringProfile::fromArray(['guidance' => 'new'])->carrying($on->withNotes(['n1']));
        $this->assertSame(['n1'], $next->notes);
        $this->assertCount(2, $next->droppedRules);
    }

    public function test_a_rule_dropped_for_a_missing_column_comes_back_when_the_column_is_added(): void
    {
        $p = SteeringProfile::fromArray(['exclude_rules' => [['field' => 'company_type', 'equals' => 'API provider']], 'reextract_rules' => [['field' => 'note_col', 'contains' => 'x']]])
            ->onColumns(['company_name']);
        $this->assertSame([], $p->excludeRules);
        $this->assertCount(2, $p->droppedRules);
        $back = SteeringProfile::fromArray($p->toArray())->onColumns(['company_name', 'company_type']);
        $this->assertSame([['field' => 'company_type', 'equals' => 'API provider']], $back->excludeRules, 'back in the list it came from');
        $this->assertSame([], $back->reextractRules);
        $this->assertCount(1, $back->droppedRules);
        $this->assertSame('', $back->droppedSaid($p), 'nothing newly dropped');
    }

    public function test_your_notes_survive_a_steering_save_and_the_pass_reads_them(): void
    {
        $dir = sys_get_temp_dir() . '/sj_notes_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        try {
            $store = new \App\Lib\Harvester\Repository\File\FileSteeringProfileRepository($dir);
            $store->saveWithNote('ds1', SteeringProfile::fromArray(['guidance' => 'g1']), 'Only buyers, never sellers.');
            // A profile the interpreter rewrote (it carries the notes in memory) is saved: the store's notes stay its records.
            $store->save('ds1', SteeringProfile::fromArray(['guidance' => 'g2'])->withNotes(['Only buyers, never sellers.']));
            $this->assertSame(['Only buyers, never sellers.'], array_column($store->notes('ds1'), 'text'));
            $this->assertIsArray($store->notes('ds1')[0]);
            $this->assertSame('g2', $store->find('ds1')->guidance);
            $this->assertSame([], $store->find('ds1')->notes, 'the profile as stored holds no note');
            // What a pass and the checks read: the profile with the store's notes, as the judge gets them.
            $this->assertSame(['Only buyers, never sellers.'], SteeringProfile::forPass($store, 'ds1')->judgeContext()['notes']);
            $this->assertSame([], SteeringProfile::forPass($store, 'none')->notes);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function test_the_interpreter_is_told_the_columns_only_when_given(): void
    {
        $fi = new FeedbackInterpreter(new FakeLlm(), 'm');
        $prior = SteeringProfile::empty()->withNotes(['earlier note']);
        [$with] = $fi->call('obj', [], $prior, 'note', 0, ['company_name', 'website']);
        [$without] = $fi->call('obj', [], $prior, 'note');
        $this->assertStringContainsString("COLUMNS (the only fields an exclude or re-extract rule may name; a rule on any other field checks nothing): company_name, website\n", $with[1]['content']);
        $this->assertStringNotContainsString('COLUMNS', $without[1]['content']);
        $this->assertStringNotContainsString('earlier note', $without[1]['content'], 'the notes are the profile\'s own, not rewritten by the interpreter');
        $this->assertSame("OBJECTIVE: obj\nPRIOR PROFILE: " . json_encode(SteeringProfile::empty()->toArray()) . "\nNEW FEEDBACK: []\nBLANKET GUIDANCE: note\n", $without[1]['content']);
    }

    public function test_the_judge_reads_the_persons_words_apart_and_asks_as_before_without_them(): void
    {
        $llm = new FakeLlm();
        $llm->pushExtract(['verdicts' => []])->pushExtract(['verdicts' => []]);
        $judge = new RowJudge($llm, 'm');
        $row = new Row(['company_name' => 'Quillpad']);
        $judge->judgeBatch([$row], 'obj', ['company_name'], ['guidance' => 'folded guidance', 'positives' => [], 'negatives' => []]);
        $judge->judgeBatch([$row], 'obj', ['company_name'], ['guidance' => 'folded guidance', 'positives' => [], 'negatives' => [], 'notes' => ['Buyers, not sellers.']]);
        $plain = $llm->calls[0]['messages'][0]['content'];
        $noted = $llm->calls[1]['messages'][0]['content'];
        $this->assertStringEndsWith(' USER GUIDANCE: folded guidance', $plain);
        $this->assertSame($plain . " THE PERSON'S OWN WORDS ABOUT THIS SEARCH (as written, newest last; where the guidance above says otherwise, these win): Buyers, not sellers.", $noted);
    }

    /** The leads search's rows: its engine cuts are no marks, the operator's cuts are. */
    public function test_the_engines_cuts_are_told_from_the_persons(): void
    {
        $row = static fn(array $p): DatasetRow => DatasetRow::fromArray($p + ['id' => 'r', 'datasetId' => 'd', 'cycle' => 1, 'fields' => ['company_name' => 'X'], 'source' => [],
            'validation' => [], 'qualityScore' => 50, 'reviewState' => 'cut', 'reviewReason' => null, 'dedupKey' => 'k']);
        $kindCut = ['reviewReason' => 'another kind of thing: proxy service, not lead',
            'notes' => ['relevance' => ['class' => 'out', 'cut' => true, 'code' => 'other_kind', 'reason' => 'another kind of thing: proxy service, not lead']]];
        $this->assertTrue(ReviewWorkflow::cutByEngine($row($kindCut)));
        $this->assertTrue(ReviewWorkflow::cutByEngine($row(['reviewReason' => ReviewWorkflow::STEERING_CUT, 'notes' => ['steering' => ['cut' => true]]])));
        // The notes first: a migration's code on a row held over the limit, or cut by the steering's rule, makes no person's mark of it.
        $this->assertTrue(ReviewWorkflow::cutByEngine($row(['reviewCode' => 'other', 'reviewReason' => ReviewWorkflow::STEERING_CUT, 'notes' => ['steering' => ['cut' => true]]])));
        $this->assertTrue(ReviewWorkflow::cutByEngine($row(['reviewCode' => 'other', 'reviewReason' => \App\Lib\Harvester\Service\RelevanceCuts::HELD,
            'notes' => [\App\Lib\Harvester\Service\RelevanceCuts::HELD_NOTE => ['cut' => true]]])));
        // The operator's: a code of theirs (wrong_entity), a reason of their own, or a cut with neither on a row no rule cut.
        $this->assertFalse(ReviewWorkflow::cutByEngine($row(['reviewCode' => 'wrong_entity'] + $kindCut)));
        $this->assertFalse(ReviewWorkflow::cutByEngine($row(['reviewReason' => 'a competitor'] + $kindCut)));
        $this->assertFalse(ReviewWorkflow::cutByEngine($row([])));
        $this->assertFalse(ReviewWorkflow::cutByEngine($row(['reviewState' => 'kept'])));
    }
}
