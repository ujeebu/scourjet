<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Harvester\Row;

/**
 * What a pass has collected so far: the rows it inserted (in all and this round), how often each
 * field had a value, and the rows and deepest page per source host.
 */
final class PassTally
{
    /** Rows inserted this pass. */
    private int $total = 0;
    /** Rows inserted this pass that count toward the row target: not to be cut at the pass end, not unconfirmed. */
    private int $counted = 0;
    /** @var array<string, true> the folded names of thin rows inserted this pass (their name and links only): they count once their wanted columns are tried */
    private array $thin = [];
    /** Rows inserted in the current round, summed across its pages. */
    private int $roundNew = 0;
    /** @var array<string,int> field => inserted rows with a value for it (the coverage signal) */
    private array $present = [];
    /** @var array<string, array{rows:int, max_page:int}> host => rows and deepest page, for the retrospective */
    private array $sources = [];

    /** @param list<\App\Lib\Harvester\Field> $schema */
    public function __construct(private readonly array $schema) {}

    /** A round starts: its rows count from zero. */
    public function beginRound(): void
    {
        $this->roundNew = 0;
    }

    public function total(): int { return $this->total; }

    /** Rows inserted this pass that count toward the row target (a row the pass end will cut does not). */
    public function counted(): int { return $this->counted; }

    public function roundNew(): int { return $this->roundNew; }

    /** Rows inserted this pass that do not count toward the row target (yet): thin rows not tried, rows the pass end will cut. */
    public function uncounted(): int { return $this->total - $this->counted; }

    /** Thin rows inserted this pass whose wanted columns were not tried yet (Service\KeptRows::thin). */
    public function thin(): int { return count($this->thin); }

    /**
     * A row of the pass a fill or a detail read saved: a thin row of the pass whose wanted columns
     * are now tried (or filled) counts toward the row target from here on (Service\KeptRows::confirmed).
     *
     * @param array<int, mixed> $schema
     */
    public function saved(\App\Lib\Harvester\Domain\DatasetRow $row, array $schema): void
    {
        $k = $this->nameKey($row->fields);
        if ($k === '') { return; }
        if ($this->recheck !== null && isset($this->mine[$k])) {
            // Engine v2: the row as saved now is checked again, both ways (a value outside a requested range uncounts it,
            // a corrected one counts it again); a thin row counts once its wanted columns were tried, as in v1.
            $confirmed = \App\Lib\Harvester\Service\KeptRows::confirmed($row, $schema);
            if ($confirmed) { unset($this->thin[$k]); }
            $m = $this->mine[$k];
            if (!empty($m['waits'])) { return; }   // a weak row waits for its family's release (releaseDeferred), its saves aside
            $now = !$m['off'] && $confirmed && ($this->recheck)($row);
            if ($now !== $m['counts']) {
                $this->counted += $now ? 1 : -1;
                if ($m['host'] !== '') { $this->countedBy[$m['host']] = max(0, ($this->countedBy[$m['host']] ?? 0) + ($now ? 1 : -1)); }
                $this->mine[$k]['counts'] = $now;
            }
            return;
        }
        if (!isset($this->thin[$k]) || !\App\Lib\Harvester\Service\KeptRows::confirmed($row, $schema)) { return; }
        unset($this->thin[$k]);
        $this->counted++;
    }

    /** @var ?\Closure(\App\Lib\Harvester\Domain\DatasetRow): bool engine v2: whether a row's values, as a fill or a detail read saved them, count (null: v1) */
    private ?\Closure $recheck = null;
    /** @var array<string, array{counts: bool, host: string, off: bool}> engine v2: the rows inserted this pass by folded name, whether each counts now */
    private array $mine = [];

    /**
     * Engine v2: each row of the pass a fill or a detail read saves is checked again with $values (its values as saved pass
     * the request's own checks: RowNormalizer::storedCounts), so the row target counts only rows the pass end keeps. A row
     * counted while its date was unknown that its own page dates outside the requested range counts no more, toward the
     * target and for its host; one a later save corrects counts again; one the row judge found off the subject never
     * counts. Without it (v1), a counted row stays counted.
     *
     * @param \Closure(\App\Lib\Harvester\Domain\DatasetRow): bool $values
     */
    public function recheckSaved(\Closure $values): void
    {
        $this->recheck = $values;
    }

    /** @var ?\Closure(Row): ?string engine v2's weak rows: the family a row that would count waits for, or null (WeakRows::defers; null: none wait) */
    private ?\Closure $defer = null;
    /** @var array<string, list<array{0: string, 1: string}>> family => the rows waiting for it: their folded name and bare host */
    private array $deferred = [];

    /**
     * Engine v2: rows of a weak family wait to count toward the target (the parked weak_rows_wait): $defer names the family
     * an inserted row that would count waits for, or null when it counts now.
     *
     * @param ?\Closure(Row): ?string $defer
     */
    public function deferWhen(?\Closure $defer): void
    {
        $this->defer = $defer;
    }

    /** The rows waiting for $family count now (toward the target and for their hosts). @return int how many */
    public function releaseDeferred(string $family): int
    {
        $rows = $this->deferred[$family] ?? [];
        unset($this->deferred[$family]);
        foreach ($rows as [$k, $host]) {
            $this->counted++;
            if ($host !== '') { $this->countedBy[$host] = ($this->countedBy[$host] ?? 0) + 1; }
            if ($k !== '' && isset($this->mine[$k])) { $this->mine[$k]['counts'] = true; $this->mine[$k]['waits'] = false; }
        }
        return count($rows);
    }

