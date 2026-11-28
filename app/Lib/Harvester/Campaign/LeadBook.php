<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Clock;
use App\Lib\Harvester\Entity\IdentityTokens;
use App\Lib\Harvester\Row;

/**
 * The search's leads: entries a page only names (a roundup's mention of a channel, with no value
 * of its own and no link to its own page). A lead is no row: it is not counted toward the row
 * target, not exported, and is followed to the entity's own page (its link, else a search for its
 * own page). It becomes a row once that page is read, or once a second source names it too
 * (corroborated); the mention then stays as the row's sighting.
 *
 * Kept on the dataset between passes (stats.leads, at most MAX items), keyed by the folded name.
 */
final class LeadBook
{
    /** Most leads kept on a dataset. */
    public const MAX = 500;

    /** @var array<string, array{name: string, host: string, url: string, link: string, at: string, row: array}> folded name => lead */
    private array $items = [];
    private int $added = 0;
    private int $promoted = 0;

    /** @param list<array<string,mixed>> $stored the dataset's leads (stats.leads.items) */
    public function __construct(array $stored = [])
    {
        foreach ($stored as $l) {
            if (is_array($l) && is_string($l['name'] ?? null) && ($k = self::key($l['name'])) !== '') { $this->items[$k] = $l + ['row' => []]; }
        }
    }

    public static function key(string $name): string
    {
        return implode(' ', IdentityTokens::sequence($name));
    }

    /**
     * A lead seen on a page. When another source named it already (another host), the earlier
     * lead is handed back (and leaves the book): the two corroborate each other into a row.
     *
     * @return ?Row the earlier lead's entry, when this one corroborates it
     */
    public function add(Row $row, string $name, string $host, string $url, string $link, bool $corroborates = true): ?Row
    {
        $k = self::key($name);
        if ($k === '') { return null; }
        $earlier = $this->items[$k] ?? null;
        if ($corroborates && $earlier !== null && ($earlier['corroborates'] ?? true) && $earlier['host'] !== '' && $earlier['host'] !== $host) {
            unset($this->items[$k]);
            $this->promoted++;
            return self::row($earlier['row']);
        }
        if ($earlier === null) { $this->added++; }
        $this->items[$k] = ['name' => $name, 'host' => $host, 'url' => $url, 'link' => $link, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()), 'corroborates' => $corroborates,
            'row' => ['data' => $row->data, 'provenance' => array_diff_key($row->provenance, ['page_text' => 1]), 'score' => $row->score, 'missing' => $row->missingFields]];
        if (count($this->items) > self::MAX) { array_shift($this->items); }
        return null;
    }

    /** The lead a row now confirms (the same name, or the row read on the lead's own link), taken out of the book; null for none. */
    public function confirmedBy(string $name, string $pageUrl): ?Row
    {
        $k = self::key($name);
        $hit = $k !== '' && isset($this->items[$k]) ? $k : null;
        if ($hit === null && $pageUrl !== '') {
            foreach ($this->items as $key => $l) {
                if ($l['link'] !== '' && rtrim($l['link'], '/') === rtrim($pageUrl, '/')) { $hit = $key; break; }
            }
        }
        if ($hit === null) { return null; }
        $row = self::row($this->items[$hit]['row']);
        unset($this->items[$hit]);
        $this->promoted++;
        return $row;
    }

    /** @return list<array<string,mixed>> the leads not yet confirmed, as kept on the dataset */
    public function items(): array
    {
        return array_values($this->items);
    }

    /** @return array{open: int, new: int, promoted: int} */
    public function counts(): array
    {
        return ['open' => count($this->items), 'new' => $this->added, 'promoted' => $this->promoted];
    }

    private static function row(array $r): Row
    {
        return new Row((array) ($r['data'] ?? []), (array) ($r['provenance'] ?? []), (float) ($r['score'] ?? 0.0), 'new', (array) ($r['missing'] ?? []));
    }
}
