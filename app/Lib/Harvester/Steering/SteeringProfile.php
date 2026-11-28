<?php
namespace App\Lib\Harvester\Steering;

final class SteeringProfile
{
    /** Most of the person's own notes the judge reads (newest last), as written. */
    public const MAX_NOTES = 5;

    /**
     * @param list<array<string,mixed>> $excludeRules each {field, equals|contains}
     * @param list<array<string,mixed>> $positives
     * @param list<array<string,mixed>> $negatives
     * @param list<array<string,mixed>> $reextractRules each {field, equals?, contains?, note?}
     * @param list<string> $notes the person's own steering notes as written, newest last: read from the notes store
     *   (SteeringNotes, beside the profile) for the pass and the checks that read them (withNotes()), never stored here
     * @param list<array<string,mixed>> $droppedRules rules the interpreter wrote on a column the search does not have (onColumns()): kept to say so, never applied
     */
    public function __construct(
        public readonly string $guidance = '',
        public readonly array $excludeRules = [],
        public readonly array $positives = [],
        public readonly array $negatives = [],
        public readonly array $reextractRules = [],
        public readonly array $notes = [],
        public readonly array $droppedRules = [],
    ) {}

    public static function empty(): self { return new self(); }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(
            guidance: (string) ($a['guidance'] ?? ''),
            excludeRules: array_values((array) ($a['exclude_rules'] ?? [])),
            positives: array_values((array) ($a['positives'] ?? [])),
            negatives: array_values((array) ($a['negatives'] ?? [])),
            reextractRules: array_values((array) ($a['reextract_rules'] ?? [])),
            droppedRules: array_values(array_filter((array) ($a['dropped_rules'] ?? []), 'is_array')),
        );
    }

    /**
     * @return array<string,mixed> the profile as stored: never the notes (the store keeps them beside it, under `notes`, as
     * SteeringNotes' records); a profile with no dropped rule as it always was
     */
    public function toArray(): array
    {
        return [
            'guidance' => $this->guidance,
            'exclude_rules' => $this->excludeRules,
            'positives' => $this->positives,
            'negatives' => $this->negatives,
            'reextract_rules' => $this->reextractRules,
        ] + ($this->droppedRules !== [] ? ['dropped_rules' => $this->droppedRules] : []);
    }

    /**
     * What the row judge applies: the interpreter's guidance and examples, and the person's own
     * notes as written, apart from them (only when there is one: a profile without notes gives the
     * judge what it always did).
     *
     * @return array{guidance:string,positives:list<array>,negatives:list<array>,notes?:list<string>}
     */
    public function judgeContext(): array
    {
        return ['guidance' => $this->guidance, 'positives' => $this->positives, 'negatives' => $this->negatives]
            + ($this->notes !== [] ? ['notes' => $this->notes] : []);
    }

    /** True if there's learned preference an LLM judge could apply (vs just hard rules). */
    public function hasSoftContext(): bool
    {
        return $this->guidance !== '' || $this->positives !== [] || $this->negatives !== [] || $this->notes !== [];
    }

    /** @param array<string,mixed> $data */
    public function shouldExclude(array $data): bool
    {
        foreach ($this->excludeRules as $rule) {
            $field = $rule['field'] ?? null;
            if ($field === null) { continue; }
            $val = (string) ($data[$field] ?? '');
            if (isset($rule['equals']) && mb_strtolower($val) === mb_strtolower((string) $rule['equals'])) { return true; }
            if (isset($rule['contains']) && $rule['contains'] !== '' && str_contains(mb_strtolower($val), mb_strtolower((string) $rule['contains']))) { return true; }
        }
        return false;
    }

    /**
     * This profile with the person's notes as written (the notes store's texts, oldest first; the latest MAX_NOTES kept),
     * apart from the interpreter's guidance, so the judge and the checks read the person's own words. Never stored.
     *
     * @param list<string> $texts
     */
    public function withNotes(array $texts): self
    {
        $notes = array_values(array_filter(array_map(static fn($t): string => is_scalar($t) ? trim((string) $t) : '', $texts), 'strlen'));
        $notes = array_slice(array_values(array_unique(array_reverse($notes))), 0, self::MAX_NOTES);
        return new self($this->guidance, $this->excludeRules, $this->positives, $this->negatives, $this->reextractRules, array_reverse($notes), $this->droppedRules);
    }

    /**
     * The search's steering as a pass and its checks read it: the profile as saved, the person's notes from the notes store
     * beside it (Repository\SteeringNotesStore, when the store keeps them), and only the rules a column of the search can
     * apply (onColumns(); none given: all).
     *
     * @param list<string> $columns
     */
    public static function forPass(?\App\Lib\Harvester\Repository\SteeringProfileRepository $store, string $datasetId, array $columns = []): self
    {
        $p = $store?->find($datasetId) ?? self::empty();
        if ($store instanceof \App\Lib\Harvester\Repository\SteeringNotesStore) {
            $p = $p->withNotes(SteeringNotes::texts($store->notes($datasetId)));
        }
        return $p->onColumns($columns);
    }

    /** The interpreter's new profile carries what it does not write itself: the person's notes and the rules dropped before. */
    public function carrying(self $prior): self
    {
        return new self($this->guidance, $this->excludeRules, $this->positives, $this->negatives, $this->reextractRules,
            $prior->notes, self::uniqueRules([...$prior->droppedRules, ...$this->droppedRules]));
    }

    /**
     * The profile with only the rules a column of the search can apply: an exclude or re-extract
     * rule naming a field the search does not have (the interpreter wrote "company_type" for a
     * search with no such column) is dropped, kept in droppedRules to be said, never applied: it
     * would check an empty value and never fire. No columns given: unchanged.
     *
     * @param list<string> $columns the search's column names
     */
    public function onColumns(array $columns): self
    {
        if ($columns === []) { return $this; }
        $have = array_fill_keys(array_map('strval', $columns), true);
        // A rule dropped before comes back once its column is the search's (a column added in Setup).
        $lists = ['exclude_rules' => $this->excludeRules, 'reextract_rules' => $this->reextractRules];
        $dropped = [];
        foreach ($this->droppedRules as $r) {
            $field = (string) ($r['field'] ?? '');
            $list = (string) ($r['_list'] ?? 'exclude_rules');
            if ($field !== '' && isset($have[$field]) && isset($lists[$list])) {
                $back = array_diff_key($r, ['_list' => 1]);
                if (!in_array($back, $lists[$list], false)) { $lists[$list][] = $back; }
                continue;
            }
            $dropped[] = $r;
        }
        foreach ($lists as $list => $rules) {
            $kept = [];
            foreach ($rules as $r) {
                $field = is_array($r) ? (string) ($r['field'] ?? '') : '';
                if ($field !== '' && !isset($have[$field])) { $dropped[] = ['_list' => $list] + $r; continue; }
                $kept[] = $r;
            }
            $lists[$list] = $kept;
        }
        return new self($this->guidance, $lists['exclude_rules'], $this->positives, $this->negatives, $lists['reextract_rules'], $this->notes, self::uniqueRules($dropped));
    }

    /**
     * The rules this profile dropped that $before had not, in plain words for the person, or ''.
     * ("2 rules of your note name columns this search doesn't have (company_type, company_description),
     * so they were left out. The AI that judges rows still reads your note.")
     */
    public function droppedSaid(self $before): string
    {
        $key = static fn(array $r): string => (string) json_encode(array_diff_key($r, ['_list' => 1]));
        $seen = array_map($key, $before->droppedRules);
        $new = array_values(array_filter($this->droppedRules, static fn(array $r): bool => !in_array($key($r), $seen, true)));
        if ($new === []) { return ''; }
        $fields = array_values(array_unique(array_map(static fn(array $r): string => (string) ($r['field'] ?? ''), $new)));
        $n = count($new);
        return ($n === 1 ? '1 rule of your note names a column' : "$n rules of your note name columns")
            . " this search doesn't have (" . implode(', ', $fields) . "), so " . ($n === 1 ? 'it was' : 'they were')
            . ' left out. The AI that judges rows still reads your note.';
    }

    /** @param list<array<string,mixed>> $rules @return list<array<string,mixed>> */
    private static function uniqueRules(array $rules): array
    {
        $out = [];
        foreach ($rules as $r) { if (is_array($r)) { $out[(string) json_encode(array_diff_key($r, ['_list' => 1]))] = $r; } }
        return array_values($out);
    }
}
