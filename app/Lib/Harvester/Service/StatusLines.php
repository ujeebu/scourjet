<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Read\OpeningHours;

/**
 * An opening-hours column never holds a place's status at read time ("Open · Closes 9 PM": Read\OpeningHours::isStatusLine).
 * New Maps reads give none (UjeebuProvider: a place's weekly hours or nothing); the rows stored before hold it, and a merge
 * keeps a filled value, so a search's stored rows are cleared of it: the value is taken out of the column and out of the
 * column's sources, which leaves the cell empty for a fill or a later read with the place's weekly hours. Run at each pass end
 * (RelevanceCuts::apply) and with every re-match (Rematch: a pass's start and Setup's Merge duplicates): local and free.
 */
final class StatusLines
{
    /** Clears the status lines out of $ds's opening-hours columns. @return list<string> the rows changed */
    public static function clear(Rows $rows, Dataset $ds): array
    {
        $columns = [];
        foreach ($ds->schema as $f) {
            [$name] = \App\Lib\Harvester\Entity\Normalizer::describe($f);
            if ($name !== '' && OpeningHours::hoursColumn($name)) { $columns[] = $name; }
        }
        if ($columns === []) { return []; }
        $changed = [];
        foreach ($rows->rows($ds->id, ['includeCut' => true]) as $row) {
            if (self::lines($row, $columns) === []) { continue; }
            $saved = $rows->updateRow($ds->id, $row->id, static function (DatasetRow $r) use ($columns): ?DatasetRow {
                $todo = self::lines($r, $columns);
                if ($todo === []) { return null; }
                $fields = $r->fields;
                $sources = $r->fieldSources;
                foreach ($todo as $c) {
                    $fields[$c] = null;
                    $kept = array_values(array_filter((array) ($sources[$c] ?? []), static fn($e): bool
                        => !(is_array($e) && is_string($e['value'] ?? null) && OpeningHours::isStatusLine($e['value']))));
                    if ($kept === []) { unset($sources[$c]); } else { $sources[$c] = $kept; }
                }
                return $r->with(['fields' => $fields, 'fieldSources' => $sources]);
            });
            if ($saved !== null) { $changed[] = $row->id; }
        }
        return $changed;
    }

    /** The columns of $row whose value is a status line. @param list<string> $columns @return list<string> */
    private static function lines(DatasetRow $row, array $columns): array
    {
        $out = [];
        foreach ($columns as $c) {
            $v = $row->fields[$c] ?? null;
            if (is_string($v) && OpeningHours::isStatusLine($v)) { $out[] = $c; }
        }
        return $out;
    }
}
