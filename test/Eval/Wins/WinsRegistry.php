<?php
namespace App\Test\Eval\Wins;

/**
 * The wins registry (test/regression/wins.json): every capability that works, as a hard bound on
 * one measured number, tied to a frozen search's replay, a golden case or a deterministic check.
 * bin/regression.php fails when a win drops.
 *
 * A win:
 *   {id, group, what, check, metric, op: min|max, bound, tolerance, hard?, known_failing?, history}
 * - `check` is the suite job that measures `metric` (frozen:<alias>, replay, golden, attribution,
 *   run3_pairs, phpunit, ...); a win whose job did not run in this tier is skipped.
 * - op min: the value must stay at or above bound - tolerance; op max: at or below bound + tolerance.
 * - known_failing {observed, reason, since}: the capability is below its sensible bound for a
 *   reason the reports give. It must not get worse than `observed`; reaching `bound` clears it.
 * - hard: the bound can never be lowered (a frozen search with zero rows).
 * - kind "stale": the replay answered more than policy.max_content_share of its LLM calls by
 *   content under prompts no passing canary has run (canary.json); a known-failing one lists the
 *   prompts accepted when it was marked, and any other uncovered prompt fails.
 *
 * A frozen search can be retired from the gate (frozen.<alias>.retired {reason, since, commit}):
 * its replay still runs and its numbers are reported, each of its wins with the status `retired`,
 * but it never fails the suite and is never ratcheted or lowered (--retire=<alias> --reason).
 *
 * Bounds only move up by themselves: --ratchet raises every bound a better measure passed (and
 * clears a known failure that reached its bound); lowering one needs --lower-win <id> --reason,
 * written into the win's history.
 */
final class WinsRegistry
{
    public const FILE = 'test/regression/wins.json';
    public const CANARY = 'test/regression/canary.json';

    public const HELD = 'held';
    public const IMPROVED = 'improved';
    public const KNOWN_FAILING = 'known-failing';
    public const LOST = 'LOST';
    public const MISSING = 'MISSING';
    public const ERROR = 'ERROR';
    public const SKIPPED = 'skipped';
    /** A win of a retired frozen search: measured and reported, never gating. */
    public const RETIRED = 'retired';

    /** Statuses that fail the suite. */
    public const FAILING = [self::LOST, self::MISSING, self::ERROR];

    /** @param array<string, mixed> $data */
    public function __construct(public array $data) {}