    /** Rows waiting to count, by family. @return array<string, int> */
    public function waiting(): array
    {
        return array_map('count', $this->deferred);
    }

    /** A fill round over the candidates is over: thin rows it could not try (no page of their own to read) are candidates no more. */
    public function settleThin(): void
    {
        $this->thin = [];
    }

    /** A row's name, folded: what a stored row and the row inserted are both known by (the sink gives the stored row its own key). @param array<string,mixed> $values */
    private function nameKey(array $values): string
    {
        foreach ($this->schema as $f) {
            if ($f->role === 'identity') {
                return is_scalar($values[$f->name] ?? null) ? \App\Lib\Harvester\Entity\IdentityTokens::fold((string) $values[$f->name]) : '';
            }
        }
        return '';
    }

    /** @var array<string, true> the folded names of the rows this pass stored past its row target (the parked keep_accepted_rows) */
    private array $pastTarget = [];

    /** A row the pass stored after its row target was met on a page already read (PagePipeline, keep_accepted_rows). */
    public function storedPastTarget(Row $row): void
    {
        if (($k = $this->nameKey($row->data)) !== '') { $this->pastTarget[$k] = true; }
    }

    /** True for a stored row this pass stored past its row target: its fills and detail reads are a later pass's (TallyingFillStore). */
    public function waitsPastTarget(\App\Lib\Harvester\Domain\DatasetRow $row): bool
    {
        return $this->pastTarget !== [] && ($k = $this->nameKey($row->fields)) !== '' && isset($this->pastTarget[$k]);
    }

    /** @return array<string, array{rows:int, max_page:int}> host => rows inserted and deepest page */
    public function sources(): array { return $this->sources; }

    /** @var array<string,int> bare host => rows inserted this pass that count toward the row target */
    private array $countedBy = [];

    /** The rows each host gave this pass that count toward the row target (bare host => rows): a host's own kept rows so far. @return array<string,int> */
    public function countedBy(): array { return $this->countedBy; }

    /**
     * A row the sink inserted: it counts toward the totals, the coverage and its host; toward the
     * row target only when $counts (a row whose value falls outside a requested range, or that the
     * judge found off the subject, is cut at the pass end and counts toward no row limit).
     */
    public function inserted(Row $row, bool $counts = true, bool $thin = false): void
    {
        $this->roundNew++;
        $this->total++;
        $bare = strtolower((string) (parse_url((string) ($row->provenance['url'] ?? ''), PHP_URL_HOST) ?: ''));
        $bare = str_starts_with($bare, 'www.') ? substr($bare, 4) : $bare;
        $waits = null;
        if ($counts && $this->defer !== null && ($waits = ($this->defer)($row)) !== null) {
            // Engine v2's weak rows (Engine\Run\WeakRows): stored, but it counts once its family is released.
            $counts = false;
            $this->deferred[$waits][] = [$this->nameKey($row->data), $bare];
        }
        if ($counts) {
            $this->counted++;
            if ($bare !== '') { $this->countedBy[$bare] = ($this->countedBy[$bare] ?? 0) + 1; }
        }
        elseif ($thin && $waits === null && ($k = $this->nameKey($row->data)) !== '') { $this->thin[$k] = true; }
        if ($this->recheck !== null && ($k = $this->nameKey($row->data)) !== '' && !isset($this->mine[$k])) {
            $this->mine[$k] = ['counts' => $counts, 'host' => $bare, 'off' => (($row->provenance['subject'] ?? [])['class'] ?? null) === 'off', 'waits' => $waits !== null];
        }
        foreach ($this->schema as $f) {
            if (!empty($row->data[$f->name])) {
                $this->present[$f->name] = ($this->present[$f->name] ?? 0) + 1;
            }
        }
        $host = parse_url((string) ($row->provenance['url'] ?? ''), PHP_URL_HOST) ?: 'unknown';
        if (!isset($this->sources[$host])) {
            $this->sources[$host] = ['rows' => 0, 'max_page' => 0];
        }
        $this->sources[$host]['rows']++;
        $this->sources[$host]['max_page'] = max($this->sources[$host]['max_page'], (int) ($row->provenance['page'] ?? 1));
    }

    /**
     * Per-field fraction of inserted rows that have a non-empty value — the signal the evaluator
     * uses to notice gaps (e.g. phone 0%) and re-plan toward sources that fill them.
     *
     * @return array<string,float>
     */
    public function coverage(): array
    {
        if ($this->total <= 0) {
            return [];
        }
        $cov = [];
        foreach ($this->schema as $f) {
            $cov[$f->name] = round(($this->present[$f->name] ?? 0) / $this->total, 2);
        }
        return $cov;
    }

    /** @return list<array{domain:string, rows:int, max_page:int}> the sources, most rows first */
    public function sourceList(): array
    {
        $out = [];
        foreach ($this->sources as $domain => $s) {
            $out[] = ['domain' => $domain, 'rows' => $s['rows'], 'max_page' => $s['max_page']];
        }
        usort($out, static fn($a, $b) => $b['rows'] <=> $a['rows']);
        return $out;
    }
}
