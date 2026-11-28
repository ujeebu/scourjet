<?php
namespace App\Test\Eval\Battery;

use App\Lib\Engine\Price\PriceBook;
use App\Lib\Harvester\Llm\ModelPrices;

/**
 * The real-world battery's cases (test/regression/battery.json): about twenty varied requests, each with its columns, its caps
 * (rows, credits, passes, minutes, a pass's AI dollars), the answers to give if the search asks before it plans, and what a good
 * result holds (Scorer). The defaults fill what a case leaves out. A run's mode (Mode: selfhosted, its caps; production, the
 * hosted models and production's default limits) sets the limits a case runs with. What a case is estimated to cost comes
 * from the measured search it is most like (today's, `like`), scaled to its row target and held to its limits, its planning
 * from the deciding model's measured planning (`planning`); what it may cost at its worst is its caps (and its planning's
 * reserve) times the overshoot a search was seen to make, or in production its AI room.
 */
final class Battery
{
    public const FILE = 'test/regression/battery.json';

    /** Cases run at once, at most. */
    public const PARALLEL = 2;

    /** @param array<string, mixed> $data */
    private function __construct(private readonly array $data) {}

    public static function load(string $file): self
    {
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data)) { throw new \InvalidArgumentException("not JSON: $file"); }
        $errors = self::validate($data);
        if ($errors !== []) { throw new \InvalidArgumentException("$file: " . implode('; ', $errors)); }
        return new self($data);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $errors = self::validate($data);
        if ($errors !== []) { throw new \InvalidArgumentException(implode('; ', $errors)); }
        return new self($data);
    }

    /** @return list<string> the case ids, in the file's order */
    public function ids(): array
    {
        return array_values(array_map(static fn(array $c): string => (string) $c['id'], (array) $this->data['cases']));
    }

    /** A case with the defaults filled in. @return array<string, mixed> */
    public function case(string $id): array
    {
        foreach ((array) $this->data['cases'] as $c) {
            if (($c['id'] ?? null) === $id) { return $this->withDefaults($c); }
        }
        throw new \InvalidArgumentException("no case $id");
    }

    /**
     * Any case with the battery's defaults filled in: one of its own, or one a fixture keeps for a search whose case was dropped
     * (test/fixtures/battery/<search>.json `case`).
     *
     * @param array<string, mixed> $c
     * @return array<string, mixed>
     */
    public function withDefaults(array $c): array
    {
        $d = (array) ($this->data['defaults'] ?? []);
        $c['limits'] = (array) ($c['limits'] ?? []) + (array) ($d['limits'] ?? []);
        $c['expect'] = self::merge((array) ($d['expect'] ?? []), (array) ($c['expect'] ?? []));
        // A default sub-rule applies only where the case asks for it (a place, a year).
        if (!isset($c['expect']['place']['country']) && !isset($c['expect']['place']['region']) && !isset($c['expect']['place']['city'])) { unset($c['expect']['place']); }
        if (!isset($c['expect']['year']['from'])) { unset($c['expect']['year']); }
        return $c;
    }

    /** What every case shares: the place names, the weak hosts, the kind rules of every case. @return array<string, mixed> */
    public function shared(): array
    {
        $names = (array) ($this->data['place_names'] ?? []);
        unset($names['_note']);
        $hosts = $this->data['weak_hosts'] ?? [];
        return ['place_names' => $names, 'weak_hosts' => array_values((array) (is_array($hosts) && isset($hosts['hosts']) ? $hosts['hosts'] : $hosts)),
            'kind_everywhere' => array_values((array) ($this->data['kind_everywhere'] ?? []))];
    }

    /**
     * What a case is expected to cost in $mode (selfhosted when null): the measured searches it is like (`like`, one or several
     * of the same kind: their mean), scaled to its row target. Its planning is the deciding model's (planning(): measured per
     * model). Self-hosted, its credits, passes' AI and minutes are held to its caps; production, its run's 20 minutes hold
     * all three (a search that would run longer is cut there, its credits and AI with it), its passes' AI is held to its AI
     * room and its credits to production's default credit limit. The billed credits at the hosted rate, for reference.
     *
     * $scoutPages: the pages of a first answer its passes read besides (bin/battery.php --scout: ScoutOption::pages), each a page
     * read at the catalog's credits a page (pageCredits) and the AI a credit its like searches spent, before the limits hold it.
     *
     * @return array{like: string, credits: int, ai_usd: float, planning_usd: float, passes_usd: float, billed_credits: int, minutes: float, scout_pages: int, scout_credits: int}
     */
    public function estimate(string $id, ?Mode $mode = null, int $scoutPages = 0): array
    {
        $mode ??= Mode::selfhosted();
        $c = $this->case($id);
        $likes = array_values(array_map('strval', (array) $c['like']));
        $measured = (array) $this->data['measured'];
        $mean = static fn(string $k): float => array_sum(array_map(static fn(string $s): float => (float) ($measured[$s][$k] ?? 0), $likes)) / max(1, count($likes));
        $l = $this->limits($id, $mode);
        $scale = $l['max_rows'] / max(1.0, $mean('max_rows'));
        $planningMinutes = (float) ($this->data['estimate']['planning_minutes'] ?? 1.0);
        // The first answer's page reads (--scout): their credits, and their reading AI at the AI a credit of its like searches.
        $scoutCredits = (int) round(max(0, $scoutPages) * self::pageCredits());
        $scoutUsd = $scoutCredits * $mean('passes_usd') / max(1.0, $mean('credits'));
        if ($mode->production()) {
            $runMinutes = $l['max_seconds'] / 60;
            $held = min(1.0, $runMinutes / max(0.1, $mean('minutes') * $scale));
            $credits = (int) min($l['max_credits'], (int) round($mean('credits') * $scale * $held) + $scoutCredits);
            $passes = min((float) $l['ai_room_usd'], $mean('passes_usd') * $scale * $held + $scoutUsd);
            $minutes = round(min($runMinutes, $mean('minutes') * $scale) + $planningMinutes, 1);
        } else {
            $credits = (int) min($l['max_credits'], (int) round($mean('credits') * $scale) + $scoutCredits);
            $passes = min($l['max_passes'] * $l['pass_usd'], $mean('passes_usd') * $scale + $scoutUsd);
            $minutes = round(min($l['max_passes'] * $l['max_seconds'] / 60, $mean('minutes') * $scale) + $planningMinutes, 1);
        }
        $planning = $this->planning($mode)['usd'];
        $ai = round($planning + $passes, 4);
        return ['like' => implode(', ', $likes), 'credits' => $credits, 'ai_usd' => $ai, 'planning_usd' => round($planning, 4), 'passes_usd' => round($passes, 4),
            'billed_credits' => PriceBook::fromFile()->personPaysCredits($credits, $ai), 'minutes' => $minutes, 'scout_pages' => max(0, $scoutPages), 'scout_credits' => $scoutCredits];
    }

    /** What one page read costs in page credits: the tool catalog's page read (markdown), as the planner's tool list says it. */
    public static function pageCredits(): float
    {
        $c = \App\Lib\Harvester\Knowledge\ToolCatalog::installed()->tool('markdown')['credits'] ?? null;
        if (is_numeric($c)) { return (float) $c; }
        return is_array($c) && is_numeric($c['per_call'] ?? null) ? (float) $c['per_call'] : 10.0;
    }

    /**
     * The most a case may take in $mode (selfhosted when null). Self-hosted: its credit cap and its passes' AI caps, each
     * times the overshoot, and its planning's reserve. Production: production's default credit limit times the overshoot
     * (for reference: the operator's runs set no page-credit cap), its AI room and what a pass may spend past it before the
     * battery's next read stops it, and its planning's reserve (the request's reading's with it).
     *
     * @return array{credits: int, ai_usd: float}
     */
    public function worst(string $id, ?Mode $mode = null): array
    {
        $mode ??= Mode::selfhosted();
        $l = $this->limits($id, $mode);
        $over = (float) ($this->data['estimate']['overshoot'] ?? 1.1);
        $passes = $mode->production() ? (float) $l['ai_room_usd'] + $mode->stopMargin() : $l['max_passes'] * $l['pass_usd'] * $over;
        return ['credits' => (int) ceil(round($l['max_credits'] * $over, 6)), 'ai_usd' => round($this->planning($mode)['reserve_usd'] + $passes, 4)];
    }

    /**
     * The limits a case runs with in $mode (selfhosted when null; Mode::limits): its search limits (createFromPrompt's: rows,
     * credits, passes, the run's seconds, production's "ask me past" credits), a pass's AI cap and its AI room.
     *
     * @return array{max_rows: int, max_credits: int, max_passes: int, max_seconds: int, ask_credits?: int, pass_usd: float, ai_room_usd: ?float}
     */
    public function limits(string $id, ?Mode $mode = null): array
    {
        return ($mode ?? Mode::selfhosted())->limits($this->case($id)['limits']);
    }

    /** battery.json modes.production: production mode's features and AI room. @return array<string, mixed> */
    public function productionMode(): array
    {
        $p = (array) ($this->data['modes']['production'] ?? []);
        unset($p['_note']);
        return $p;
    }

    /**
     * What a case's planning costs in $mode (battery.json planning): the deciding model's measured planning and its reserve
     * (a model the table does not name: Sonnet's scaled to its output price, its reserve at least the battery's
     * plan_reserve_usd), and in production the request's reading (understand_first) besides.
     *
     * @return array{model: string, usd: float, reserve_usd: float, from: string}
     */
    public function planning(Mode $mode): array
    {
        $model = $mode->decidingModel();
        $table = (array) ($this->data['planning']['models'] ?? []);
        $floor = (float) ($this->data['estimate']['plan_reserve_usd'] ?? 0.3);
        if (isset($table[$model])) {
            $usd = (float) $table[$model]['usd'];
            $reserve = (float) $table[$model]['reserve_usd'];
            $from = (string) ($table[$model]['from'] ?? 'measured');
        } elseif (isset($table[self::SCALE_FROM])) {
            $ratio = ModelPrices::rates($model)[1] / max(1e-9, ModelPrices::rates(self::SCALE_FROM)[1]);
            $usd = (float) $table[self::SCALE_FROM]['usd'] * $ratio;
            $reserve = max($floor, (float) $table[self::SCALE_FROM]['reserve_usd'] * $ratio);
            $from = self::SCALE_FROM . "'s, scaled to its output price";
        } else {
            [$usd, $reserve, $from] = [$floor, $floor, 'the plan reserve'];
        }
        if ($mode->production() && in_array('understand_first', $mode->featuresOn(), true)) {
            $usd += (float) ($this->data['planning']['request_reading']['usd'] ?? 0);
            $reserve += (float) ($this->data['planning']['request_reading']['reserve_usd'] ?? 0);
        }
        return ['model' => $model, 'usd' => round($usd, 4), 'reserve_usd' => round($reserve, 4), 'from' => $from];
    }

    /** @return list<string> the hosts whose rows were wrong or unverifiable (battery.json weak_hosts) */
    public function weakHosts(): array
    {
        $hosts = $this->data['weak_hosts'] ?? [];
        return array_values(array_map('strval', (array) (is_array($hosts) && isset($hosts['hosts']) ? $hosts['hosts'] : $hosts)));
    }

    /** What a plan-only call is estimated at (battery.json plan_only: output tokens by planner, characters a token, retries). @return array<string, mixed> */
    public function planOnly(): array
    {
        return (array) ($this->data['plan_only'] ?? []);
    }

    /** The measured model a planner the table does not name is scaled from. */
    private const SCALE_FROM = 'claude-sonnet-5-5';

    /**
     * The answers a case gives the questions its search waits on (understand_first), by question id: the first of its `when`
     * entries one of whose words the question holds, else its default, else the question's first option.
     *
     * @param list<array{id: string, text: string, options: list<string>}> $questions
     * @return array<string, string>
     */
    public function answersFor(string $id, array $questions): array
    {
        $a = (array) ($this->case($id)['answers'] ?? []);
        $out = [];
        foreach ($questions as $q) {
            $text = Text::fold((string) $q['text']);
            $say = null;
            foreach ((array) ($a['when'] ?? []) as $w) {
                foreach ((array) ($w['words'] ?? []) as $word) {
                    if (Text::names($text, Text::fold((string) $word)) || str_contains($text, Text::fold((string) $word))) { $say = (string) $w['say']; break 2; }
                }
            }
            $say ??= isset($a['default']) ? (string) $a['default'] : (string) (($q['options'] ?? [])[0] ?? '');
            if (trim($say) !== '') { $out[(string) $q['id']] = $say; }
        }
        return $out;
    }

    /**
     * What is wrong with a battery file: a case without an id, a rationale, a request or columns, an id twice, caps outside the
     * battery's small bounds, a measured search it names that is not there, a pattern that does not compile, an expectation
     * on a column the case does not have.
     *
     * @param array<string, mixed> $data
     * @return list<string>
     */
    public static function validate(array $data): array
    {
        $errors = [];
        $cases = $data['cases'] ?? null;
        if (!is_array($cases) || $cases === []) { return ['no cases']; }
        $seen = [];
        $measured = (array) ($data['measured'] ?? []);
        $defaults = (array) ($data['defaults']['limits'] ?? []);
        foreach ($cases as $i => $c) {
            $id = is_array($c) ? (string) ($c['id'] ?? '') : '';
            $at = $id !== '' ? $id : "case $i";
            if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $id) !== 1) { $errors[] = "$at: an id of lowercase words and hyphens"; continue; }
            if (isset($seen[$id])) { $errors[] = "$at: id given twice"; }
            $seen[$id] = true;
            foreach (['why', 'request'] as $k) { if (trim((string) ($c[$k] ?? '')) === '') { $errors[] = "$at: no $k"; } }
            $columns = array_values(array_map('strval', (array) ($c['columns'] ?? [])));
            if ($columns === []) { $errors[] = "$at: no columns"; }
            $likes = array_values((array) ($c['like'] ?? []));
            foreach ($likes === [] ? [''] : $likes as $like) {
                if (!is_string($like) || $like === '_note' || !isset($measured[$like])) { $errors[] = "$at: like names no measured search"; break; }
            }
            $paths = (array) ($c['paths'] ?? []);
            if ($paths === []) { $errors[] = "$at: no paths (the source paths a good plan uses)"; }
            foreach ($paths as $p) { if (!is_string($p) || !Paths::valid($p)) { $errors[] = "$at: \"" . (is_string($p) ? $p : '?') . '" is no path (' . implode(', ', Paths::NAMES) . ', directory:<host>)'; } }
            $l = (array) ($c['limits'] ?? []) + $defaults;
            if ((int) ($l['max_rows'] ?? 0) < 10 || (int) ($l['max_rows'] ?? 0) > 60) { $errors[] = "$at: max_rows 10 to 60"; }
            if ((int) ($l['max_credits'] ?? 0) < 50 || (int) ($l['max_credits'] ?? 0) > 1000) { $errors[] = "$at: max_credits 50 to 1000"; }
            if ((int) ($l['max_passes'] ?? 0) < 1 || (int) ($l['max_passes'] ?? 0) > 3) { $errors[] = "$at: max_passes 1 to 3"; }
            if ((float) ($l['max_llm_usd'] ?? 0) <= 0 || (float) ($l['max_llm_usd'] ?? 0) > 1.0) { $errors[] = "$at: max_llm_usd above 0, at most 1.00"; }
            if ((int) ($l['max_seconds'] ?? 0) < 60 || (int) ($l['max_seconds'] ?? 0) > 1800) { $errors[] = "$at: max_seconds 60 to 1800"; }
            $e = (array) ($c['expect'] ?? []);
            if ((int) ($e['min_rows'] ?? 0) > (int) ($l['max_rows'] ?? 0)) { $errors[] = "$at: min_rows above max_rows"; }
            $has = static fn(string $col): bool => in_array($col, $columns, true);
            foreach (array_keys((array) ($e['fill'] ?? [])) as $col) { if (!$has((string) $col)) { $errors[] = "$at: fill names $col, not a column"; } }
            foreach ((array) ($e['numbers'] ?? []) as $r) { if (!$has((string) ($r['column'] ?? ''))) { $errors[] = "$at: numbers names " . ($r['column'] ?? '?') . ', not a column'; } }
            foreach ((array) ($e['unique'] ?? []) as $col) { if (!$has((string) $col)) { $errors[] = "$at: unique names $col, not a column"; } }
            foreach ((array) ($e['year']['columns'] ?? []) as $col) { if (!$has((string) $col)) { $errors[] = "$at: year names $col, not a column"; } }
            if (isset($e['date'])) {
                if (($e['date']['columns'] ?? []) === []) { $errors[] = "$at: date names no column"; }
                foreach ((array) ($e['date']['columns'] ?? []) as $col) { if (!$has((string) $col)) { $errors[] = "$at: date names $col, not a column"; } }
                foreach (['after', 'before'] as $k) {
                    if (isset($e['date'][$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $e['date'][$k]) !== 1) { $errors[] = "$at: date.$k is no day (YYYY-MM-DD)"; }
                }
                if (!isset($e['date']['after']) && !isset($e['date']['before'])) { $errors[] = "$at: date bounds nothing (after, before)"; }
            }
            foreach ((array) ($e['must_include_in'] ?? []) as $col) { if (!$has((string) $col)) { $errors[] = "$at: must_include_in names $col, not a column"; } }
            foreach (['name_column'] as $k) { if (isset($c[$k]) && !$has((string) $c[$k])) { $errors[] = "$at: $k names {$c[$k]}, not a column"; } }
            $patterns = [];
            foreach ((array) ($e['kind']['wrong'] ?? []) as $r) { $patterns[] = is_array($r) ? (string) ($r['pattern'] ?? '') : (string) $r; if (is_array($r) && isset($r['column']) && !$has((string) $r['column'])) { $errors[] = "$at: kind.wrong names {$r['column']}, not a column"; } }
            foreach ((array) ($e['kind']['doubtful_without'] ?? []) as $p) { $patterns[] = (string) $p; }
            foreach ((array) ($e['kind']['doubtful_if'] ?? []) as $r) { if (isset($r['pattern'])) { $patterns[] = (string) $r['pattern']; } if (!$has((string) ($r['column'] ?? ''))) { $errors[] = "$at: kind.doubtful_if names " . ($r['column'] ?? '?') . ', not a column'; } }
            foreach ((array) ($e['kind']['doubtful_if_empty'] ?? []) as $col) { if (!$has((string) $col)) { $errors[] = "$at: kind.doubtful_if_empty names $col, not a column"; } }
            foreach ((array) ($e['kind']['require'] ?? []) as $r) {
                $patterns[] = (string) ($r['pattern'] ?? '');
                if (!$has((string) ($r['column'] ?? ''))) { $errors[] = "$at: kind.require names " . ($r['column'] ?? '?') . ', not a column'; }
            }
            foreach ((array) ($c['apart_by'] ?? []) as $col) { if (!$has((string) $col)) { $errors[] = "$at: apart_by names $col, not a column"; } }
            if (isset($e['place']['postcode_pattern'])) { $patterns[] = (string) $e['place']['postcode_pattern']; }
            foreach ($patterns as $p) {
                if ($p === '' || @preg_match('/' . str_replace('/', '\/', $p) . '/iu', '') === false) { $errors[] = "$at: the pattern \"$p\" does not compile"; }
            }
            foreach ((array) ($e['must_include'] ?? []) as $m) { if (!is_string($m) || trim($m) === '') { $errors[] = "$at: must_include holds an empty name"; } }
        }
        foreach ((array) ($data['planning']['models'] ?? []) as $model => $p) {
            if ($model === '_note') { continue; }
            if (!Mode::knownModel((string) $model)) { $errors[] = "planning: $model is no Claude model the price table has"; }
            if ((float) ($p['usd'] ?? 0) <= 0 || (float) ($p['reserve_usd'] ?? 0) < (float) ($p['usd'] ?? 0)) { $errors[] = "planning: $model needs usd above 0 and a reserve_usd at least its usd"; }
        }
        $prod = (array) ($data['modes']['production'] ?? []);
        if (isset($prod['case_ai_usd']) && ((float) $prod['case_ai_usd'] <= 0 || (float) $prod['case_ai_usd'] > 2.0)) { $errors[] = 'modes.production: case_ai_usd above 0, at most 2.00'; }
        if (isset($prod['stop_margin_usd']) && (float) $prod['stop_margin_usd'] < 0) { $errors[] = 'modes.production: stop_margin_usd at least 0'; }
        $features = array_keys(\App\Lib\Harvester\Strictness::features());
        foreach ((array) ($prod['features_on'] ?? []) as $f) { if (!in_array((string) $f, $features, true)) { $errors[] = "modes.production: features_on names $f, no feature of app/Config/strictness.json"; } }
        return $errors;
    }

    /** @param array<string, mixed> $base @param array<string, mixed> $over @return array<string, mixed> */
    private static function merge(array $base, array $over): array
    {
        foreach ($over as $k => $v) {
            $base[$k] = is_array($v) && !array_is_list($v) && is_array($base[$k] ?? null) && !array_is_list($base[$k]) ? self::merge($base[$k], $v) : $v;
        }
        return $base;
    }
}
