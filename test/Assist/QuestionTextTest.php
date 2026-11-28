<?php
namespace App\Test\Assist;

use App\Lib\Harvester\Assist\QuestionText;
use PHPUnit\Framework\TestCase;

/**
 * Words typed into the prompt that only ask (spec item 17; the question rule as ruled in fix round 1, progress.md "Ruling,
 * the question rule"): each text below on its side, the brief's cases, the review's, and the rule's edges. Losing an
 * instruction is worse, so a request in any form is a change; both sides are one click to undo.
 */
final class QuestionTextTest extends TestCase
{
    private const QUESTION = true;
    private const CHANGE = false;

    /** @var list<array{0: string, 1: bool, 2: string}> text, its side, why */
    private const TABLE = [
        // The brief's questions.
        ['Did you use the sites in the plan?', self::QUESTION, 'an auxiliary with "?"'],
        ['how many rows have a phone', self::QUESTION, 'an asking word, one clause, no "?"'],
        ['Why only 12 rows? Where did run 2 look?', self::QUESTION, 'every sentence asks'],
        ['Is the price in euros?', self::QUESTION, 'an auxiliary with "?"'],
        // The brief's changes.
        ['Include the closed ones?', self::CHANGE, 'ruled change (rule 6): an action verb leads it, even with "?"; the brief had it a question'],
        ['Can you drop the second condition?', self::CHANGE, 'a request cue'],
        ['Could you add a phone column?', self::CHANGE, 'a request cue'],
        ['please only keep rows with a website?', self::CHANGE, '"please" leads nothing; an action word leads it'],
        ['What about the next district too?', self::CHANGE, 'led by "what about"'],
        ['How about weekly?', self::CHANGE, 'led by "how about"'],
        ['Drop the second condition. Why was it there?', self::CHANGE, 'a change with a question'],
        ['only Maarif, add opening hours', self::CHANGE, 'an action word leads it'],
        ['', self::CHANGE, 'nothing asked'],
        ['?', self::CHANGE, 'nothing asked'],
        // The review's changes read as questions before.
        ['Drop chains?', self::CHANGE, 'an action verb with "?"'],
        ['Exclude hotels?', self::CHANGE, 'an action verb with "?"'],
        ['Add a phone column?', self::CHANGE, 'an action verb with "?"'],
        ['Only keep rows with a website?', self::CHANGE, 'an action word with "?"'],
        ['Thanks, could you drop the second one?', self::CHANGE, 'a request cue past a thanks'],
        ['Also can you add opening hours?', self::CHANGE, 'a request cue anywhere'],
        ['Hey, would you only keep Maarif?', self::CHANGE, 'a request cue anywhere'],
        ['Where the website is missing, drop the row', self::CHANGE, 'an asking word, no "?", a comma'],
        ['When the price is missing skip the row', self::CHANGE, 'an asking word, no "?", a second clause'],
        ['Which rows have no phone, drop them', self::CHANGE, 'an asking word, no "?", a comma'],
        ['Have only rows with a phone', self::CHANGE, 'an auxiliary with no "?" and no subject'],
        ["Why don't you skip chains?", self::CHANGE, 'a request cue'],
        ['Why don’t you skip chains?', self::CHANGE, 'a request cue, a typographic apostrophe'],
        ['Any chance to add phone?', self::CHANGE, 'a request cue'],
        // The review's questions read as changes before.
        ['Do you use the sites in the plan', self::QUESTION, '"do" with a subject next'],
        ['Explain why only 12 rows', self::QUESTION, 'an informational imperative'],
        ['Show me the runs', self::QUESTION, 'an informational imperative'],
        ['Tell me where run 2 looked', self::QUESTION, 'an informational imperative'],
        ['Thanks. Why only 12 rows?', self::QUESTION, 'a thanks is no sentence of its own'],
        ['Should I add a phone column?', self::QUESTION, 'an auxiliary with "?"'],
        ['Can you tell me why only 12 rows?', self::QUESTION, 'a request cue that asks to be told'],
        // The rule's edges.
        ['Could you please explain why run 2 stopped?', self::QUESTION, 'a cue, "please", then an informational verb'],
        ['Any chance you could tell me where run 2 looked?', self::QUESTION, 'a cue, its fillers, then an informational verb'],
        ['Can you tell me why, and can you drop the rest?', self::CHANGE, 'one cue asks for something done'],
        ['Why only 12 rows？', self::QUESTION, 'a full-width question mark'],
        ['Drop chains？', self::CHANGE, 'a full-width question mark, an action verb'],
        ["What's in run 2?\nWho added the phone column", self::QUESTION, 'a line break ends a sentence; "What\'s" asks'],
        ['  “Where did it look?”  ', self::QUESTION, 'quotes and spaces around the words'],
        ['Is example.com one of the sites?', self::QUESTION, 'a dot inside a word ends no sentence'],
        ['Is there a phone column', self::QUESTION, 'an auxiliary with a subject next'],
        ['Where did run 2 look', self::QUESTION, 'an action verb asked about ends no clause'],
        ['How many rows did it keep', self::QUESTION, 'an action verb asked about'],
        ['Why not add the closed ones?', self::CHANGE, 'led by "why not"'],
        ['Would you keep only rows with a phone?', self::CHANGE, 'a request cue'],
        ['Who knows. Keep the closed ones!', self::CHANGE, 'a sentence that asks nothing'],
        ['Whatever works for the plan', self::CHANGE, 'an asking word only as a whole word'],
        ['Hi. Thank you.', self::CHANGE, 'only pleasantries: nothing asked'],
        ['Ok, show me the runs', self::QUESTION, 'a pleasantry leads nothing'],
        ['Pourquoi seulement 12 lignes ?', self::QUESTION, 'another language: "?" alone asks'],
        // "only" orders only before an action verb, rows or columns (the ruling's follow-up): never a note that reads as a cap.
        ['Only 12 rows?', self::QUESTION, '"only" and a number, with "?"'],
        ['Only 3 sites?', self::QUESTION, '"only" and a number, with "?"'],
        ['Only these?', self::QUESTION, '"only these", with "?"'],
        ['Only this one?', self::QUESTION, '"only this", with "?"'],
        ['Only that?', self::QUESTION, '"only that", with "?"'],
        ['Only rows with a website?', self::CHANGE, '"only" and rows'],
        ['Only the ones that have a phone?', self::CHANGE, '"only the ones"'],
        ['Only keep the open ones?', self::CHANGE, '"only" and an action verb'],
        // Fix round 2: "do" asks only with "?" or a person next; a mixed text is a change; "say" informs; a final bare "Why?".
        ['Do the same for Lyon', self::CHANGE, '"do" with no "?" and no person next'],
        ['Do it again', self::CHANGE, '"do it": an order'],
        ['Do not include hotels', self::CHANGE, '"do not": an order'],
        ['Do add a phone column', self::CHANGE, '"do add": an order'],
        ['Do hotels too', self::CHANGE, '"do" and a thing: an order'],
        ['Do you use the sites?', self::QUESTION, '"do you" with "?"'],
        ['Did it skip the closed ones?', self::QUESTION, 'an auxiliary with "?": the action verb is asked about'],
        ['Is it done? Add Lyon', self::CHANGE, 'a question, then an order'],
        ['Can you tell me the cost and add Lyon?', self::CHANGE, 'mixed: asks to be told, and an action clause after "and"'],
        ['Can you list the sources, then drop LinkedIn?', self::CHANGE, 'mixed: an action clause after ", then"'],
        ['Explain the plan and drop chains', self::CHANGE, 'mixed: an informational lead, and an action clause'],
        ['Say why it stopped', self::QUESTION, '"say" leads an informational ask'],
        ['The run stopped. Why?', self::QUESTION, 'a statement, then a bare asking word with "?"'],
        ['Drop chains. Why?', self::CHANGE, 'a bare "Why?" after an order: the order is kept'],
    ];

    public function test_each_text_reads_on_its_side(): void
    {
        $q = new QuestionText();
        $wrong = [];
        foreach (self::TABLE as [$text, $side, $why]) {
            if ($q->is($text) !== $side) { $wrong[] = ($side ? 'question' : 'change') . ' expected: ' . json_encode($text, JSON_UNESCAPED_UNICODE) . ' (' . $why . ')'; }
        }
        $this->assertSame([], $wrong);
        $this->assertGreaterThanOrEqual(75, count(self::TABLE));
    }
}
