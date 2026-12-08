<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * The rows a run found, as the table shows them: not cut (by the person, by a check, or held over the row limit as a lead),
 * confirmed or partly confirmed (RowConfirmation); the export has the confirmed ones unless all are asked for. A run's
 * summary counts every row it stored (newRows: the engine's own measure, the leads it stored past the row target too);
 * what the person is told a run or a search found (the bell, the email, the run blocks) counts these, by the run that found
 * them (a row's cycle), and says how many are confirmed.
 */
final class ResultRows
{
    /** True for a row the table shows as found (confirmed or partly confirmed). */
    public static function is(DatasetRow $r): bool
    {
        return $r->reviewState !== 'cut';
    }

    /** True for a row the table shows as found and confirmed: what the default export, a share link and the API give. */
    public static function confirmed(DatasetRow $r): bool
    {
        return RowConfirmation::confirmed($r);
    }

    /**
     * The rows found and how many of them are confirmed.
     *
     * @param iterable<DatasetRow> $rows the dataset's rows (cut ones may be in it: they count for nothing)
     * @return array{rows: int, confirmed: int}
     */
    public static function counts(iterable $rows): array
    {
        $out = ['rows' => 0, 'confirmed' => 0];
        foreach ($rows as $r) {
            if (!self::is($r)) { continue; }
            $out['rows']++;
            if (RowConfirmation::confirmed($r)) { $out['confirmed']++; }
        }
        return $out;
    }

    /**
     * "33 rows, 8 confirmed", "1 row, confirmed", "12 rows, all confirmed", "No rows": a count of rows found as the bell, the
     * email and the run summaries say it. $sep joins the two parts (", " in a sentence, " · " on a toolbar).
     */
    public static function said(int $rows, ?int $confirmed, string $sep = ', '): string
    {
        $head = number_format($rows) . ' ' . ($rows === 1 ? 'row' : 'rows');
        if ($confirmed === null || $rows === 0) { return $head; }
        $confirmed = max(0, min($rows, $confirmed));
        if ($confirmed === $rows) { return $head . $sep . ($rows === 1 ? 'confirmed' : 'all confirmed'); }
        return $head . $sep . number_format($confirmed) . ' confirmed';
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
     * Each run's confirmed results, by its id, as perRun counts its results: null for a run sharing its number with another
     * (its summary does not say).
     *
     * @param iterable<\App\Lib\Harvester\Domain\Run> $runs
     * @param iterable<DatasetRow> $rows the dataset's rows, cut ones included
     * @return array<string, ?int> run id => its confirmed results
     */
    public static function confirmedPerRun(iterable $runs, iterable $rows): array
    {
        $runs = is_array($runs) ? $runs : iterator_to_array($runs, false);
        $by = [];
        foreach ($rows as $r) {
            if (self::confirmed($r)) { $by[$r->cycle] = ($by[$r->cycle] ?? 0) + 1; }
        }
        $shared = array_count_values(array_map(static fn($r): int => (int) $r->cycle, $runs));
        $out = [];
        foreach ($runs as $r) {
            $out[(string) $r->id] = ($shared[(int) $r->cycle] ?? 0) === 1 ? (int) ($by[(int) $r->cycle] ?? 0) : null;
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
        return self::countsOfCycles($rows, $cycles)['rows'];
    }

    /**
     * The results the runs numbered $cycles found (a search's passes), and how many of them are confirmed.
     *
     * @param iterable<DatasetRow> $rows
     * @param list<int> $cycles
     * @return array{rows: int, confirmed: int}
     */
    public static function countsOfCycles(iterable $rows, array $cycles): array
    {
        $in = array_flip(array_map('intval', $cycles));
        $out = ['rows' => 0, 'confirmed' => 0];
        foreach ($rows as $r) {
            if (!self::is($r) || !isset($in[(int) $r->cycle])) { continue; }
            $out['rows']++;
            if (RowConfirmation::confirmed($r)) { $out['confirmed']++; }
        }
        return $out;
    }
}
