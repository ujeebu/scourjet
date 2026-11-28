<?php
namespace App\Lib\Harvester\Enrich;

/** One page a targeted read may read for a row, and the fields it is read for. */
final class Candidate
{
    /**
     * @param list<string> $fields the fields its values are taken for
     * @param string $kind what page it is to its provider (detail, site, contact)
     * @param bool $hint tell the reader the fields it is read for (it steps up to the page HTML
     *        when the text view holds none of them)
     * @param bool $only the page is read for these fields alone (and the row's name, to tell whose they are): the reader is
     *        asked for nothing else (Engine\Fill\ColumnFill reads a page for the columns a row lacks)
     * @param bool $links the page is read with its own links (the full markdown and its link list, which the filtered one
     *        drops): an own site's home page whose links lead to the page a column is on (Engine\Fill\ColumnFill)
     */
    public function __construct(
        public readonly string $url,
        public readonly array $fields,
        public readonly string $kind,
        public readonly bool $hint = false,
        public readonly bool $only = false,
        public readonly bool $links = false,
    ) {}
}
