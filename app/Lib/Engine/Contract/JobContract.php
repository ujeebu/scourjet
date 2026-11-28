<?php

declare(strict_types=1);

namespace App\Lib\Engine\Contract;

use App\Lib\Harvester\Understanding\Assignment;

/** What a search is, typed, before anything runs (spec 6.1). */
final class JobContract
{
    /**
     * @param list<string> $qualifiers
     * @param list<Condition> $conditions
     * @param list<ColumnSpec> $columns
     * @param list<string> $languages
     * @param string $region ISO 3166 alpha-2 (upper case), the hint national phone numbers are read with; '' when unknown
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $qualifiers,
        public readonly array $conditions,
        public readonly ?RelationSpec $relation,
        public readonly array $columns,
        public readonly string $place,
        public readonly array $languages,
        public readonly int $targetRows,
        public readonly bool $findAll = false,
        public readonly ?string $refresh = null,
        public readonly string $region = '',
    ) {}

    /**
     * @param list<ColumnSpec> $columns
     * @param list<string> $languages
     * @param string|null $region ISO 3166 alpha-2; null resolves it from the place (Region::fromPlace)
     */
    public static function fromAssignment(Assignment $a, array $columns, string $place, array $languages, int $targetRows, ?string $region = null): self
    {
        $criteria = trim($a->criteria);
        return new self(
            kind: $a->kind,
            qualifiers: $criteria === '' ? [] : [$criteria],
            conditions: [],
            relation: trim($a->relation) === '' ? null : new RelationSpec($a->relation, $a->direction, $a->subject),
            columns: $columns,
            place: $place,
            languages: $languages,
            targetRows: $targetRows,
            region: $region !== null ? strtoupper(trim($region)) : Region::fromPlace($place, $languages),
        );
    }

    /** @return list<string> the problems, each a plain sentence; empty when the contract can run */
    public function errors(): array
    {
        $errors = [];
        if (trim($this->kind) === '') {
            $errors[] = 'Say what one row is, for example a kind of company or place.';
        }
        if ($this->columns === []) {
            $errors[] = 'Add at least one column to fill.';
        }
        foreach ($this->columns as $c) {
            if (!in_array($c->type, ColumnSpec::TYPES, true)) {
                $errors[] = 'The column ' . $c->name . ' has a type the engine does not know: ' . $c->type . '.';
            }
        }
        if ($this->relation !== null && !in_array($this->relation->direction, RelationSpec::DIRECTIONS, true)) {
            $errors[] = 'The relation ' . $this->relation->word . ' has a direction the engine does not know: ' . $this->relation->direction . '.';
        }
        if ($this->region !== '' && ($this->region !== strtoupper($this->region) || !Region::valid($this->region))) {
            $errors[] = 'The region ' . $this->region . ' is not a two-letter country code the engine knows.';
        }
        $types = array_map(fn (ColumnSpec $c) => $c->type, $this->columns);
        if (in_array('person', $types, true) && !in_array('role', $types, true)) {
            $errors[] = 'A person column needs a role column beside it, so each person is listed with their role.';
        }
        return $errors;
    }

    /**
     * @return list<string> the names of the columns about a person (typed person or role, flagged, or named with a
     *         person word: PersonGuard); the graph never stores them and they give no hard key
     */
    public function personColumns(?PersonGuard $guard = null): array
    {
        $guard ??= PersonGuard::default();
        $names = [];
        foreach ($this->columns as $c) {
            if ($guard->isPersonColumn($c)) {
                $names[] = $c->name;
            }
        }
        return $names;
    }

    /** @return list<ColumnSpec> the allowlist of the shared graph: the columns not about a person */
    public function graphColumns(?PersonGuard $guard = null): array
    {
        $guard ??= PersonGuard::default();
        return array_values(array_filter($this->columns, static fn (ColumnSpec $c): bool => !$guard->isPersonColumn($c)));
    }

    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'qualifiers' => $this->qualifiers,
            'conditions' => array_map(fn (Condition $c) => $c->toArray(), $this->conditions),
            'relation' => $this->relation?->toArray(),
            'columns' => array_map(fn (ColumnSpec $c) => $c->toArray(), $this->columns),
            'place' => $this->place,
            'languages' => $this->languages,
            'target_rows' => $this->targetRows,
            'find_all' => $this->findAll,
            'refresh' => $this->refresh,
            'region' => $this->region,
        ];
    }

    public static function fromArray(array $a): self
    {
        $list = fn ($v) => is_array($v) ? array_values($v) : [];
        return new self(
            kind: (string) ($a['kind'] ?? ''),
            qualifiers: array_map('strval', $list($a['qualifiers'] ?? [])),
            conditions: array_map(fn ($c) => Condition::fromArray((array) $c), $list($a['conditions'] ?? [])),
            relation: is_array($a['relation'] ?? null) ? RelationSpec::fromArray($a['relation']) : null,
            columns: array_map(fn ($c) => ColumnSpec::fromArray((array) $c), $list($a['columns'] ?? [])),
            place: (string) ($a['place'] ?? ''),
            languages: array_map('strval', $list($a['languages'] ?? [])),
            targetRows: (int) ($a['target_rows'] ?? 0),
            findAll: (bool) ($a['find_all'] ?? false),
            refresh: isset($a['refresh']) ? (string) $a['refresh'] : null,
            region: strtoupper(trim((string) ($a['region'] ?? ''))),
        );
    }
}
