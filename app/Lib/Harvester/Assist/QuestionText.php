<?php
namespace App\Lib\Harvester\Assist;

/**
 * Whether words typed into the command center's prompt only ask (spec item 17; the question rule as ruled in fix rounds 1 and
 * 2). Losing an instruction is worse than a question taken as a change, and either way is one click to undo (Send it as a
 * change, Delete note), so a text is a question only when each of its sentences asks, or when it ends on a bare asking word
 * ("The run stopped. Why?") and no sentence gives an order. Greetings and thanks ("Thanks.", "Hi") are no sentence of their
 * own, and lead no sentence ("Thanks, why ...?" reads as "why ...?"). A sentence:
 *   1. with a request cue anywhere ("could you", "can you", "would you", "will you", "can we", "could we", "why don't you",
 *      "any chance") gives an order, unless what it asks for is to be told (an informational verb next: tell, explain, show,
 *      say, describe, list, confirm); led by "why not", "how about" or "what about", an order;
 *   2. led by an informational imperative (explain, describe, list, say, show me, tell me) asks, with or without "?";
 *      a sentence that asks to be told (1 or 2) and has an action clause too ("Explain the plan and drop chains") gives an order;
 *   3. led by a generic action verb on rows or columns (add, drop, keep, ...) gives an order, even ending in "?"; "only" is one
 *      only before an action verb, rows or columns ("Only keep ...", "Only the ones that ..."), so "Only 12 rows?" asks;
 *   4. led by an auxiliary (is, have, can, should, ...) asks only with "?" or a subject next ("Is the ...", "Did it ..."); "do"
 *      only with "?" or a person next ("Do you ..."), so "Do it again" and "Do the same for ..." give an order;
 *   5. led by an asking word (what, which, who, where, when, how, why) asks, unless it has no "?" and a comma or a second
 *      clause ("When the price is missing skip the row");
 *   6. else asks when it ends with "?" (so text in another language asks with "?" alone), gives an order when it has an action
 *      clause, and only states otherwise ("The run stopped.").
 * An action clause is an action verb after "and", "then" or a comma, or one with an object after it that nothing asks about
 * ("skip the row", not "did it skip"). Sentences end at ".", "?" (or the full-width "？") and "!" followed by a space or the end,
 * and at a line break, so a dot inside a word ("example.com") ends none. Generic grammar words only: nothing here names a use case.
 */
final class QuestionText
{
    private const ASK = 'ask';
    private const ORDER = 'order';
    private const STATES = 'states';

    /** Request cues: wherever they stand in a sentence, it asks for something to be done. */
    private const CUES = ['could you', 'can you', 'would you', 'will you', 'can we', 'could we', "why don't you", 'why dont you', 'any chance'];
    /** Requests by how they start. */
    private const REQUEST_STARTS = ['why not', 'how about', 'what about'];
    /** Words that may stand between a cue and what it asks for ("could you please tell", "any chance to add"). */
    private const FILLERS = ['please', 'just', 'also', 'maybe', 'to', 'you', 'we', 'i', 'could', 'can', 'kindly', ','];
    /** What a cue asks for when it only asks to be told. */
    private const INFORM = ['tell', 'explain', 'show', 'say', 'describe', 'list', 'confirm'];
    /** Informational imperatives that lead a question. */
    private const INFORM_STARTS = ['explain', 'describe', 'list', 'say', 'show me', 'tell me'];
    /** Generic action verbs on rows or columns. */
    private const ACTIONS = ['add', 'drop', 'remove', 'exclude', 'include', 'keep', 'skip', 'cut', 'only', 'limit', 'ignore', 'focus', 'find', 'look'];
    /** What "only" leads when it gives an order: an action verb, or rows, columns or the ones meant ("Only the ones that ..."). */
    private const ONLY_TAKES = ['add', 'drop', 'remove', 'exclude', 'include', 'keep', 'skip', 'cut', 'limit', 'ignore', 'focus', 'find', 'look',
        'row', 'rows', 'column', 'columns', 'the', 'ones', 'those'];
    private const AUXILIARIES = ['do', 'does', 'did', 'have', 'has', 'is', 'are', 'was', 'were', 'can', 'will', 'should'];
    private const SUBJECTS = ['you', 'we', 'i', 'it', 'they', 'there', 'this', 'that', 'these', 'the'];
    /** Who "do" asks about: with anything else next ("do it", "do the same") it gives an order. */
    private const DO_SUBJECTS = ['you', 'we', 'i', 'they'];
    private const ASKING = ['what', 'which', 'who', 'whom', 'whose', 'where', 'when', 'how', 'why'];
    /** Greetings and thanks: a sentence of only these is none, and they lead no sentence. */
    private const PLEASANTRIES = ['thanks', 'hi', 'hello', 'hey', 'ok', 'okay', 'great', 'please'];
    /** Where a clause starts, and what may stand between it and its verb ("and also drop ..."). */
    private const CLAUSE_STARTS = ['and', 'then', ','];
    private const CLAUSE_FILLERS = ['also', 'please', 'just', 'maybe'];
    /** What an action verb takes when it gives an order ("skip the row", "drop them"), and what it follows when it is asked about. */
    private const OBJECTS = ['the', 'a', 'an', 'them', 'it', 'those', 'these', 'this', 'that', 'all', 'any', 'every', 'each', 'only', 'rows', 'row', 'columns', 'column'];
    private const ASKED_ABOUT = ['you', 'we', 'i', 'it', 'they', 'he', 'she', 'to', 'not', 'do', 'does', 'did', 'will', 'would', 'can', 'could', 'should', 'might', 'must'];