    public static function load(string $file): self
    {
        if (!is_file($file)) { throw new \RuntimeException("no wins registry at $file"); }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || !is_array($data['wins'] ?? null)) { throw new \RuntimeException("$file is not a wins registry (no wins list)"); }
        $errors = self::validate($data);
        if ($errors !== []) { throw new \RuntimeException("$file is invalid: " . implode('; ', $errors)); }
        return new self($data);
    }

    public function save(string $file): void
    {
        file_put_contents($file, json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n");
    }

    /** @return list<string> what is wrong with the registry's shape */
    public static function validate(array $data): array
    {
        $errors = [];
        $ids = [];
        foreach ((array) ($data['wins'] ?? []) as $i => $w) {
            $id = (string) ($w['id'] ?? '');
            if ($id === '') { $errors[] = "win $i has no id"; continue; }
            if (isset($ids[$id])) { $errors[] = "win $id is listed twice"; }
            $ids[$id] = true;
            foreach (['group', 'what', 'check', 'metric'] as $k) {
                if (!is_string($w[$k] ?? null) || $w[$k] === '') { $errors[] = "win $id has no $k"; }
            }
            if (!in_array($w['op'] ?? null, ['min', 'max'], true)) { $errors[] = "win $id: op is min or max"; }
            if (!is_int($w['bound'] ?? null) && !is_float($w['bound'] ?? null)) { $errors[] = "win $id has no numeric bound"; }
            if (isset($w['known_failing']) && (!is_string($w['known_failing']['reason'] ?? null) || trim($w['known_failing']['reason']) === '')) {
                $errors[] = "win $id is known-failing without a reason";
            }
            if (!empty($w['hard']) && ($w['op'] ?? '') === 'min' && (float) ($w['bound'] ?? 0) < 1) { $errors[] = "win $id is hard with a bound under 1"; }
        }
        foreach ((array) ($data['frozen'] ?? []) as $alias => $f) {
            foreach (['dataset', 'bench', 'use_case', 'what'] as $k) {
                if (!is_string($f[$k] ?? null) || $f[$k] === '') { $errors[] = "frozen $alias has no $k"; }
            }
            if (isset($f['retired']) && (!is_string($f['retired']['reason'] ?? null) || trim($f['retired']['reason']) === '')) {
                $errors[] = "frozen $alias is retired without a reason";
            }
        }
        return $errors;
    }

    /** @return array<string, array<string, mixed>> alias => the frozen search's spec */
    public function frozen(): array
    {
        return (array) ($this->data['frozen'] ?? []);
    }

    /** Prefix of a use case's alias that has a request but no frozen search yet (Canary::useCases). */
    public const REQUEST = 'request:';

    /**
     * The use cases a canary runs from a request alone, before any search of theirs is frozen:
     * use case => {what, objective, columns, spec}.
     *
     * @return array<string, array<string, mixed>>
     */
    public function requests(): array
    {
        return (array) ($this->data['requests'] ?? []);
    }

    /** What a use case's canary copies: its frozen search's entry, or its request's (alias request:<use case>). @return array<string, mixed> */
    public function source(string $alias): array
    {
        if (str_starts_with($alias, self::REQUEST)) {
            $useCase = substr($alias, strlen(self::REQUEST));
            return ['use_case' => $useCase] + (array) ($this->requests()[$useCase] ?? []);
        }
        return (array) ($this->frozen()[$alias] ?? []);
    }

    /** The frozen searches retired from the gate (reported, never gating). @return list<string> */
    public function retired(): array
    {
        return array_values(array_map('strval', array_keys(array_filter($this->frozen(), static fn(array $f): bool => isset($f['retired'])))));
    }

    /** The suite job of a retired frozen search ("frozen:<alias>"), else null. */
    public function retiredJob(string $check): ?string
    {
        return str_starts_with($check, 'frozen:') && in_array(substr($check, 7), $this->retired(), true) ? $check : null;
    }

    /**
     * Retires frozen searches from the gate, the reason and date on each and in the history of
     * each of its wins. Their bounds stay as they were. @param list<string> $aliases @return list<string> what changed
     */
    public function retire(array $aliases, string $reason, string $commit, string $at): array
    {
        if (trim($reason) === '') { throw new \InvalidArgumentException('--retire needs --reason "..."'); }
        $out = [];
        foreach ($aliases as $alias) {
            if (!isset($this->data['frozen'][$alias])) { throw new \InvalidArgumentException("no frozen search $alias in the registry"); }
            if (isset($this->data['frozen'][$alias]['retired'])) { continue; }
            $this->data['frozen'][$alias]['retired'] = ['reason' => $reason, 'since' => substr($at, 0, 10), 'commit' => $commit];
            $n = 0;
            foreach ($this->data['wins'] as &$w) {
                if ($w['check'] !== "frozen:$alias") { continue; }
                $w['history'][] = ['at' => $at, 'commit' => $commit, 'change' => 'retired', 'reason' => $reason];
                $n++;
            }
            unset($w);
            $out[] = "$alias: retired ($n wins, reported only)";
        }
        return $out;
    }

    public function policy(string $name, mixed $default = null): mixed
    {
        return $this->data['policy'][$name] ?? $default;
    }

    /**
     * Each win against what the run measured.
     *
     * @param array<string, array{value: int|float|null}> $metrics the run's metrics
     * @param list<string> $jobs the suite jobs that ran (frozen:<alias>, replay, ...)
     * @param array<string, string> $errors job => why it did not finish
     * @param array<string, mixed> $details per-job details (a stale win reads its uncovered prompts there)
     * @return list<array<string, mixed>> one result per win, in registry order
     */
    public function evaluate(array $metrics, array $jobs, array $errors = [], array $details = []): array
    {
        $out = [];
        foreach ($this->data['wins'] as $w) {
            $r = ['id' => $w['id'], 'group' => $w['group'], 'what' => $w['what'], 'metric' => $w['metric'], 'op' => $w['op'],
                'bound' => $w['bound'], 'tolerance' => $w['tolerance'] ?? 0, 'value' => null, 'observed' => $w['known_failing']['observed'] ?? null,
                'reason' => $w['known_failing']['reason'] ?? null];
            $check = (string) $w['check'];
            $ran = in_array($check, $jobs, true) || ($check !== '' && array_filter($jobs, static fn(string $j): bool => str_starts_with($j, "$check:")) !== []);
            if (!$ran) { $out[] = $r + ['status' => self::SKIPPED]; continue; }
            if ($this->retiredJob($check) !== null) {
                // Retired from the gate: what it measured is reported, it never fails.
                $out[] = ['value' => $metrics[$w['metric']]['value'] ?? null, 'status' => self::RETIRED,
                    'note' => 'retired: ' . (string) ($this->data['frozen'][substr($check, 7)]['retired']['reason'] ?? '')] + $r;
                continue;
            }
            if (isset($errors[$check])) { $out[] = $r + ['status' => self::ERROR, 'note' => $errors[$check]]; continue; }
            $value = $metrics[$w['metric']]['value'] ?? null;
            if (!array_key_exists($w['metric'], $metrics) || $value === null) { $out[] = $r + ['status' => self::MISSING]; continue; }
            $r['value'] = $value;
            if (($w['kind'] ?? '') === 'stale') {
                $out[] = $r + self::staleStatus($w, (int) $value, (array) ($details[$check]['uncovered_prompts'] ?? []));
                continue;
            }
            $r['status'] = self::status($w, $value);
            $out[] = $r;
        }
        return $out;
    }

    /** held, improved, known-failing or LOST, for one number. */
    public static function status(array $w, int|float $value): string
    {
        $tol = (float) ($w['tolerance'] ?? 0);
        $meets = static fn(float $bound): bool => $w['op'] === 'min' ? round($value - ($bound - $tol), 9) >= 0 : round(($bound + $tol) - $value, 9) >= 0;
        $better = static fn(float $than): bool => $w['op'] === 'min' ? round($value - $than, 9) > 0 : round($than - $value, 9) > 0;
        if ($meets((float) $w['bound'])) {
            return $better((float) $w['bound']) || isset($w['known_failing']) ? self::IMPROVED : self::HELD;
        }
        // A hard win (a frozen search's rows) under 1 is lost whatever is known about it.
        if (!empty($w['hard']) && $w['op'] === 'min' && $value < 1) { return self::LOST; }
        if (isset($w['known_failing'])) {
            $observed = (float) $w['known_failing']['observed'];
            $holds = $w['op'] === 'min' ? round($value - ($observed - $tol), 9) >= 0 : round(($observed + $tol) - $value, 9) >= 0;
            return $holds ? self::KNOWN_FAILING : self::LOST;
        }
        return self::LOST;
    }

    /** @return array{status: string, note?: string} */
    private static function staleStatus(array $w, int $stale, array $uncovered): array
    {
        if ($stale === 0) { return ['status' => isset($w['known_failing']) ? self::IMPROVED : self::HELD]; }
        $accepted = (array) ($w['known_failing']['prompts'] ?? []);
        $new = array_values(array_diff($uncovered, $accepted));
        if (isset($w['known_failing']) && $new === []) { return ['status' => self::KNOWN_FAILING]; }
        return ['status' => self::LOST, 'note' => count($new) . ' prompt(s) changed since the recording with no canary run under them: '
            . implode(', ', array_slice(array_map(static fn(string $p): string => substr($p, 0, strpos($p, ':') + 13), $new), 0, 5))];
    }

    /** Whether the results fail the suite. @param list<array<string, mixed>> $results */
    public static function failed(array $results): bool
    {
        return array_filter($results, static fn(array $r): bool => in_array($r['status'], self::FAILING, true)) !== [];
    }

    /**
     * Raises every bound a better measure passed (a min's to the value, a max's to the value), and
     * moves a known failure's observed value to a better one, clearing it once it meets its bound.
     * Each change goes into the win's history. @return list<string> what changed
     */
    public function ratchet(array $results, string $commit, string $at): array
    {
        $byId = [];
        foreach ($results as $r) { $byId[$r['id']] = $r; }
        $changed = [];
        foreach ($this->data['wins'] as &$w) {
            $r = $byId[$w['id']] ?? null;
            if ($r === null || $r['value'] === null) { continue; }
            $v = $r['value'];
            if (($w['kind'] ?? '') === 'stale') {
                // A stale replay a canary now covers: its known failure is cleared (its bound stays 0).
                if ($r['status'] === self::IMPROVED && isset($w['known_failing'])) {
                    $w['history'][] = ['at' => $at, 'commit' => $commit, 'change' => 'cleared', 'from' => $w['known_failing']['observed'], 'to' => $v,
                        'reason' => 'a passing canary covers the prompts it was answered under (canary.json)'];
                    unset($w['known_failing']);
                    $changed[] = "{$w['id']}: known failure cleared (covered by a canary)";
                }
                continue;
            }
            if ($r['status'] === self::IMPROVED) {
                $better = $w['op'] === 'min' ? $v > $w['bound'] : $v < $w['bound'];
                if (isset($w['known_failing'])) {
                    $w['history'][] = ['at' => $at, 'commit' => $commit, 'change' => 'cleared', 'from' => $w['known_failing']['observed'], 'to' => $v,
                        'reason' => 'reached its bound: ' . $w['known_failing']['reason']];
                    unset($w['known_failing']);
                    $changed[] = "{$w['id']}: known failure cleared ($v)";
                }
                if ($better) {
                    $w['history'][] = ['at' => $at, 'commit' => $commit, 'change' => 'ratchet', 'from' => $w['bound'], 'to' => $v];
                    $changed[] = "{$w['id']}: bound {$w['bound']} -> $v";
                    $w['bound'] = $v;
                }
            } elseif ($r['status'] === self::KNOWN_FAILING) {
                $obs = $w['known_failing']['observed'];
                if ($w['op'] === 'min' ? $v > $obs : $v < $obs) {
                    $w['history'][] = ['at' => $at, 'commit' => $commit, 'change' => 'ratchet-observed', 'from' => $obs, 'to' => $v];
                    $w['known_failing']['observed'] = $v;
                    $changed[] = "{$w['id']}: known-failing observed $obs -> $v (bound {$w['bound']})";
                }
            }
        }
        unset($w);
        return $changed;
    }

    /**
     * Lowers one win to what this run measured, with the reason in its history. A hard win's
     * bound is never lowered; a stale win is accepted with its uncovered prompts (known failing).
     * With $to (--to), the win is lowered to that stated value instead: it must be looser than the
     * current bound (below a floor, above a ceiling) and no stricter than what this run measured
     * (a floor at or below the measure, a ceiling at or above it), so the run itself still holds it;
     * the measure is written into the history next to the value set.
     */
    public function lower(string $id, string $reason, array $results, string $commit, string $at, array $details = [], int|float|null $to = null): string
    {
        if (trim($reason) === '') { throw new \InvalidArgumentException('--lower-win needs --reason "..."'); }
        $result = null;
        foreach ($results as $r) { if ($r['id'] === $id) { $result = $r; } }
        foreach ($this->data['wins'] as &$w) {
            if ($w['id'] !== $id) { continue; }
            if ($this->retiredJob((string) $w['check']) !== null) { throw new \RuntimeException("win $id belongs to a retired frozen search: it gates nothing"); }
            if ($result === null || $result['value'] === null) { throw new \RuntimeException("win $id was not measured in this run: run the tier that measures it ({$w['check']})"); }
            $v = $result['value'];
            if (($w['kind'] ?? '') === 'stale') {
                if ($to !== null) { throw new \InvalidArgumentException("win $id is a stale win: it accepts its prompts, never a stated value (no --to)"); }
                $prompts = (array) ($details[$w['check']]['uncovered_prompts'] ?? []);
                $w['known_failing'] = ['observed' => $v, 'reason' => $reason, 'since' => substr($at, 0, 10), 'prompts' => $prompts];
                $w['history'][] = ['at' => $at, 'commit' => $commit, 'change' => 'lower', 'to' => $v, 'prompts' => count($prompts), 'reason' => $reason];
                return "$id: accepted with " . count($prompts) . ' uncovered prompt(s), known-failing';
            }
            $from = $w['bound'];
            $measured = $v;
            if ($to !== null) {
                $min = $w['op'] === 'min';
                if ($min ? $to >= $from : $to <= $from) {
                    throw new \InvalidArgumentException("win $id: --to=$to must be " . ($min ? 'below' : 'above') . " its bound ($from)");
                }
                if ($min ? $to > $v : $to < $v) {
                    throw new \InvalidArgumentException("win $id: --to=$to must be " . ($min ? 'at or below' : 'at or above') . " what this run measured ($v)");
                }
                $v = $to;
            }
            if (!empty($w['hard']) && $w['op'] === 'min' && $v < 1) {
                throw new \RuntimeException("win $id is hard: a frozen search with no rows is never accepted");
            }
            $w['bound'] = $v;
            unset($w['known_failing']);
            $w['history'][] = ['at' => $at, 'commit' => $commit, 'change' => 'lower', 'from' => $from, 'to' => $v]
                + ($to !== null ? ['measured' => $measured] : []) + ['reason' => $reason];
            return "$id: bound $from -> $v";
        }
        unset($w);
        throw new \InvalidArgumentException("no win $id in the registry");
    }

    /**
     * Puts back a floor that was lowered without a reason (a canary's re-freeze before re-freezes
     * could only raise one): the bound goes back up, and the win is known-failing at what was
     * measured, with the reason, so it may not drop further and reaching the bound clears it. A
     * restore never lowers a bound. @return string what changed
     */
    public function restoreFloor(string $id, int|float $bound, int|float $observed, string $reason, string $commit, string $at): string
    {
        if (trim($reason) === '') { throw new \InvalidArgumentException('a restored floor needs its reason'); }
        foreach ($this->data['wins'] as &$w) {
            if ($w['id'] !== $id) { continue; }
            $from = $w['bound'];
            if ($w['op'] === 'min' ? $bound < $from : $bound > $from) {
                throw new \InvalidArgumentException("win $id: a restore only raises its floor ($from), never to $bound: use --lower-win");
            }
            $w['bound'] = $bound;
            $w['known_failing'] = ['observed' => $observed, 'reason' => $reason, 'since' => substr($at, 0, 10)];
            $w['history'][] = ['at' => $at, 'commit' => $commit, 'change' => 'restore', 'from' => $from, 'to' => $bound, 'observed' => $observed, 'reason' => $reason];
            return "$id: bound $from -> $bound, known-failing (observed $observed)";
        }
        unset($w);
        throw new \InvalidArgumentException("no win $id in the registry");
    }

    /** "Wins held: N of M" and the table, plain text. @param list<array<string, mixed>> $results */
    public static function table(array $results): string
    {
        $retired = count(array_filter($results, static fn(array $r): bool => $r['status'] === self::RETIRED));
        $measured = array_values(array_filter($results, static fn(array $r): bool => $r['status'] !== self::SKIPPED && $r['status'] !== self::RETIRED));
        $all = array_values(array_filter($results, static fn(array $r): bool => $r['status'] !== self::SKIPPED));
        $held = count(array_filter($measured, static fn(array $r): bool => in_array($r['status'], [self::HELD, self::IMPROVED], true)));
        $known = count(array_filter($measured, static fn(array $r): bool => $r['status'] === self::KNOWN_FAILING));
        $bad = count(array_filter($measured, static fn(array $r): bool => in_array($r['status'], self::FAILING, true)));
        $out = sprintf("Wins held: %d of %d (%d known-failing, %d lost or not measured; %d not in this tier)%s\n", $held, count($measured), $known, $bad,
            count($results) - count($measured) - $retired, $retired > 0 ? sprintf('; %d of retired frozen searches, reported only', $retired) : '');
        $w = 8;
        foreach ($all as $r) { $w = max($w, strlen($r['id'])); }
        $out .= str_pad('win', $w + 2) . str_pad('status', 15) . str_pad('now', 10) . str_pad('bound', 14) . "note\n";
        foreach ($all as $r) {
            $bound = ($r['op'] === 'min' ? '>= ' : '<= ') . self::fmt($r['bound']);
            $note = match ($r['status']) {
                self::KNOWN_FAILING => 'known: ' . (string) $r['reason'] . ' (must stay ' . ($r['op'] === 'min' ? '>= ' : '<= ') . self::fmt($r['observed']) . ')',
                self::LOST => $r['observed'] !== null && !isset($r['note']) ? 'worse than the known-failing ' . self::fmt($r['observed']) : (string) ($r['note'] ?? $r['what']),
                self::MISSING => 'not measured: its check ran without it',
                self::ERROR => 'its check did not finish: ' . mb_substr((string) ($r['note'] ?? ''), 0, 120),
                self::IMPROVED => 'better than its bound: --ratchet raises it',
                default => $r['what'],
            };
            $out .= str_pad($r['id'], $w + 2) . str_pad($r['status'], 15) . str_pad(self::fmt($r['value']), 10) . str_pad($bound, 14) . $note . "\n";
        }
        return $out;
    }

    /** The same as a markdown table, for the report. */
    public static function markdown(array $results): string
    {
        $md = "| win | status | now | bound | what / why |\n|---|---|---|---|---|\n";
        foreach ($results as $r) {
            if ($r['status'] === self::SKIPPED) { continue; }
            $why = $r['status'] === self::KNOWN_FAILING ? 'known: ' . $r['reason'] . ' (must stay ' . ($r['op'] === 'min' ? '>= ' : '<= ') . self::fmt($r['observed']) . ')'
                : (string) ($r['note'] ?? $r['what']);
            $status = in_array($r['status'], self::FAILING, true) ? '**' . $r['status'] . '**' : $r['status'];
            $md .= sprintf("| %s | %s | %s | %s %s | %s |\n", $r['id'], $status, self::fmt($r['value']), $r['op'] === 'min' ? '>=' : '<=', self::fmt($r['bound']), str_replace('|', '\\|', $why));
        }
        return $md . "\n";
    }

    private static function fmt(mixed $v): string
    {
        return match (true) {
            $v === null => 'n/a',
            is_float($v) => rtrim(rtrim(sprintf('%.4f', $v), '0'), '.'),
            default => (string) $v,
        };
    }
}
