<?php
namespace App\Lib\Harvester\Steering;

use App\Lib\Harvester\Llm\ListBounds;

/**
 * A person's change to a search's plan, as read (ChangeInterpreter): what it does to the request, what one row is ($kind),
 * what makes a row count ($criteria), the place ($where), the columns, the searches and the site searches. Nothing here
 * changes the plan: it is what a preview shows and an Apply makes (Service\PlanChange).
 *
 * A part that stays is null. The request and the row's kind are never empty; the criteria and the place may be ('' : none
 * stated, anywhere). The searches and the site searches are named by their number in the lists the reading was told (0 first),
 * never by text, so a reading never names a search the plan does not have (preflight C22). $conditions are the request's
 * conditions the change touches, in the person's terms, kept only with a new request. $rowsOnly: the change is only about
 * which rows to keep (nothing in the plan changes); $why says why nothing changes, when nothing does. $capped: the lists the
 * answer filled to their bound (BOUNDS), so the reading may hold fewer than the change asked for: never cut silently.
 */
final class ChangeReading
{
    /** The most entries each list keeps, as the model is told (ListBounds): the searches added are text, so fewer of them fit the answer's room. */
    public const BOUNDS = ['conditions' => 10, 'columns_add' => 20, 'columns_remove' => 20, 'searches_drop' => 60, 'searches_add' => 20, 'site_searches_drop' => 20];

    /** The longest request kept, in characters. */
    public const REQUEST_MAX = 300;

    /** The longest of any other text kept, in characters. */
    public const TEXT_MAX = 200;

    /** The longest what makes a row count kept, in characters: a reading's own words with the person's choices (Assignment::MAX_CRITERIA). */
    public const CRITERIA_MAX = \App\Lib\Harvester\Understanding\Assignment::MAX_CRITERIA;

    /**
     * @param list<string> $columnsAdd
     * @param list<string> $columnsRemove
     * @param list<int> $searchesDrop
     * @param list<string> $searchesAdd
     * @param list<int> $siteSearchesDrop
     * @param list<array{what: string, before: string, after: string}> $conditions the request's conditions the change touches, in the person's terms
     * @param list<string> $capped the lists (BOUNDS' keys) whose answer reached its bound: their distinct entries, before the plan held them
     */
    public function __construct(
        public readonly ?string $request,
        public readonly ?string $kind,
        public readonly ?string $criteria,
        public readonly ?string $where,
        public readonly array $columnsAdd,
        public readonly array $columnsRemove,
        public readonly array $searchesDrop,
        public readonly array $searchesAdd,
        public readonly array $siteSearchesDrop,
        public readonly bool $rowsOnly,
        public readonly string $why,
        public readonly array $conditions,
        public readonly array $capped = [],
    ) {}

