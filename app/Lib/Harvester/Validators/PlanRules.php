<?php
namespace App\Lib\Harvester\Validators;

/**
 * The field rules a drafted schema is given, checked before any search: a rule that restates the
 * column's name ("retailer_name must contain 'retailer'") checks nothing, and a rule the column's
 * own example values fail (the drafter's examples of the values sources write) would reject the
 * values it was written for. Either is set aside in the field's `rules_off` with the reason, never
 * applied; a rule the user's request names (RequestRanges) is never set aside.
 */
final class PlanRules
{
    /** The checks a rule set holds that values can be tested against. */
    private const TESTED = ['contains', 'regex', 'in', 'min', 'max'];

    /**
     * @param array<string,mixed> $field a drafted schema field (name, type, rules)
     * @param list<mixed> $examples the drafter's example values for the field
     * @param array<string,mixed> $requested the field's rules that come from the request (RequestRanges::of)
     * @return array<string,mixed> the field, with the rules set aside moved to `rules_off`
     */
    public static function checked(array $field, array $examples, array $requested = []): array
    {
        $name = (string) ($field['name'] ?? '');
        $rules = (array) ($field['rules'] ?? []);
        $off = [];
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $needle = is_scalar($rules['contains'] ?? null) ? mb_strtolower(trim((string) $rules['contains'])) : '';
        if ($needle !== '' && in_array($needle, $words, true) && !isset($requested['contains'])) {
            $off[] = ['rules' => ['contains' => $rules['contains']], 'why' => 'it restates the column name'];
            unset($rules['contains']);
        }
        $examples = array_values(array_filter(array_map(static fn($e): string => is_scalar($e) ? trim((string) $e) : '', $examples), 'strlen'));
        foreach (self::TESTED as $k) {
            if ($examples === [] || !array_key_exists($k, $rules) || isset($requested[$k])) { continue; }
            $one = $k === 'min' || $k === 'max' ? array_intersect_key($rules, ['min' => 1, 'max' => 1]) : [$k => $rules[$k]];
            $failed = array_values(array_filter($examples, static fn(string $e): bool => !(new RuleValidator($one, isset($field['type']) ? (string) $field['type'] : null))->validate($e)->valid));
            if ($failed !== []) {
                $off[] = ['rules' => $one, 'why' => 'the column\'s own example "' . $failed[0] . '" fails it'];
                $rules = array_diff_key($rules, $one);
            }
        }
        if ($off === []) { return $field; }
        $field['rules'] = $rules;
        if ($rules === []) { unset($field['rules']); }
        $field['rules_off'] = array_merge((array) ($field['rules_off'] ?? []), $off);
        return $field;
    }
}
