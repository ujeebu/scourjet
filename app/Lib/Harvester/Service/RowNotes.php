<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Engine\Evidence\EntityCheck;
use App\Lib\Harvester\Domain\DatasetRow;

/**
 * A steering note about one row, from its ✎ on the workbook (operator, 2026-11-29: "a note button where user adds a steering
 * note for a specific row"). It is an ordinary steering note (SteeringNotes), saved through the steering path
 * (DatasetController::steer with row=), its words led by the row they are about, so the interpreter, "Your notes" and the
 * feed say which row is meant: About the row "Shop A" (shops.example): <the person's words>.
 *
 * The row keeps the note's id and the person's words in its notes (KEY), so its ✎ shows it has one and opens on its words.
 * Nothing else of the row changes (Cut takes a row out). The mark is saved as a person's mark is: under the row lock, with
 * no row rev. A note deleted (NoteDeletion: from its row, or from the feed) leaves its row's notes with it (forget()).
 */
final class RowNotes
{
    /** The row's notes key: {id: the steering note's id, text: the person's words, at: when it was saved}. */
    public const KEY = 'steer_note';

    /** The most characters of the person's words. */
    public const MAX = 300;

    /** The most characters of the row's name the note quotes. */
    private const NAME_MAX = 100;

    public function __construct(private readonly RunService $svc) {}

    /** The person's words as posted: one line, trimmed, MAX characters at most ('' for none). */
    public static function words(mixed $posted): string
    {
        $t = is_scalar($posted) ? trim((string) preg_replace('/\s+/u', ' ', (string) $posted)) : '';
        return rtrim(mb_substr($t, 0, self::MAX));
    }

    /** The row's note: its steering note's id and the person's words, null when it has none. @return array{id: string, text: string}|null */
    public static function of(DatasetRow $row): ?array
    {
        $n = $row->notes[self::KEY] ?? null;
        if (!is_array($n) || !is_string($n['id'] ?? null) || $n['id'] === '' || !is_string($n['text'] ?? null) || trim($n['text']) === '') { return null; }
        return ['id' => $n['id'], 'text' => $n['text']];
    }

    /**
     * The steering note's words for $words about $row: the row named by its name (its identity column, EntityCheck::nameOf)
     * and the site it came from, then the person's words. @param list<mixed> $schema the search's columns
     */
    public static function text(DatasetRow $row, array $schema, string $words): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', EntityCheck::nameOf($row->fields, $schema)));
        if (mb_strlen($name) > self::NAME_MAX) { $name = rtrim(mb_substr($name, 0, self::NAME_MAX - 1)) . '…'; }
        $from = self::source($row);
        $about = match (true) {
            $name !== '' && $from !== '' => 'About the row "' . $name . '" (' . $from . ')',
            $name !== '' => 'About the row "' . $name . '"',
            $from !== '' => 'About a row from ' . $from,
            default => 'About a row',
        };
        return $about . ': ' . $words;
    }

    /** Row $rowId of $datasetId (the row it became, when merged since), null when there is none. */
    public function row(string $datasetId, string $rowId): ?DatasetRow
    {
        return $this->svc->row($datasetId, $rowId);
    }

    /**
     * Keeps the steering note $note (as saved: its id) on row $rowId with the person's $words; null takes it off.
     * @param ?array<string, mixed> $note @return ?DatasetRow the row as it is now, null when there is no such row
     */
    public function mark(string $datasetId, string $rowId, ?array $note, string $words = ''): ?DatasetRow
    {
        $keep = $note !== null && is_string($note['id'] ?? null) && $note['id'] !== ''
            ? ['id' => $note['id'], 'text' => $words, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())] : null;
        return $this->svc->markRow($datasetId, $rowId, static function (DatasetRow $r) use ($keep): ?DatasetRow {
            if ($keep === null) { return isset($r->notes[self::KEY]) ? $r->with(['notes' => array_diff_key($r->notes, [self::KEY => true])]) : null; }
            return $r->with(['notes' => [self::KEY => $keep] + $r->notes]);
        });
    }

    /** Every row of $datasetId whose note is $noteId, its note taken off: the steering note was deleted. @return list<DatasetRow> */
    public function forget(string $datasetId, string $noteId): array
    {
        $out = [];
        foreach ($this->svc->rows($datasetId) as $r) {
            if ((self::of($r)['id'] ?? null) !== $noteId) { continue; }
            $saved = $this->mark($datasetId, $r->id, null);
            if ($saved !== null) { $out[] = $saved; }
        }
        return $out;
    }

    /** Where the row came from, as the grid's Source column says it: its host, else its page. */
    private static function source(DatasetRow $row): string
    {
        $host = trim((string) ($row->source['host'] ?? ''));
        $url = trim((string) ($row->source['url'] ?? ''));
        if ($host === '' && preg_match('#^https?://#i', $url)) { $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: '')); }
        return $host !== '' ? $host : (preg_match('#^https?://#i', $url) ? $url : '');
    }
}
