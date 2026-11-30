<?php
namespace App\Lib\Harvester\Steering;

use App\Lib\Harvester\Llm\{ListBounds, Llm};
use App\Lib\Harvester\Understanding\{Assignment, Assumptions};

/**
 * A message typed into the command center after a search ran, read in one AI call before anything is saved or changed: what it
 * does, and what it would have to guess. The reading gets the request, how the search reads it now (what one row is, what makes
 * one count, the place, the columns and some of its searches) and the message, and says one of:
 *
 * - QUESTION: it only asks about the search or its rows (the plan-and-data assistant answers it);
 * - NOTE: it only says which of the rows found to keep or cut, by something the rows show, or remarks on one row, and nothing in
 *   it needs a guess (saved as a steering note, as before);
 * - CHANGE: it changes what counts as a row (its kind, what makes it count, the scope), where the search looks (the place, the
 *   sources) or the columns (read into the plan by Steering\ChangeInterpreter, shown as "How I read your change").
 *
 * A change to what counts or where that the reading would have to guess at asks first: 1 to 3 questions in the message's
 * language, each 2 to 4 options with the best guess first, the one that decides the most first, never one the words or the
 * request settle. Asking is the rule when a phrase can be read in ways that keep different rows: the reading never picks one
 * that may invert what the person meant. Generic rules only: nothing here names a use case.
 *
 * An answer it cannot use (no handling, or one it does not know) is a note, the path a message after a run always took.
 * Every call is a person's action, metered and paid by its caller (Service\ChangeReader).
 */
final class SteerReader
{
    public const QUESTION = 'question';
    public const NOTE = 'note';
    public const CHANGE = 'change';
    public const HANDLINGS = [self::QUESTION, self::NOTE, self::CHANGE];

    /** The parts of a search a change touches. */
    public const PARTS = ['what_counts', 'where', 'columns'];

    /** The most questions asked, and their options (the new search's card holds as many). */
    public const BOUNDS = ['questions' => 3, 'touches' => 3];

