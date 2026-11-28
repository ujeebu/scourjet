<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Harvester\Read\DocumentType;

/**
 * The documents a pass saw but could not read (Read\DocumentType: PDFs, Word files, slide decks,
 * spreadsheets, images, videos, other files), each link once, and per type how many were the
 * pages of rows with empty wanted columns (a gap fill or detail read wanted them). A measure of
 * what reading those types would add; nothing else is done with them.
 */
final class UnreadDocuments
{
    /** @var array<string, array{0: string, 1: bool}> url => [type, a row's page with gaps] */
    private array $links = [];

    /** A link not read: counted when it is a document, not a web page. */
    public function note(string $url, bool $forRow = false, ?string $contentType = null): void
    {
        $type = DocumentType::of($url, $contentType);
        if ($type === null) { return; }
        $this->links[$url] = [$type, $forRow || ($this->links[$url][1] ?? false)];
    }

    /** @return array<string, array{links: int, rows: int}> type => links not read, and how many were rows' pages with gaps (most links first) */
    public function summary(): array
    {
        $out = [];
        foreach ($this->links as [$type, $forRow]) {
            $out[$type]['links'] = ($out[$type]['links'] ?? 0) + 1;
            $out[$type]['rows'] = ($out[$type]['rows'] ?? 0) + ($forRow ? 1 : 0);
        }
        uasort($out, static fn(array $a, array $b): int => $b['links'] <=> $a['links']);
        return $out;
    }

    /** The plain line for the search's activity, or null when nothing was skipped. */
    public function line(): ?string
    {
        return self::sentence($this->summary());
    }

    /** @param array<string, array{links: int, rows: int}> $summary */
    public static function sentence(array $summary): ?string
    {
        if ($summary === []) { return null; }
        $parts = [];
        $rows = 0;
        foreach ($summary as $type => $s) {
            [$one, $many] = DocumentType::NAMES[$type] ?? [$type, $type . 's'];
            $parts[] = $s['links'] . ' ' . ($s['links'] === 1 ? $one : $many);
            $rows += (int) $s['rows'];
        }
        $list = count($parts) > 1 ? implode(', ', array_slice($parts, 0, -1)) . ' and ' . end($parts) : $parts[0];
        return "Skipped {$list} this search can't read yet" . ($rows > 0 ? " ({$rows} of them pages of rows with empty columns)" : '');
    }
}
