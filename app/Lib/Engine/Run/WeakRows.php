<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\RowPages;
use App\Lib\Harvester\Row;

/**
 * Weak rows do not stop a pass before the other sources had their turn (the planner's phase 1, step 3; the parked
 * weak_rows_wait). The row-loss audit of battery runs 1 and 2: one Maps search gave all 40 rows of "AI startups in Paris"
 * with no founding year or stage, and its rows met the target while the plan's site searches and 29 pages its web
 * searches found were never read; list articles met the target of "SaaS with a free plan" with no pricing read.
 *
 * A family's rows are weak when they fill, on average, less than weak.value_fill of the request's value columns (those it
 * asks about: not its name, contacts or website; none: no row is weak). A weak family's rows count toward the row target
 * up to weak.target_share of it; past that, its rows are stored but wait to count, and its actions go after the others
 * (ActionModel::hold). Once nothing else may run (every other action ran or was left, no search link waits), its rows
 * count and it runs as any family again. What a family's rows fill is measured on the rows as each step saved them (its
 * detail reads included), else as they were found.
 */
final class WeakRows
{
    public const SWITCH = 'weak_rows_wait';

    private int $target = 0;
    private ?string $current = null;
    /** @var array<string, array{n: int, fill: float}> family => the rows found while its steps ran, and what they fill */
    private array $found = [];
    /** @var array<string, array{n: int, fill: float}> family => the rows its steps saved, and what they fill */
    private array $saved = [];
    /** @var array<string, int> family => its rows that count */
    private array $counted = [];
    /** @var array<string, true> families whose rows wait */
    private array $held = [];
    /** @var array<string, true> families released: their rows count from here on */
    private array $free = [];
    /** @var list<string> families held since the last drain */
    private array $newly = [];

    /** @param list<string> $valueColumns the request's value columns, those the person hid left out */
    public function __construct(private readonly array $valueColumns) {}

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /**
     * The value columns of a search's schema (role value), less those the person hid: the columns that make a row of the
     * kind the request asks for, beyond its name and how to reach it.
     *
     * @param array<int, mixed> $schema
     * @param list<string> $hidden
     */
    public static function forSchema(array $schema, array $hidden = []): self
    {
        $hide = array_flip($hidden);
        $cols = [];
        foreach ($schema as $f) {
            $f = is_object($f) ? (array) $f : (array) $f;
            $name = (string) ($f['name'] ?? '');
            if ($name !== '' && (string) ($f['role'] ?? 'value') === 'value' && !isset($hide[$name])) { $cols[] = $name; }
        }
        return new self(array_values(array_unique($cols)));
    }

    /** The pass's row target (its rows still to find: 0 or none, nothing waits). */
    public function start(int $target): void
    {
        $this->target = max(0, $target);
    }

    /** The family whose step runs now (null: the loop reads outside a step: a backlog, a fill). */
    public function step(?string $familyKey): void
    {
        $this->current = $familyKey;
    }

    /**
     * Whether a row the pass inserts, one that would count toward the target, waits to count: the family it belongs to (the
     * step's), or null when it counts now.
     */
    public function defers(Row $row): ?string
    {
        $f = $this->current;
        if ($f === null || $this->target === 0 || $this->valueColumns === [] || isset($this->free[$f])) { return null; }
        $this->found[$f] ??= ['n' => 0, 'fill' => 0.0];
        $this->found[$f]['n']++;
        $this->found[$f]['fill'] += $this->fill(static fn(string $c): bool => self::filled($row->data[$c] ?? null));
        if (!$this->weak($f) || ($this->counted[$f] ?? 0) < (int) floor($this->target * self::share())) {
            $this->counted[$f] = ($this->counted[$f] ?? 0) + 1;
            return null;
        }
        if (!isset($this->held[$f])) { $this->held[$f] = true; $this->newly[] = $f; }
        return $f;
    }

    /**
     * A step of $familyKey saved these rows (inserted, merged into, filled from their own pages): what its rows fill is
     * measured on them from now on.
     *
     * @param list<DatasetRow> $rows
     */
    public function observe(string $familyKey, array $rows): void
    {
        if ($this->valueColumns === []) { return; }
        foreach ($rows as $r) {
            $this->saved[$familyKey] ??= ['n' => 0, 'fill' => 0.0];
            $this->saved[$familyKey]['n']++;
            $this->saved[$familyKey]['fill'] += $this->fill(static fn(string $c): bool => RowPages::isVerified($r, $c));
        }
    }

    /** True when $familyKey's rows, as measured, fill less than weak.value_fill of the value columns. */
    public function weak(string $familyKey): bool
    {
        $m = ($this->saved[$familyKey]['n'] ?? 0) > 0 ? $this->saved[$familyKey] : ($this->found[$familyKey] ?? null);
        return $m !== null && $m['n'] > 0 && $m['fill'] / $m['n'] < (float) Thresholds::get('weak.value_fill');
    }

    /** @return list<string> the families whose rows wait */
    public function holding(): array
    {
        return array_keys($this->held);
    }

    /** @return list<string> the families held since the last call (their actions go after the others) */
    public function drainHeld(): array
    {
        $n = $this->newly;
        $this->newly = [];
        return $n;
    }

    /** Nothing else may run: every held family is released, its rows count from here on. @return list<string> them */
    public function releaseAll(): array
    {
        $out = array_keys($this->held);
        foreach ($out as $f) { $this->free[$f] = true; }
        $this->held = [];
        return $out;
    }

    /** What the value columns a row has share of: $has says whether it holds one. @param \Closure(string): bool $has */
    private function fill(\Closure $has): float
    {
        $n = 0;
        foreach ($this->valueColumns as $c) { $n += $has($c) ? 1 : 0; }
        return $n / count($this->valueColumns);
    }

    private static function share(): float
    {
        return max(0.0, min(1.0, (float) Thresholds::get('weak.target_share')));
    }

    private static function filled(mixed $v): bool
    {
        return (is_scalar($v) && trim((string) $v) !== '') || (is_array($v) && $v !== []);
    }
}
