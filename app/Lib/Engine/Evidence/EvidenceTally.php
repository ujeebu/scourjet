<?php

declare(strict_types=1);

namespace App\Lib\Engine\Evidence;

/**
 * What the evidence gate did in a pass, per column: the values kept on the page they cite, re-cited to another page read for
 * their row, dropped (not on their page: the cell left empty) and not checked (their page not kept, a yes or a no), with the
 * first value dropped as the column's example; and the rows dropped because their name is not on their page. Each column's
 * first drop, and the first row dropped, is said once in the run's events (notices()); the pass's summary keeps the counts
 * (summary()) and its end says them in one line (line()).
 */
final class EvidenceTally
{
    /** @var array<string, array{kept: int, recited: int, dropped: int, unchecked: int, example?: array{value: string, url: string}}> */
    private array $columns = [];
    private int $rowsDropped = 0;
    /** @var ?array{column: string, value: string, of: string} the first value said of another entry (the entity check) */
    private ?array $otherExample = null;
    /** @var ?array{name: string, url: string} */
    private ?array $rowExample = null;

    /**
     * One listing's verdict counted (EvidenceGate::check()'s, after any re-citing on the stored row), and what to say of it now:
     * a column's first drop, the first row dropped.
     *
     * @param array{kept: array<string, string>, recited: array<string, string>, dropped: array<string, string>, unchecked: array<string, string>, identity: bool} $verdict
     * @param array<string, mixed> $values the listing's values as read (the examples)
     * @return list<string> the notices to record
     */
    public function note(array $verdict, array $values, ?string $identity): array
    {
        $say = [];
        // A row dropped for its name counts as a row, its values as none of the columns'.
        foreach ($verdict['identity'] ? [] : ['kept', 'recited', 'dropped', 'unchecked'] as $what) {
            foreach (array_keys($verdict[$what]) as $col) {
                $col = (string) $col;
                $this->columns[$col] ??= ['kept' => 0, 'recited' => 0, 'dropped' => 0, 'unchecked' => 0];
                if ($what === 'dropped' && isset($verdict['other'][$col])) { continue; }   // said of another entry: counted apart
                $this->columns[$col][$what]++;
            }
        }
        if ($verdict['identity']) {
            $this->rowsDropped++;
            if ($this->rowExample === null && $identity !== null) {
                $key = (string) ($verdict['dropped'][$identity] ?? '');
                $this->rowExample = ['name' => self::short($values[$identity] ?? ''), 'url' => EvidencePages::urlOf($key)];
                $say[] = 'A row whose ' . $identity . ' is not on its page is dropped, as a row without its name is (dropped: not on its page): e.g. "'
                    . $this->rowExample['name'] . '" on ' . self::where($key);
            }
            return $say;
        }
        // Said of another entry on its page (the entity check, model_entity_check): counted apart, said once with its example.
        foreach ((array) ($verdict['other'] ?? []) as $col => $of) {
            $col = (string) $col;
            $this->columns[$col]['other'] = ($this->columns[$col]['other'] ?? 0) + 1;
            if ($this->otherExample !== null) { continue; }
            $this->otherExample = ['column' => $col, 'value' => self::short($values[$col] ?? ''), 'of' => self::short($of)];
            $say[] = $col . ': a value its page says of another entry is not kept for this one (said of another entry): e.g. "' . $this->otherExample['value'] . '", said of "'
                . $this->otherExample['of'] . '"';
        }
        foreach ($verdict['dropped'] as $col => $key) {
            $col = (string) $col;
            if (isset($verdict['other'][$col])) { continue; }   // said apart above
            if (isset($this->columns[$col]['example'])) { continue; }
            $this->columns[$col]['example'] = ['value' => self::short($values[$col] ?? ''), 'url' => EvidencePages::urlOf((string) $key)];
            $say[] = $col . ': a value not on the page it cites is dropped, its cell left empty (dropped: not on its page): e.g. "'
                . $this->columns[$col]['example']['value'] . '" on ' . self::where((string) $key);
        }
        return $say;
    }

    /** Whether the gate checked anything this pass. */
    public function any(): bool
    {
        return $this->columns !== [] || $this->rowsDropped > 0;
    }

    /** @return array{columns: array<string, array<string, mixed>>, rows_dropped: int, row_example?: array{name: string, url: string}} */
    public function summary(): array
    {
        return ['columns' => $this->columns, 'rows_dropped' => $this->rowsDropped] + ($this->rowExample !== null ? ['row_example' => $this->rowExample] : []);
    }

    /** The pass's numbers in one line ('' when the gate dropped and re-cited nothing). */
    public function line(): string
    {
        $dropped = array_filter(array_map(static fn(array $c): int => $c['dropped'], $this->columns));
        $recited = array_sum(array_map(static fn(array $c): int => $c['recited'], $this->columns));
        $other = array_sum(array_map(static fn(array $c): int => (int) ($c['other'] ?? 0), $this->columns));
        if ($dropped === [] && $recited === 0 && $this->rowsDropped === 0 && $other === 0) { return ''; }
        arsort($dropped);
        $parts = [];
        if ($dropped !== []) {
            $parts[] = array_sum($dropped) . ' ' . (array_sum($dropped) === 1 ? 'value' : 'values') . ' dropped, not on the page they cite ('
                . implode(', ', array_map(static fn(string $c, int $n): string => "$c $n", array_keys($dropped), $dropped)) . ')';
        }
        if ($recited > 0) { $parts[] = $recited . ' cited to another page read for their row'; }
        if ($other > 0) { $parts[] = $other . ' said of another entry on their page, not kept for this one'; }
        if ($this->rowsDropped > 0) { $parts[] = $this->rowsDropped . ' ' . ($this->rowsDropped === 1 ? 'row' : 'rows') . ' dropped, their name not on their page'; }
        return 'Every value kept is on the page it cites: ' . implode('; ', $parts);
    }

    private static function short(mixed $v): string
    {
        $s = is_scalar($v) ? trim((string) $v) : '';
        return mb_strlen($s) > 80 ? rtrim(mb_substr($s, 0, 77)) . '...' : $s;
    }

    /** A source as the Log names it: a page by its host, a provider's record as the provider's. */
    private static function where(string $key): string
    {
        $url = EvidencePages::urlOf($key);
        if ($url === '') { return 'no page'; }
        if (Words::isMaps($url)) { return 'its Maps place'; }
        $h = (string) preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));
        if (EvidencePages::isRecord($key)) { return 'its search result' . ($h !== '' ? ' (' . $h . ')' : ''); }
        return $h !== '' ? $h : $url;
    }
}