    /**
     * The model's answer (ChangeInterpreter::schema()'s shape, or toArray()'s), cleaned: a part whose `changed` is not true is null,
     * as is an empty request or row kind; text trimmed, its spaces as one and capped (the request at REQUEST_MAX, the rest at
     * TEXT_MAX); lists without empty or repeated entries, kept to BOUNDS; a condition only with a name and a before and after
     * that differ, and only with a new request; rows only only when nothing in the plan changes. Given the plan it was read
     * against ($context: ChangeInterpreter::read's), held to that plan first (within()), so an answer that says rows only and
     * repeats what the plan has is still rows only. A list is capped when its distinct entries (its repeats are no cut) reach
     * its bound, counted before the plan holds them, or when the reading read back says so.
     *
     * @param array<string, mixed> $a
     * @param array{request?: string, row?: string, criteria?: string, where?: string, columns?: list<string>, searches?: list<string>, site_searches?: list<string>}|null $context
     */
    public static function fromArray(array $a, ?array $context = null): self
    {
        $part = static function (string $key, int $max, bool $mayBeEmpty) use ($a): ?string {
            $p = $a[$key] ?? null;
            if (!is_array($p) || ($p['changed'] ?? false) !== true) { return null; }
            $after = self::text($p['after'] ?? '', $max);
            return $after === '' && !$mayBeEmpty ? null : $after;
        };
        $parts = ['request' => $part('request', self::REQUEST_MAX, false), 'row' => $part('row_kind', self::TEXT_MAX, false),
            'criteria' => $part('row_criteria', self::CRITERIA_MAX, true), 'where' => $part('where', self::TEXT_MAX, true)];
        $texts = static fn(string $key): array => array_values(array_filter(array_map(static fn($s): string => self::text($s, self::TEXT_MAX), self::list($a[$key] ?? [])),
            static fn(string $s): bool => $s !== ''));
        $numbers = static fn(string $key): array => array_values(array_unique(array_map('intval', array_filter(self::list($a[$key] ?? []),
            static fn($n): bool => is_int($n) ? $n >= 0 : is_string($n) && ctype_digit($n)))));
        $lists = ['conditions' => self::conditions(self::list($a['conditions'] ?? [])), 'columns_add' => $texts('columns_add'), 'columns_remove' => $texts('columns_remove'),
            'searches_drop' => $numbers('searches_drop'), 'searches_add' => $texts('searches_add'), 'site_searches_drop' => $numbers('site_searches_drop')];
        // Each list without its repeats (no bound yet): a list whose distinct entries reach its bound was cut, or may have been.
        [$lists] = ListBounds::cut($lists, array_map(static fn(int $max): int => PHP_INT_MAX, self::BOUNDS));
        $said = array_filter(self::list($a['capped'] ?? []), 'is_string');
        $capped = array_keys(array_filter(self::BOUNDS, static fn(int $max, string $k): bool => count($lists[$k]) >= $max || in_array($k, $said, true), ARRAY_FILTER_USE_BOTH));
        if ($context !== null) { [$parts, $lists] = self::held($parts, $lists, $context); }
        if ($parts['request'] === null) {
            $lists['conditions'] = [];
            $capped = array_values(array_diff($capped, ['conditions']));
        }
        [$lists] = ListBounds::cut($lists, self::BOUNDS);
        $r = new self($parts['request'], $parts['row'], $parts['criteria'], $parts['where'], $lists['columns_add'], $lists['columns_remove'],
            $lists['searches_drop'], $lists['searches_add'], $lists['site_searches_drop'], false, self::text($a['unchanged_why'] ?? '', self::TEXT_MAX),
            $lists['conditions'], $capped);
        return ($a['rows_only'] ?? false) === true && $r->isEmpty()
            ? new self(null, null, null, null, [], [], [], [], [], true, $r->why, [], $capped) : $r;
    }

    /**
     * This reading held to the plan it was told ($context: ChangeInterpreter::read's): a part that says what the plan already has
     * stays (null); a column removed only when the plan has it, as the plan spells it; a column or a search added only when the
     * plan has none like it; a search or a site search dropped only by a number the plan's lists have.
     *
     * @param array{request?: string, row?: string, criteria?: string, where?: string, columns?: list<string>, searches?: list<string>, site_searches?: list<string>} $context
     */
    public function within(array $context): self
    {
        return self::fromArray($this->toArray(), $context);
    }

    /** True when nothing in the plan changes. */
    public function isEmpty(): bool
    {
        return $this->request === null && $this->kind === null && $this->criteria === null && $this->where === null && $this->columnsAdd === []
            && $this->columnsRemove === [] && $this->searchesDrop === [] && $this->searchesAdd === [] && $this->siteSearchesDrop === [];
    }

    /** The reading in the answer's own shape (ChangeInterpreter::schema()) and the lists it capped, as kept and read back by fromArray(). @return array<string, mixed> */
    public function toArray(): array
    {
        $part = static fn(?string $v): array => ['changed' => $v !== null, 'after' => $v ?? ''];
        return ['request' => $part($this->request), 'row_kind' => $part($this->kind), 'row_criteria' => $part($this->criteria), 'where' => $part($this->where),
            'conditions' => $this->conditions, 'columns_add' => $this->columnsAdd, 'columns_remove' => $this->columnsRemove, 'searches_drop' => $this->searchesDrop,
            'searches_add' => $this->searchesAdd, 'site_searches_drop' => $this->siteSearchesDrop, 'rows_only' => $this->rowsOnly, 'unchanged_why' => $this->why,
            'capped' => $this->capped];
    }

