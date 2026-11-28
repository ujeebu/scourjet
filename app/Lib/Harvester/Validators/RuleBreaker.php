<?php
namespace App\Lib\Harvester\Validators;

/**
 * The circuit breaker of the plan-written field rules: a rule that rejects almost every value the
 * reader extracted for its column in a pass (at least SHARE of at least MIN values) is a bad rule,
 * not bad data. It is switched off for the dataset: the values it rejected are given back, and a
 * plain notice says so. Only the checks are counted (a rule from the user's own request filters
 * rows and never rejects a value: RequestRanges), and only a value the rule alone rejected (one
 * its type's own validator accepts).
 *
 * Twice a plan-written rule emptied a whole search: a text field's `min` read as a number, and a
 * retailer name that "must contain" a word retailers' names seldom hold.
 */
final class RuleBreaker
{
    /** The share of a column's values a rule must reject to be switched off. */
    public const SHARE = 0.8;
    /** The fewest values of a column seen before a rule can be switched off. */
    public const MIN = 10;

    /** @var array<string, array{seen:int, rejected:int, rules:array<string,mixed>}> field => its tally this pass */
    private array $tally = [];
    /** @var array<string, array{rules:array<string,mixed>, seen:int, rejected:int}> field => the rules switched off */
    private array $off = [];
    /** @var list<string> fields switched off and not yet handed out by tripped() */
    private array $fresh = [];

    /**
     * One value of $field checked by $rules: $rejected when the rules alone turned it down.
     *
     * @param array<string,mixed> $rules the field's checks
     */
    public function seen(string $field, array $rules, bool $rejected): void
    {
        if (isset($this->off[$field]) || $rules === [] || !\App\Lib\Harvester\Strictness::on('breaker')) {
            return;
        }
        $t = $this->tally[$field] ?? ['seen' => 0, 'rejected' => 0, 'rules' => $rules];
        $t['seen']++;
        if ($rejected) { $t['rejected']++; }
        $t['rules'] = $rules;
        $this->tally[$field] = $t;
        if ($t['seen'] >= self::MIN && $t['rejected'] >= self::SHARE * $t['seen']) {
            $this->off[$field] = ['rules' => $t['rules'], 'seen' => $t['seen'], 'rejected' => $t['rejected']];
            $this->fresh[] = $field;
        }
    }

    /** True once $field's rules are switched off. */
    public function isOff(string $field): bool
    {
        return isset($this->off[$field]);
    }

    /**
     * The fields whose rules were switched off since the last call.
     *
     * @return list<string>
     */
    public function tripped(): array
    {
        $out = $this->fresh;
        $this->fresh = [];
        return $out;
    }

    /** @return array<string, array{rules:array<string,mixed>, seen:int, rejected:int}> field => the rules switched off this pass */
    public function off(): array
    {
        return $this->off;
    }

    /** The plain notice for a rule switched off on $field. */
    public function notice(string $field): string
    {
        $o = $this->off[$field] ?? ['rules' => [], 'seen' => 0, 'rejected' => 0];
        return 'A rule on ' . $field . ' was rejecting almost every value (' . $o['rejected'] . ' of ' . $o['seen']
            . '), so it was turned off: ' . self::describe($o['rules']);
    }

    /** @param array<string,mixed> $rules */
    public static function describe(array $rules): string
    {
        $parts = [];
        foreach ($rules as $k => $v) {
            $parts[] = $k . ' ' . (is_array($v) ? implode(', ', array_map('strval', $v)) : (string) (is_bool($v) ? ($v ? 'true' : 'false') : $v));
        }
        return implode('; ', $parts);
    }

    /**
     * A stored schema with the rules switched off moved out of each field's `rules` into its
     * `rules_off` (what was turned off, why and when): every later read of the dataset checks
     * values without them, and the schema still shows them.
     *
     * @param list<array<string,mixed>> $schema
     * @param array<string, array{rules:array<string,mixed>, seen:int, rejected:int}> $off
     * @return list<array<string,mixed>>
     */
    public static function switchOff(array $schema, array $off, string $at): array
    {
        foreach ($schema as $i => $f) {
            $name = (string) ($f['name'] ?? '');
            if ($name === '' || !isset($off[$name])) { continue; }
            $rules = (array) ($f['rules'] ?? []);
            $gone = array_intersect_key($rules, $off[$name]['rules']);
            if ($gone === []) { continue; }
            $f['rules'] = array_diff_key($rules, $gone);
            if ($f['rules'] === []) { unset($f['rules']); }
            $f['rules_off'] = array_merge((array) ($f['rules_off'] ?? []), [[
                'rules' => $gone, 'at' => $at,
                'why' => 'rejected ' . $off[$name]['rejected'] . ' of ' . $off[$name]['seen'] . ' values read for the column',
            ]]);
            $schema[$i] = $f;
        }
        return $schema;
    }
}