    /** The longest message read, in characters (the command center's own limit). */
    public const WORDS_MAX = 2000;

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'handling' => ['type' => 'string', 'enum' => self::HANDLINGS],
            'touches' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::PARTS]],
            'questions' => ['type' => 'array', 'items' => ['type' => 'object',
                'properties' => ['text' => ['type' => 'string'], 'options' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['text', 'options']]],
            'language' => ['type' => 'string'],
        ],
        'required' => ['handling', 'touches', 'questions', 'language'],
    ];

    private const SYSTEM = 'You read a message a person typed about their web data search after it ran, and say what it does before anything is '
        . 'saved or changed. You get the search\'s request (REQUEST), how the search reads it now (ONE ROW: what one row is; WHAT MAKES IT COUNT; '
        . 'WHERE: the place it covers; COLUMNS; SEARCHES: some of the searches it ran) and the message (MESSAGE), in the person\'s words, in any language. '
        . 'handling: question when the message only asks about the search or its rows (what it found, did or will do, or why) and changes nothing. '
        . 'note when it only says which of the rows found to keep or cut by something a row shows plainly (a value, a site, a kind of row named in '
        . 'plain words, such as "skip chains" or "no agencies"), or remarks on one row, and you can read it without a guess. '
        . 'change when it changes what counts as a row (the kind of thing, what makes one count, the scope of the request), where the search looks '
        . '(the place, the sources), or the columns; a message that says the rows are not what was asked for, or names what the rows must be or be '
        . 'like, is a change to what counts. '
        . 'touches: for a change, the parts it changes: what_counts, where, columns; none otherwise. '
        . 'questions: only for a change to what counts or where, and only when you would have to guess what it means for the rows: a phrase that '
        . 'can be read in ways that keep different rows (one reading keeps rows the other drops), a feature or trait the rows must share that is '
        . 'only named through examples or a baseline, or a name or standard whose meaning for the rows is not said. Then ask 1 to 3 questions, the '
        . 'one that decides the most first. Each question is short and plain, about the rows in the person\'s own terms (which of them count), '
        . 'with 2 to 4 options: your best guess first, then the other readings that keep different rows; each option a complete answer a person '
        . 'can pick as it is, at most about 15 words, naming an example from the message or the request when that makes it clear. Two questions '
        . 'that would settle the same point are one. '
        . 'Never guess between readings that keep different rows: ask. Never read the message as the opposite of what it says: words that ask for '
        . 'rows with a feature never become a rule that drops rows with it. Never ask what the message or the request already settles, how to '
        . 'search, or about rows missing a value. A change you can read without a guess, a note and a question ask nothing. '
        . 'Write the questions and their options in the language of the message. '
        . 'language: the message\'s language, a two-letter code. ';

    public function __construct(private readonly Llm $llm, private readonly string $model) {}

    /**
     * The message $words read against the search $context. $maxTokens: the answer's output room (0: the client's own).
     *
     * @param array{request?: string, row?: string, criteria?: string, where?: string, columns?: list<string>, searches?: list<string>} $context
     * @return array{handling: string, touches: list<string>, questions: list<array{id: string, text: string, options: list<string>}>, language: string}
     */
    public function read(array $context, string $words, int $maxTokens = 0): array
    {
        [$messages, $opts] = $this->call($context, $words, $maxTokens);
        return self::cleaned($this->llm->extract(self::schema(), $messages, $opts));
    }

    /**
     * The call read() makes: its messages and options (what a gate prices before it is sent).
     * @param array<string, mixed> $context
     * @return array{0: list<array{role: string, content: string}>, 1: array<string, mixed>}
     */
    public function call(array $context, string $words, int $maxTokens = 0): array
    {
        $line = static fn(mixed $v): string => is_scalar($v) ? trim((string) preg_replace('/\s+/u', ' ', (string) $v)) : '';
        $or = static fn(mixed $v, string $none): string => $line($v) !== '' ? $line($v) : $none;
        $list = static fn(mixed $v): array => array_values(array_filter(array_map($line, is_array($v) ? $v : []), 'strlen'));
        $columns = $list($context['columns'] ?? []);
        $searches = array_slice($list($context['searches'] ?? []), 0, 12);
        $user = 'REQUEST: ' . $or($context['request'] ?? '', 'not stated') . "\n"
            . 'ONE ROW: ' . $or($context['row'] ?? '', 'not stated') . "\n"
            . 'WHAT MAKES IT COUNT: ' . $or($context['criteria'] ?? '', 'not stated') . "\n"
            . 'WHERE: ' . $or($context['where'] ?? '', 'anywhere') . "\n"
            . 'COLUMNS: ' . ($columns !== [] ? implode(', ', $columns) : 'none') . "\n"
            . 'SEARCHES: ' . ($searches !== [] ? implode(' | ', $searches) : 'none') . "\n"
            . 'MESSAGE: ' . mb_substr($line($words), 0, self::WORDS_MAX);
        return [[
            ['role' => 'system', 'content' => self::SYSTEM . 'Lists: ' . ListBounds::words(self::BOUNDS) . '; each question at most '
                . Assignment::MAX_OPTIONS . ' options.'],
            ['role' => 'user', 'content' => $user],
        ], ['model' => $this->model] + ($maxTokens > 0 ? ['max_tokens' => $maxTokens] : [])];
    }

    /** The output schema of the call, each list given its bound (its worst cost counts it). @return array<string, mixed> */
    public static function schema(): array
    {
        return ListBounds::schema(self::SCHEMA, self::BOUNDS);
    }

    /**
     * The model's answer, cleaned: a handling it does not know is a note; only a change touches parts, and only a change to what
     * counts or where asks; each question one line with 2 to 4 distinct options (one with fewer is dropped), at most three, ids
     * q1, q2, q3 in order; the language a two-letter code, '' when it gives none.
     *
     * @param array<string, mixed> $a
     * @return array{handling: string, touches: list<string>, questions: list<array{id: string, text: string, options: list<string>}>, language: string}
     */
    public static function cleaned(array $a): array
    {
        $text = static fn(mixed $v, int $max): string => is_scalar($v) ? Assumptions::shorten(trim((string) preg_replace('/\s+/u', ' ', (string) $v)), $max) : '';
        $handling = in_array($a['handling'] ?? null, self::HANDLINGS, true) ? (string) $a['handling'] : self::NOTE;
        $touches = $handling === self::CHANGE
            ? array_values(array_unique(array_filter(array_map('strval', is_array($a['touches'] ?? null) ? $a['touches'] : []), static fn(string $p): bool => in_array($p, self::PARTS, true))))
            : [];
        $questions = [];
        if ($handling === self::CHANGE && array_intersect($touches, ['what_counts', 'where']) !== []) {
            foreach (is_array($a['questions'] ?? null) ? $a['questions'] : [] as $q) {
                if (!is_array($q) || count($questions) >= self::BOUNDS['questions']) { continue; }
                $t = $text($q['text'] ?? '', 200);
                $seen = [];
                $options = [];
                foreach (is_array($q['options'] ?? null) ? $q['options'] : [] as $o) {
                    $o = $text($o, 160);
                    if ($o === '' || isset($seen[mb_strtolower($o)])) { continue; }
                    $seen[mb_strtolower($o)] = true;
                    $options[] = $o;
                }
                $options = array_slice($options, 0, Assignment::MAX_OPTIONS);
                if ($t === '' || count($options) < Assignment::MIN_OPTIONS) { continue; }
                $questions[] = ['id' => 'q' . (count($questions) + 1), 'text' => $t, 'options' => $options];
            }
        }
        $lang = is_string($a['language'] ?? null) ? strtolower(trim($a['language'])) : '';
        return ['handling' => $handling, 'touches' => $touches, 'questions' => $questions,
            'language' => preg_match('/^[a-z]{2}$/', $lang) === 1 ? $lang : ''];
    }
}