    /**
     * The conditions of an answer, cleaned: each with a name, its before and after different, one per name.
     * @param list<mixed> $list @return list<array{what: string, before: string, after: string}>
     */
    private static function conditions(array $list): array
    {
        $out = [];
        foreach ($list as $c) {
            if (!is_array($c)) { continue; }
            $c = ['what' => self::text($c['what'] ?? '', self::TEXT_MAX), 'before' => self::text($c['before'] ?? '', self::TEXT_MAX), 'after' => self::text($c['after'] ?? '', self::TEXT_MAX)];
            if ($c['what'] === '' || self::same($c['before'], $c['after']) || isset($out[self::key($c['what'])])) { continue; }
            $out[self::key($c['what'])] = $c;
        }
        return array_values($out);
    }

    /**
     * Parts and lists held to the plan $context (within()). @param array<string, ?string> $parts @param array<string, list<mixed>> $lists
     * @return array{0: array<string, ?string>, 1: array<string, list<mixed>>}
     */
    private static function held(array $parts, array $lists, array $context): array
    {
        foreach ($parts as $key => $v) {
            if ($v !== null && self::same($v, self::text($context[$key] ?? '', PHP_INT_MAX))) { $parts[$key] = null; }
        }
        $columns = [];
        foreach (self::list($context['columns'] ?? []) as $c) { $columns[self::key($c)] ??= self::text($c, PHP_INT_MAX); }
        $searches = array_map(self::key(...), self::list($context['searches'] ?? []));
        [$plan, $sites] = [count($searches), count(self::list($context['site_searches'] ?? []))];
        $lists['columns_add'] = array_values(array_filter($lists['columns_add'], static fn(string $c): bool => !isset($columns[self::key($c)])));
        $lists['columns_remove'] = array_values(array_unique(array_filter(array_map(static fn(string $c): ?string => $columns[self::key($c)] ?? null, $lists['columns_remove']),
            static fn(?string $c): bool => $c !== null)));
        $lists['searches_drop'] = array_values(array_filter($lists['searches_drop'], static fn(int $i): bool => $i < $plan));
        $lists['searches_add'] = array_values(array_filter($lists['searches_add'], static fn(string $q): bool => !in_array(self::key($q), $searches, true)));
        $lists['site_searches_drop'] = array_values(array_filter($lists['site_searches_drop'], static fn(int $i): bool => $i < $sites));
        return [$parts, $lists];
    }

    /** $v as one line of text: trimmed, its spaces as one, at most $max characters ('' for what is not text). */
    private static function text(mixed $v, int $max): string
    {
        if (!is_string($v)) { return ''; }
        $t = trim((string) preg_replace('/\s+/u', ' ', $v));
        if (mb_strlen($t) <= $max) { return $t; }
        // Cut where a word ends, never inside one ("... into m"): the last space within the room, when there is one past its middle.
        $cut = mb_substr($t, 0, $max);
        $at = mb_strrpos($cut, ' ');
        return rtrim($at !== false && $at > $max / 2 ? mb_substr($cut, 0, $at) : $cut, ' ,;:');
    }

    /** $v's entries in order, as the interpreter numbers them (none when it is not a list). @return list<mixed> */
    private static function list(mixed $v): array
    {
        return is_array($v) ? array_values($v) : [];
    }

    /** $v as compared: one line, without case. */
    private static function key(mixed $v): string
    {
        return mb_strtolower(self::text($v, PHP_INT_MAX));
    }

    private static function same(string $a, string $b): bool
    {
        return self::key($a) === self::key($b);
    }
}
