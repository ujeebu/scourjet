<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * How far a row in the table is confirmed against the request (Simo, 2026-12-08: "Keep, mark, export choice").
 *
 * A row is cut only for a reason that contradicts the request: a value outside a range it names, outside the search's
 * location, not the kind of thing asked for, a duplicate, or the person's own cut. Never because something could not be
 * confirmed: what could not be stays in the table, marked on its cell with its reason in plain words:
 * - a value for a range the request names that is unknown (no whole date: "4 days ago") or not shown on a saved page
 *   (RelevanceCuts::applyRanges: notes.unconfirmed, code RequestRanges::CODE);
 * - a condition the request requires of every row that no page settles (applyConditions: notes.unconfirmed, code
 *   RequestConditions::CODE);
 * - a check that left the row unconfirmed (RowChecks: a flag on a value's sources).
 * A qualifier of the item the request names that its values leave unsettled (applyItem: notes.item, "a topic") is no
 * such reason: it was never one that kept a row out of the results, and it stays as it was.
 * A row with none of them is Confirmed; with one or more, Partly confirmed. A row the person kept or restored is
 * Confirmed: they vouched for it. A cut row has no level.
 *
 * The engine keeps trying: a partly confirmed row is followed to its own page by the next passes (RelevanceCuts::
 * waitsForFill, its leads); the pass end that reads its value confirmed takes the mark off, one that reads it outside
 * the range cuts it with that reason.
 *
 * The table shows every row that is not cut; the count says how many are confirmed ("33 rows · 8 confirmed"); an export,
 * a share link and the API give the confirmed rows unless all are asked for.
 */
final class RowConfirmation
{
    /** A row's level: every condition the request names is checked from a source. */
    public const CONFIRMED = 'confirmed';

    /** A row's level: one or more is not confirmed. */
    public const PARTLY = 'partly';

    /** The note a range's or a condition's unconfirmed value is kept in: {column: {code, value, url, condition?}}. */
    public const NOTE = 'unconfirmed';

    /**
     * What on the row is not confirmed, each with the column it is about (null for the row as a whole) and its reason in
     * plain words: 'Posted date not confirmed: read as "4 days ago" on Google Jobs'. [] for a confirmed row, a kept one
     * (the person vouched for it) or a cut one.
     *
     * @return list<array{field: ?string, text: string}>
     */
    public static function unconfirmed(DatasetRow $r): array
    {
        if ($r->reviewState !== 'pending') { return []; }
        $out = [];
        $seen = [];
        foreach ((array) ($r->notes[self::NOTE] ?? []) as $field => $mark) {
            if (!is_array($mark) || isset($seen[(string) $field])) { continue; }
            $seen[(string) $field] = true;
            $out[] = ['field' => (string) $field, 'text' => self::valueText($r, (string) $field, $mark)];
        }
        foreach (RowChecks::reasons($r) as $field => $why) {
            if (isset($seen[(string) $field])) { continue; }
            $seen[(string) $field] = true;
            $out[] = ['field' => (string) $field !== '' ? (string) $field : null, 'text' => 'Not confirmed: ' . self::lcfirstWord($why)];
        }
        return $out;
    }

    /** The row's level: CONFIRMED or PARTLY, null for a cut row. */
    public static function level(DatasetRow $r): ?string
    {
        if ($r->reviewState === 'cut') { return null; }
        return self::unconfirmed($r) === [] ? self::CONFIRMED : self::PARTLY;
    }

    /** True for a row in the table with every condition the request names confirmed (or kept by the person). */
    public static function confirmed(DatasetRow $r): bool
    {
        return self::level($r) === self::CONFIRMED;
    }

    /** True for a row in the table with one or more conditions not confirmed. */
    public static function partly(DatasetRow $r): bool
    {
        return self::level($r) === self::PARTLY;
    }

    /**
     * The export's Confirmed cell: "yes", or "partly: " and what is not confirmed, in plain words ('' for a cut row).
     */
    public static function exportCell(DatasetRow $r): string
    {
        if ($r->reviewState === 'cut') { return ''; }
        $texts = array_column(self::unconfirmed($r), 'text');
        return $texts === [] ? 'yes' : 'partly: ' . implode('; ', $texts);
    }

    /** The export's Confirmed column's header. */
    public const EXPORT_COLUMN = 'confirmed';

    /**
     * Each column's reason, for the cell marks (a row-wide reason on its first column), and the row's reasons in one line.
     *
     * @param list<string> $columns the columns the grid shows, in order
     * @return array{cells: list<?string>, said: string}
     */
    public static function marks(DatasetRow $r, array $columns): array
    {
        $cells = array_fill(0, count($columns), null);
        $all = self::unconfirmed($r);
        foreach ($all as $u) {
            if ($cells === []) { break; }
            $i = $u['field'] !== null ? array_search($u['field'], $columns, true) : false;
            if ($i === false) { $i = 0; }
            $cells[$i] = $cells[$i] === null ? $u['text'] : $cells[$i] . '; ' . $u['text'];
        }
        return ['cells' => $cells, 'said' => implode('; ', array_column($all, 'text'))];
    }

    /**
     * The words of a value not confirmed: '<Column> not confirmed: read as "<value>" on <source>', or '... no page read
     * gives it' when the row has no value for it.
     *
     * @param array<string, mixed> $mark the note's entry (value, url: what was read and where, when the row has none now)
     */
    private static function valueText(DatasetRow $r, string $field, array $mark): string
    {
        $label = Workbook::label($field);
        $value = self::scalar($r->fields[$field] ?? null);
        if ($value === '') { $value = self::scalar($mark['value'] ?? null); }
        if ($value === '') { return $label . ' not confirmed: no page read gives it'; }
        $shown = mb_strlen($value) > 60 ? rtrim(mb_substr($value, 0, 57)) . '...' : $value;
        $source = self::sourceOf($r, $field, $value, self::scalar($mark['url'] ?? null));
        // A value read outside the range where no page a cut needs shows it: what it looks like, never a bare "not confirmed"
        // ("Posted more than 30 days ago (34 days ago) on jobs.example, not confirmed"; the cell has the value itself).
        $looks = self::scalar($mark['looks'] ?? null);
        if ($looks !== '') { return $looks . ($source !== '' ? ' on ' . $source : '') . ', not confirmed'; }
        return $label . ' not confirmed: read as "' . $shown . '"' . ($source !== '' ? ' on ' . $source : '');
    }

    /** Where the value was read: the first page of its sources that gives it, else the note's page, else the row's own source. */
    private static function sourceOf(DatasetRow $r, string $field, string $value, string $url): string
    {
        foreach ((array) ($r->fieldSources[$field] ?? []) as $e) {
            if (!is_array($e) || self::scalar($e['value'] ?? null) !== $value) { continue; }
            $name = self::siteName(self::scalar($e['host'] ?? null), self::scalar($e['url'] ?? null));
            if ($name !== '') { return $name; }
        }
        if ($url !== '' && ($name = self::siteName('', $url)) !== '') { return $name; }
        return self::siteName(self::scalar($r->source['host'] ?? null), self::scalar($r->source['url'] ?? null));
    }

    /**
     * A site as a person names it: its bare host ("clinic.example"), a Google search's own kind of result by its name
     * ("Google Jobs", "Google Maps").
     */
    public static function siteName(string $host, string $url): string
    {
        $host = strtolower(trim($host));
        if ($host === '' && $url !== '') { $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: '')); }
        $host = (string) preg_replace('/^www\./', '', $host);
        if ($host === '') { return ''; }
        if (preg_match('/^google\.[a-z.]+$/', $host) === 1) {
            if (preg_match('#(ibp=htl;jobs|[?&]udm=8\b|/jobs\b)#i', $url) === 1) { return 'Google Jobs'; }
            if (preg_match('#(/maps\b|[?&]tbm=lcl\b)#i', $url) === 1) { return 'Google Maps'; }
            return 'Google';
        }
        return $host;
    }

    private static function scalar(mixed $v): string
    {
        if (is_bool($v)) { return $v ? 'yes' : 'no'; }
        return is_scalar($v) ? trim((string) $v) : '';
    }

    /** A reason's first word lower-cased (an acronym kept), to follow "Not confirmed: ". */
    private static function lcfirstWord(string $s): string
    {
        return preg_match('/^[A-Z][a-z]/', $s) === 1 ? lcfirst($s) : $s;
    }
}