    /** True when every sentence of $text asks (pleasantries aside), or it ends on a bare asking word and none gives an order. */
    public function is(string $text): bool
    {
        $kinds = [];
        $bareLast = false;
        foreach ($this->sentences($text) as [$words, $end]) {
            $kind = $this->kind($words, $end === '?');
            if ($kind === null) { continue; }   // a pleasantry
            $kinds[] = $kind;
            $bareLast = $end === '?' && count($words) === 1 && in_array($words[0], self::ASKING, true);
        }
        if ($kinds === [] || in_array(self::ORDER, $kinds, true)) { return false; }
        return $bareLast || !in_array(self::STATES, $kinds, true);
    }

    /** What one sentence does: ASK, ORDER, STATES, or null for a pleasantry. @param list<string> $w its words (lower case) and commas */
    private function kind(array $w, bool $mark): ?string
    {
        while ($w !== [] && (in_array($w[0], [...self::PLEASANTRIES, ','], true) || ($w[0] === 'thank' && ($w[1] ?? '') === 'you'))) {
            array_splice($w, 0, $w[0] === 'thank' ? 2 : 1);
        }
        if ($w === []) { return null; }
        $s = ' ' . implode(' ', $w) . ' ';
        $toldOnly = false;
        foreach (self::CUES as $cue) {
            for ($at = strpos($s, ' ' . $cue . ' '); $at !== false; $at = strpos($s, ' ' . $cue . ' ', $at + 1)) {
                $after = array_values(array_filter(explode(' ', trim(substr($s, $at + strlen($cue) + 1))), static fn(string $x): bool => !in_array($x, self::FILLERS, true)));
                if (!in_array($after[0] ?? '', self::INFORM, true)) { return self::ORDER; }   // asks for something done
                $toldOnly = true;
            }
        }
        if ($this->startsWith($s, self::REQUEST_STARTS)) { return self::ORDER; }
        if ($toldOnly || $this->startsWith($s, self::INFORM_STARTS)) { return $this->actionClause($w) ? self::ORDER : self::ASK; }   // a mixed text is an order
        $first = (string) preg_replace("/'.*$/", '', $w[0]);   // "what's" asks as "what"
        $next = $w[1] ?? '';
        $clause = $this->actionClause($w);
        return match (true) {
            $first === 'only' && in_array($next, self::ONLY_TAKES, true) => self::ORDER,
            $first !== 'only' && in_array($first, self::ACTIONS, true) => self::ORDER,
            $first === 'do' => $mark || in_array($next, self::DO_SUBJECTS, true) ? self::ASK : self::ORDER,
            in_array($first, self::AUXILIARIES, true) => $mark || in_array($next, self::SUBJECTS, true) ? self::ASK : self::ORDER,
            in_array($first, self::ASKING, true) => $mark || !(in_array(',', $w, true) || $clause) ? self::ASK : self::ORDER,
            default => $mark ? self::ASK : ($clause ? self::ORDER : self::STATES),
        };
    }

    /** @param list<string> $phrases */
    private function startsWith(string $s, array $phrases): bool
    {
        foreach ($phrases as $p) { if (str_starts_with($s, ' ' . $p . ' ')) { return true; } }
        return false;
    }

    /**
     * An action clause past the first word: an action verb after "and", "then" or a comma ("and add ...", ", then drop ..."),
     * or one with an object after it that nothing asks about ("skip the row", not "did it skip" nor "where did it look").
     * @param list<string> $w
     */
    private function actionClause(array $w): bool
    {
        for ($i = 1, $n = count($w); $i < $n; $i++) {
            if (!in_array($w[$i], self::ACTIONS, true)) { continue; }
            if ($w[$i] === 'only' && !in_array($w[$i + 1] ?? '', self::ONLY_TAKES, true)) { continue; }
            for ($j = $i - 1; $j > 0 && in_array($w[$j], self::CLAUSE_FILLERS, true); $j--) {}
            if (in_array($w[$j], self::CLAUSE_STARTS, true)) { return true; }
            if ($w[$i] !== 'only' && in_array($w[$i + 1] ?? '', self::OBJECTS, true) && !in_array($w[$i - 1], self::ASKED_ABOUT, true)) { return true; }
        }
        return false;
    }

    /** @return list<array{0: list<string>, 1: string}> each sentence's words (lower case, its commas as words) and its end mark ('' for none) */
    private function sentences(string $text): array
    {
        $text = str_replace(['？', '’', '‘'], ['?', "'", "'"], $text);
        $out = [];
        foreach (preg_split('/\R+/u', $text) ?: [] as $line) {
            preg_match_all('/(.*?)([.?!]+)["\'“”«»)\]]*(?=\s|$)|(.+?)$/u', trim($line), $m, PREG_SET_ORDER);
            foreach ($m as $part) {
                $body = ($part[1] ?? '') !== '' ? $part[1] : ($part[3] ?? '');
                preg_match_all("/[\\p{L}\\p{N}]+(?:'[\\p{L}]+)*|,/u", mb_strtolower($body), $words);
                if (array_diff($words[0], [',']) === []) { continue; }
                $marks = $part[2] ?? '';
                $out[] = [$words[0], str_contains($marks, '?') ? '?' : ($marks !== '' ? $marks[0] : '')];
            }
        }
        return $out;
    }
}
