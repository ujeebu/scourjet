<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * The rows a run found, as the table shows them and the export has them: not cut (by the person, by a check, or held over
 * the row limit as a lead) and not waiting for the person's check (RowChecks). A run's summary counts every row it stored
 * (newRows: the engine's own measure, the leads it stored past the row target too); what the person is told a run or a
 * search found (the bell, the email, the run blocks, Usage's "New rows per run") counts these, by the run that found them
 * (a row's cycle).
 */
final class ResultRows
{
    /** True for a row the table shows as found and the export has. */
    public static function is(DatasetRow $r): bool
    {
        return $r->reviewState !== 'cut' && !RowChecks::needsCheck($r);
    }

    /**
     * @param iterable<DatasetRow> $rows the dataset's rows (cut ones may be in it: they count for nothing)
     * @return array<int, int> a run's number (its cycle) => the results it found
     */
    public static function byCycle(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (self::is($r)) { $out[$r->cycle] = ($out[$r->cycle] ?? 0) + 1; }
        }
        return $out;
    }

    /**
     * Each run's results, by its id: the rows of its number (its cycle) as the table has them. A run sharing its number with
     * another (an older record's passes) says what its summary stored, and one with no summary yet what it stored so far.
     *
     * @param iterable<\App\Lib\Harvester\Domain\Run> $runs
     * @param iterable<DatasetRow> $rows the dataset's rows, cut ones included
     * @return array<string, int> run id => its results
     */
    public static function perRun(iterable $runs, iterable $rows): array
    {
        $runs = is_array($runs) ? $runs : iterator_to_array($runs, false);
        $by = self::byCycle($rows);
        $shared = array_count_values(array_map(static fn($r): int => (int) $r->cycle, $runs));
        $out = [];
        foreach ($runs as $r) {
            $out[(string) $r->id] = ($shared[(int) $r->cycle] ?? 0) === 1 || !isset($r->summary['newRows'])
                ? (int) ($by[(int) $r->cycle] ?? 0) : (int) $r->summary['newRows'];
        }
        return $out;
    }

    /**
     * The columns the table shows (its identity and the hidden ones aside) that no result has a value in, by their labels in
     * schema order; [] while there is no result. A column the request's criterion made (a yes/no "Independent") that nothing
     * could read is said so at the search's finish, never left for the person to find.
     *
     * @param iterable<DatasetRow> $rows the dataset's rows, cut ones included (they count for nothing)
     * @return list<string>
     */
    public static function emptyColumns(\App\Lib\Harvester\Domain\Dataset $ds, iterable $rows): array
    {
        $identity = \App\Lib\Harvester\Entity\Normalizer::identityFieldName($ds->schema);
        $open = array_fill_keys(array_values(array_diff(Workbook::columns($ds), Workbook::hidden($ds), [$identity])), true);
        $any = false;
        foreach ($rows as $r) {
            if (!self::is($r)) { continue; }
            $any = true;
            foreach (array_keys($open) as $c) {
                $v = $r->fields[$c] ?? null;
                if ($v !== null && $v !== [] && !(is_string($v) && trim($v) === '')) { unset($open[$c]); }
            }
            if ($open === []) { return []; }
        }
        return $any ? array_map(static fn($c): string => Workbook::label((string) $c), array_keys($open)) : [];
    }

    /** "No row has a value for Independent." / "... for Independent or Opening hours." ('' for none). @param list<string> $labels */
    public static function emptySentence(array $labels): string
    {
        if ($labels === []) { return ''; }
        $last = array_pop($labels);
        return 'No row has a value for ' . ($labels !== [] ? implode(', ', $labels) . ' or ' : '') . $last . '.';
    }

    /**
     * The results the runs numbered $cycles found (a search's passes).
     *
     * @param iterable<DatasetRow> $rows
     * @param list<int> $cycles
     */
    public static function ofCycles(iterable $rows, array $cycles): int
    {
        $by = self::byCycle($rows);
        $n = 0;
        foreach (array_unique($cycles) as $c) { $n += (int) ($by[(int) $c] ?? 0); }
        return $n;
    }
}
