<?php
namespace App\Lib\Harvester\Steering;

use App\Lib\Harvester\Llm\{ListBounds, Llm};

/**
 * A person's change to a search's plan, in their words, read in one AI call into what it does to the plan (ChangeReading): the
 * request, what one row is, what makes a row count, the place, the columns, the conditions and the searches. The model is told
 * the plan with each search and site search numbered, and names them by number only (preflight C22), so it never names one
 * the plan does not have; its answer is cleaned and held to that plan (ChangeReading::within).
 *
 * Unlike the steering note's reading (FeedbackInterpreter), which keeps the search's objective, this reading may change the
 * request, and only when the person asks to drop, add or change one of its conditions (spec item 3). Every call is a person's
 * action, metered and paid by its caller (Service\ChangeReader).
 */
final class ChangeInterpreter
{
    /** The longest change read, in characters (the command center's own limit). */
    public const WORDS_MAX = 2000;

    /** A part of the plan the change may leave as it is (changed false) or give a new text (after). */
    private const PART = ['type' => 'object', 'properties' => ['changed' => ['type' => 'boolean'], 'after' => ['type' => 'string']], 'required' => ['changed', 'after']];

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'request' => self::PART,
            'row_kind' => self::PART,
            'row_criteria' => self::PART,
            'where' => self::PART,
            'conditions' => ['type' => 'array', 'items' => ['type' => 'object',
                'properties' => ['what' => ['type' => 'string'], 'before' => ['type' => 'string'], 'after' => ['type' => 'string']], 'required' => ['what', 'before', 'after']]],
            'columns_add' => ['type' => 'array', 'items' => ['type' => 'string']],
            'columns_remove' => ['type' => 'array', 'items' => ['type' => 'string']],
            'searches_drop' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'searches_add' => ['type' => 'array', 'items' => ['type' => 'string']],
            'site_searches_drop' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'rows_only' => ['type' => 'boolean'],
            'unchanged_why' => ['type' => 'string'],
        ],
        'required' => ['request', 'row_kind', 'row_criteria', 'where', 'conditions', 'columns_add', 'columns_remove', 'searches_drop', 'searches_add',
            'site_searches_drop', 'rows_only', 'unchanged_why'],
    ];

    private const SYSTEM = 'You read a person\'s change to the plan of a web data search into what it does to that plan. You get the plan: its request '
        . '(REQUEST), what one row is (ONE ROW), what makes a row count (WHAT MAKES IT COUNT), the place it covers (WHERE), its columns, its searches '
        . 'and its site searches, each numbered in brackets, and its row cap; then the change, in the person\'s words (CHANGE). '
        . 'request: change it only when the person asks to drop, add or change one of its conditions, and then rewrite the whole request in their '
        . 'terms, keeping every other condition as it was. Never add a condition they did not ask for. '
        . 'conditions: each condition of the request the change drops, adds or changes, named in a few words (what), as the request had it (before, '
        . '"any" when it had none) and as it becomes (after; for a condition dropped, "any" and what it was about); none when the request stays. '
        . 'row_kind: change it only when the person asks for another kind of row. row_criteria: rewrite it only for the conditions the change touches. '
        . 'where: change it only when the person changes the place; after empty for anywhere. For each of request, row_kind, row_criteria and where: '
        . 'changed false and after empty when it stays as it is. '
        . 'columns_add: the columns the person asks for, each a short name. columns_remove: columns copied exactly from COLUMNS. Remove a column only '
        . 'when the person asks, or when its only purpose is a condition the change drops. '
        . 'searches_drop: drop a search only when it contradicts the changed request: it is built on a condition the change drops or changes (it '
        . 'names that condition), or it looks for what the change rules out. Give their numbers; keep every other search. '
        . 'searches_add: new searches to replace searches dropped (the same searches without the condition dropped, or with the condition '
        . 'changed), and, when the change narrows, widens or moves what counts or the place, the searches that find rows of the changed request '
        . 'the plan\'s own searches would miss, in the style and language of the plan\'s own, never one the plan has. '
        . 'site_searches_drop: the numbers of the site searches that contradict the changed request, by the same rule. '
        . 'Name searches, columns and site searches only from the lists given; searches and site searches by their number. '
        . 'The row cap is not changed here: a change only about how many rows changes nothing in the plan. '
        . 'rows_only: true, with the reason in unchanged_why, when the change is only about which rows to keep and changes nothing in the plan. '
        . 'unchanged_why: when nothing in the plan changes, why, in a few plain words (when the change is unclear, change nothing and say what is '
        . 'unclear); else empty. ';

    public function __construct(private readonly Llm $llm, private readonly string $model) {}

    /** The reading of a message after a run (SteerReader: a question, a note or a change, and what to ask first), on this AI and model. */
    public function steerReader(): SteerReader
    {
        return new SteerReader($this->llm, $this->model);
    }

    /**
     * The change $words read against the plan $context: what it does to the plan, held to that plan. $maxTokens: the answer's
     * output room (0: the client's own); a longer answer is cut and fails.
     *
     * @param array{request: string, row: string, criteria: string, where: string, columns: list<string>, searches: list<string>, site_searches: list<string>, rows_cap: int} $context
     */
    public function read(array $context, string $words, int $maxTokens = 0): ChangeReading
    {
        [$messages, $opts] = $this->call($context, $words, $maxTokens);
        return ChangeReading::fromArray($this->llm->extract(self::schema(), $messages, $opts), $context);
    }

    /**
     * The call read() makes: its messages and options (what a gate prices before it is sent).
     *
     * @param array{request: string, row: string, criteria: string, where: string, columns: list<string>, searches: list<string>, site_searches: list<string>, rows_cap: int} $context
     * @return array{0: list<array{role: string, content: string}>, 1: array<string, mixed>}
     */
    public function call(array $context, string $words, int $maxTokens = 0): array
    {
        $line = static fn(mixed $v): string => is_scalar($v) ? trim((string) preg_replace('/\s+/u', ' ', (string) $v)) : '';
        $or = static fn(mixed $v, string $none): string => $line($v) !== '' ? $line($v) : $none;
        $numbered = static function (string $title, mixed $list) use ($line): string {
            $list = is_array($list) ? array_values($list) : [];
            $lines = array_map(static fn(int $i, mixed $v): string => "[$i] " . $line($v), array_keys($list), $list);
            return $title . ' (' . count($list) . "):\n" . ($lines !== [] ? implode("\n", $lines) : 'none');
        };
        $columns = array_values(array_filter(array_map($line, is_array($context['columns'] ?? null) ? $context['columns'] : []), 'strlen'));
        $cap = (int) ($context['rows_cap'] ?? 0);
        $user = 'REQUEST: ' . $or($context['request'] ?? '', 'not stated') . "\n"
            . 'ONE ROW: ' . $or($context['row'] ?? '', 'not stated') . "\n"
            . 'WHAT MAKES IT COUNT: ' . $or($context['criteria'] ?? '', 'not stated') . "\n"
            . 'WHERE: ' . $or($context['where'] ?? '', 'anywhere') . "\n"
            . 'COLUMNS: ' . ($columns !== [] ? implode(', ', $columns) : 'none') . "\n"
            . $numbered('SEARCHES', $context['searches'] ?? []) . "\n"
            . $numbered('SITE SEARCHES', $context['site_searches'] ?? []) . "\n"
            . 'ROW CAP: ' . ($cap > 0 ? (string) $cap : 'none') . "\n"
            . 'CHANGE: ' . mb_substr($line($words), 0, self::WORDS_MAX);

        return [[
            ['role' => 'system', 'content' => self::SYSTEM . 'Lists: ' . ListBounds::words(ChangeReading::BOUNDS) . '.'],
            ['role' => 'user', 'content' => $user],
        ], ['model' => $this->model] + ($maxTokens > 0 ? ['max_tokens' => $maxTokens] : [])];
    }

    /** The output schema of the call, each list given its bound (its worst cost counts it). @return array<string, mixed> */
    public static function schema(): array
    {
        return ListBounds::schema(self::SCHEMA, ChangeReading::BOUNDS);
    }
}
