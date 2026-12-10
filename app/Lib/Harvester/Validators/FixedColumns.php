<?php
namespace App\Lib\Harvester\Validators;

use App\Lib\Harvester\Language\TextUnits;

/**
 * A column the request already fixes for every row holds nothing a reader can use: "Dentistes au
 * Maroc" drafted with a `pays` column (prod, 2026-12-09) held no value in any of its 1,759 rows,
 * and as a high-priority column at 0% coverage the pass kept counting it as a gap; three of the four
 * single-country searches on prod had such a country column, none asked for. The drafter is told
 * never to add one and marks each column it drafts `fixed` when every row would hold the same value
 * in it because the request says so (ConfigSynthesizer::FIXED_RULES); a marked column is dropped
 * here, said in the plan (sources.fixed_columns), never silently (the parked change fixed_columns).
 *
 * Never dropped, whatever the mark: what one row is (its identity) or a required column, a column
 * the user named, one a condition or a range of the request applies to, one the dedup key reads,
 * and the qualifiers of the one item the request names (fixed by design: they check each offer is
 * that item, Entity\ItemQualifiers). Every mark comes from the drafted schema as data: nothing here
 * names a column.
 */
final class FixedColumns
{
    /** The parked change that drops the columns the drafter marks fixed (app/Config/parked.json). */
    public const SWITCH = 'fixed_columns';

    /** Why a column was dropped (sources.fixed_columns). */
    public const WHY = 'the request fixes its value for every row';

    /**
     * The schema without the columns the drafter marked fixed, and those it dropped.
     *
     * @param list<array<string,mixed>> $schema the schema as drafted
     * @param array<string,array<string,mixed>> $drafted the drafter's own columns by name, with their marks
     * @param list<string> $keep the columns that stay whatever their mark (the user's, the conditions' and ranges', the dedup key's, the item's)
     * @return array{0: list<array<string,mixed>>, 1: list<array{column: string, why: string}>}
     */
    public static function dropped(array $schema, array $drafted, array $keep): array
    {
        $kept = [];
        foreach ($keep as $name) { $kept[TextUnits::columnKey((string) $name)] = true; }
        $out = [];
        $dropped = [];
        foreach ($schema as $f) {
            $name = (string) ($f['name'] ?? '');
            $fixed = ($drafted[$name]['fixed'] ?? false) === true;
            if (!$fixed || ($f['role'] ?? '') === 'identity' || ($f['required'] ?? false) === true || isset($kept[TextUnits::columnKey($name)])) {
                $out[] = $f;
                continue;
            }
            $dropped[] = ['column' => $name, 'why' => self::WHY];
        }
        // Never a schema without a column (a draft whose every column was marked): it stays as drafted.
        return $out === [] ? [$schema, []] : [$out, $dropped];
    }

    /**
     * The column names a dedup key reads: each candidate as written, its "a+b" parts split.
     *
     * @param list<string> $dedupKey
     * @return list<string>
     */
    public static function dedupColumns(array $dedupKey): array
    {
        $out = [];
        foreach ($dedupKey as $k) {
            foreach (explode('+', (string) $k) as $part) {
                if (trim($part) !== '') { $out[] = trim($part); }
            }
        }
        return $out;
    }
}
