<?php
namespace App\Lib\Harvester\Steering;

use App\Lib\Harvester\Llm\Llm;

/**
 * The person's steering note read for the searches (relation_direction on): which of the plan's searches the note rules out,
 * and at most MAX_ADD new ones it calls for, in the language of the current searches. One call, made at the next pass's
 * start (ReviewWorkflow::noteToSearches) so a note reaches the searches the next pass runs, not only the row judge.
 */
final class NoteSearches
{
    /** The purpose its calls are recorded under. */
    public const PURPOSE = 'note_searches';
    /** Most searches one note adds. */
    public const MAX_ADD = 5;

    private const SCHEMA = ['type' => 'object', 'properties' => [
        'drop' => ['type' => 'array', 'items' => ['type' => 'string']],
        'add' => ['type' => 'array', 'items' => ['type' => 'string']],
        'why' => ['type' => 'string'],
    ], 'required' => ['drop', 'add', 'why']];

    private const SYSTEM = 'You apply a person\'s note about a web data search to its searches. You get what one row of the search is, the '
        . 'relation its rows are asked by when there is one, the person\'s notes (as written, newest last) and the searches of its plan. '
        . 'drop: the searches of the plan, copied exactly, that look for what the notes rule out (for rows the person does not want, or '
        . 'for the subject\'s own kind when the rows are its customers, users, buyers or leads); never a search the notes do not '
        . 'rule out. add: at most ' . self::MAX_ADD . ' new searches for what the notes ask for, of the row\'s kind, in the language of the '
        . 'current searches, never one the plan has. Both empty when the notes say nothing about what to search. why: a few plain words.';

    public function __construct(private readonly Llm $llm, private readonly string $model) {}

    /**
     * @param array{one_row_is?: string, relation?: array} $search
     * @param list<string> $notes
     * @param list<string> $queries the plan's searches
     * @return array{drop: list<string>, add: list<string>, why: string} drop: only searches the plan has; add: only new ones
     */
    public function read(string $objective, array $search, array $notes, array $queries): array
    {
        [$messages, $opts] = $this->call($objective, $search, $notes, $queries);
        $out = $this->llm->extract(self::SCHEMA, $messages, $opts);
        $have = array_fill_keys(array_map('strval', $queries), true);
        $drop = array_values(array_unique(array_filter(array_map('strval', (array) ($out['drop'] ?? [])), static fn(string $q): bool => isset($have[$q]))));
        $lower = array_fill_keys(array_map('mb_strtolower', array_keys($have)), true);
        $add = [];
        foreach ((array) ($out['add'] ?? []) as $q) {
            $q = trim((string) preg_replace('/\s+/u', ' ', is_scalar($q) ? (string) $q : ''));
            if ($q === '' || isset($lower[mb_strtolower($q)]) || in_array($q, $add, true)) { continue; }
            $add[] = mb_substr($q, 0, 200);
            if (count($add) >= self::MAX_ADD) { break; }
        }
        return ['drop' => $drop, 'add' => $add, 'why' => mb_substr(trim((string) ($out['why'] ?? '')), 0, 200)];
    }

    /**
     * The call read() makes (what a gate prices before it is sent).
     * @return array{0: list<array{role:string,content:string}>, 1: array<string,mixed>}
     */
    public function call(string $objective, array $search, array $notes, array $queries): array
    {
        $user = json_encode(['objective' => $objective, 'search' => array_filter($search, static fn($v): bool => $v !== '' && $v !== []),
            'notes' => array_values($notes), 'plan_searches' => array_values($queries)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        return [[['role' => 'system', 'content' => self::SYSTEM], ['role' => 'user', 'content' => (string) $user]], ['model' => $this->model]];
    }

    /** The output schema of the call. @return array<string,mixed> */
    public static function schema(): array { return self::SCHEMA; }
}
