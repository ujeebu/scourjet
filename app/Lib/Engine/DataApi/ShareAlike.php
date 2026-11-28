<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * Share-alike data in a search's columns (a description's `terms.share_alike`: ODbL-1.0, CC-BY-SA-4.0; docs/data-apis.md,
 * "Format additions"). Such data may be sold, but under its licence, and the licence's reach depends on how a column is made:
 * a column whose values are all the share-alike source's, or all others', keeps the other values out of it (a "collective
 * database" in ODbL's words); a column that takes the share-alike source's value in some rows and another source's in others
 * is a derivative of it, and the licence then covers the whole column. Nothing here keeps a column apart (the pass reads every
 * source); a mixed column is never silent: columns() and mixed() say which, note() says it in an export's attribution column.
 */
final class ShareAlike
{
    /**
     * The columns that hold share-alike values: their licences, the APIs they come from, and whether the column also holds
     * values from other sources (`mixed`). A column with no share-alike value is not listed.
     *
     * @param iterable<DatasetRow> $rows
     * @param list<string> $columns
     * @return array<string, array{licences: list<string>, apis: list<string>, mixed: bool}>
     */
    public static function columns(iterable $rows, array $columns, ?DataApis $apis = null): array
    {
        $licences = [];
        $names = [];
        $other = [];
        foreach ($rows as $r) {
            foreach ($columns as $c) {
                $v = self::text($r->fields[$c] ?? null);
                if ($v === '') { continue; }
                $share = self::licencesOf($r, $c, $v, $apis);
                if ($share === []) { $other[$c] = true; continue; }
                foreach ($share as $licence => $api) { $licences[$c][$licence] = true; $names[$c][$api] = true; }
            }
        }
        $out = [];
        foreach ($columns as $c) {
            if (!isset($licences[$c])) { continue; }
            $out[$c] = ['licences' => array_keys($licences[$c]), 'apis' => array_keys($names[$c]), 'mixed' => isset($other[$c])];
        }
        return $out;
    }

    /**
     * The mixed columns (columns()'s `mixed`), each with its licences joined: what an export says on each row with a value in it.
     *
     * @param iterable<DatasetRow> $rows
     * @param list<string> $columns
     * @return array<string, string> column => licence(s)
     */
    public static function mixed(iterable $rows, array $columns, ?DataApis $apis = null): array
    {
        $out = [];
        foreach (self::columns($rows, $columns, $apis) as $c => $x) {
            if ($x['mixed']) { $out[$c] = implode(', ', $x['licences']); }
        }
        return $out;
    }

    /**
     * What a row's export says of the mixed columns it has a value in: "ODbL-1.0 covers the column Phone (it mixes OSM's values
     * with other sources')"; '' when none.
     *
     * @param array<string, string> $mixed column => licence(s) (mixed())
     * @param array<string, string> $from column => the share-alike APIs' names
     */
    public static function note(DatasetRow $r, array $mixed, array $from): string
    {
        $out = [];
        foreach ($mixed as $c => $licence) {
            if (self::text($r->fields[$c] ?? null) === '') { continue; }
            $out[] = $licence . ' covers the column ' . $c . ' (it mixes ' . ($from[$c] ?? 'its') . "'s values with other sources')";
        }
        return implode('; ', $out);
    }

    /**
     * What an export marks (the parked data_api_terms; none off): its mixed columns' licences and the APIs behind them, read
     * once for all its rows (Workbook::exportRow's `marks`).
     *
     * @param list<DatasetRow> $rows
     * @param list<string> $columns
     * @return array{mixed: array<string, string>, from: array<string, string>}
     */
    public static function marks(array $rows, array $columns, ?DataApis $apis = null): array
    {
        if (!ApiTerms::on()) { return ['mixed' => [], 'from' => []]; }
        $mixed = [];
        $from = [];
        foreach (self::columns($rows, $columns, $apis) as $c => $x) {
            if (!$x['mixed']) { continue; }
            $mixed[$c] = implode(', ', $x['licences']);
            $from[$c] = implode(', ', $x['apis']);
        }
        return ['mixed' => $mixed, 'from' => $from];
    }

    /**
     * The APIs' names behind each mixed column (for note()).
     *
     * @param iterable<DatasetRow> $rows
     * @param list<string> $columns
     * @return array<string, string>
     */
    public static function sources(iterable $rows, array $columns, ?DataApis $apis = null): array
    {
        $out = [];
        foreach (self::columns($rows, $columns, $apis) as $c => $x) {
            if ($x['mixed']) { $out[$c] = implode(', ', $x['apis']); }
        }
        return $out;
    }

    /** @return array<string, string> licence => the API's name, for the share-alike sources that give the cell's value */
    private static function licencesOf(DatasetRow $r, string $column, string $value, ?DataApis $apis): array
    {
        $out = [];
        foreach ((array) ($r->fieldSources[$column] ?? []) as $e) {
            if (!is_array($e) || self::text($e['value'] ?? null) !== $value) { continue; }
            $api = ValueExpiry::apiOf($e, $apis);
            $licence = $api?->terms()->shareAlike() ?? '';
            if ($licence !== '') { $out[$licence] = $api->name(); }
        }
        return $out;
    }

    private static function text(mixed $v): string
    {
        if ($v === null || $v === []) { return ''; }
        if (is_array($v)) { return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
        return is_bool($v) ? ($v ? 'yes' : 'no') : trim((string) $v);
    }
}
