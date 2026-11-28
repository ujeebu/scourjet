<?php
namespace App\Lib\Harvester\Campaign;

/**
 * What became of each row past the gate (PagePipeline: the rows its "scoring: N of M rows passed the gate" line counts), one fate
 * each, counted per page and per pass: stored, or why not. The row-loss audit of battery runs 1 and 2 (Fable, Sonnet) found 1,180,
 * 2,027 and 676 rows past the gate that were never stored and the events did not say why; every one now has its cause.
 *
 * Stored, or taken by a stored row:
 * - stored: a new row; stored_past_target: a new row of a page read and paid for, stored after the row target was met on it
 *   (the parked keep_accepted_rows);
 * - merged: merged into a row the search holds (it changed it); duplicate: the search holds it already and it added nothing
 *   (no loss); masked: stored cut, its page masks its name.
 * Not stored:
 * - row_check: the row check (the judge) left it out: another kind, another of the request's conditions, or made up;
 * - target_met: the row target was met on its page before it came (the rest of a page read and paid for);
 * - halted: the run was halted before it came;
 * - required_empty: its required identity is empty;
 * - named_only: its page only names it (no value of its own, no link to its own page): a lead, kept on the search to follow
 *   (LeadBook), not a row; nameless: no name, its own page linked: a lead that page completes;
 * - over_bound: past the pass's candidate bound and would not count (held as a lead, outside the requested range, or left);
 * - excluded: the person excluded it;
 * - fails_request: past the row target (keep_accepted_rows), its own values fail one of the request's checks (off its subject,
 *   another item, outside a range it names, a condition answered against: RowNormalizer::failsChecks); before the target such
 *   a row is stored and cut at the pass end, past it it is not stored.
 */
final class RowFates
{
    public const STORED = 'stored';
    public const STORED_PAST_TARGET = 'stored_past_target';
    public const MERGED = 'merged';
    public const DUPLICATE = 'duplicate';
    public const MASKED = 'masked';
    public const ROW_CHECK = 'row_check';
    public const TARGET_MET = 'target_met';
    public const HALTED = 'halted';
    public const REQUIRED_EMPTY = 'required_empty';
    public const NAMED_ONLY = 'named_only';
    public const NAMELESS = 'nameless';
    public const OVER_BOUND = 'over_bound';
    public const EXCLUDED = 'excluded';
    public const FAILS_REQUEST = 'fails_request';

    /** The fates of a row stored, or taken by a stored row, in the order they are said. */
    public const KEPT = [self::STORED, self::STORED_PAST_TARGET, self::MERGED, self::DUPLICATE, self::MASKED];
    /** The fates of a row not stored, in the order they are said. */
    public const LOST = [self::ROW_CHECK, self::TARGET_MET, self::FAILS_REQUEST, self::HALTED, self::REQUIRED_EMPTY, self::NAMED_ONLY, self::NAMELESS,
        self::OVER_BOUND, self::EXCLUDED];

    /** The provenance mark (kept in the stored row's source) of a row stored past the row target (the parked keep_accepted_rows). */
    public const PAST_TARGET = 'past_target';

    /** The progress line's start (ActivityFeed hides it: bookkeeping; the Log shows it as written). */
    public const LINE = 'rows past the gate: ';

    /** @var array<string, int> fate => rows */
    private array $counts = [];

    /** $n rows met $fate. */
    public function note(string $fate, int $n = 1): void
    {
        if (!in_array($fate, [...self::KEPT, ...self::LOST], true)) { throw new \InvalidArgumentException("no row fate $fate"); }
        if ($n > 0) { $this->counts[$fate] = ($this->counts[$fate] ?? 0) + $n; }
    }

    /** The fate of what a row sink answered (RowSink::upsert) for a row it was handed. */
    public static function ofUpsert(string $result, bool $pastTarget = false): string
    {
        return match ($result) {
            'inserted' => $pastTarget ? self::STORED_PAST_TARGET : self::STORED,
            'merged' => self::MERGED,
            'excluded' => self::EXCLUDED,
            'halted' => self::HALTED,
            default => self::DUPLICATE,
        };
    }

    public function add(self $other): void
    {
        foreach ($other->counts as $fate => $n) { $this->note($fate, $n); }
    }

    public function total(): int { return array_sum($this->counts); }

    public function count(string $fate): int { return $this->counts[$fate] ?? 0; }

    /** Rows past the gate never stored nor taken by a stored row. */
    public function lost(): int
    {
        return array_sum(array_intersect_key($this->counts, array_flip(self::LOST)));
    }

    /** Every row stored new before the row target (none past it, none merged, none a duplicate, none lost): the page's line says nothing more. */
    public function allNew(): bool
    {
        return $this->total() === $this->count(self::STORED);
    }

    /**
     * The counts, as the pass's summary (retrospective.row_fates) and the planning log's pass_end keep them: passed_gate,
     * every fate met (in KEPT then LOST order), and not_stored, the lost ones' sum. Empty when no row passed the gate.
     *
     * @return array<string, int>
     */
    public function summary(): array
    {
        if ($this->total() === 0) { return []; }
        $out = ['passed_gate' => $this->total()];
        foreach ([...self::KEPT, ...self::LOST] as $f) {
            if (($this->counts[$f] ?? 0) > 0) { $out[$f] = $this->counts[$f]; }
        }
        return $out + ['not_stored' => $this->lost()];
    }

    /**
     * The page's line: "rows past the gate: 30; stored 12, merged 3, duplicate 2; not stored: target_met 8, named_only 5".
     * Each fate as "<fate> <n>", the kept ones first, then the lost ones.
     */
    public function line(): string
    {
        $part = fn(array $fates): string => implode(', ', array_map(fn(string $f): string => $f . ' ' . $this->counts[$f],
            array_values(array_filter($fates, fn(string $f): bool => ($this->counts[$f] ?? 0) > 0))));
        $kept = $part(self::KEPT);
        $lost = $part(self::LOST);
        return self::LINE . $this->total() . ($kept !== '' ? '; ' . $kept : '') . ($lost !== '' ? '; not stored: ' . $lost : '');
    }

    /**
     * A page's line read back (line()): fate => rows, with passed_gate and not_stored; null when $message is no such line.
     *
     * @return ?array<string, int>
     */
    public static function parse(string $message): ?array
    {
        if (preg_match('/^' . preg_quote(self::LINE, '/') . '(\d+)(?:;|$)/', $message, $m) !== 1) { return null; }
        $f = new self();
        preg_match_all('/\b([a-z_]+) (\d+)\b/', substr($message, strlen(self::LINE) + strlen($m[1])), $all, PREG_SET_ORDER);
        foreach ($all as [, $fate, $n]) {
            if (in_array($fate, [...self::KEPT, ...self::LOST], true)) { $f->note($fate, (int) $n); }
        }
        return ['passed_gate' => (int) $m[1]] + array_diff_key($f->summary(), ['passed_gate' => true]) + ['not_stored' => $f->lost()];
    }
}
