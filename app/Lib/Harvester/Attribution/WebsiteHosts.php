<?php
namespace App\Lib\Harvester\Attribution;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\Normalizer;

/**
 * What a dataset's own website values say about hosts (Attribution\OwnWebsite's evidence):
 * - a platform: a host carrying pages below the home page given as the website of
 *   `shared_min_entities` distinct entries or more (app/Config/attribution.json), as a booking or
 *   directory site carries its entries' profiles;
 * - a home host: a host whose home page is an entry's website (an entry's own site, a practice's
 *   site), unless it is a platform or a learned directory.
 * Together with the hosts known to list entries (the search's listing hosts, the hosts learned
 * to hold entries' detail pages) it gives the directories. Entries are told apart by their
 * name's words. Kept up to date as rows are written (note()).
 */
final class WebsiteHosts
{
    /** @var array<string, array<string,true>> host => the entries (name keys) with a page there */
    private array $pages = [];
    /** @var array<string,true> */
    private array $home = [];

    /**
     * @param list<string> $schemaWebsites the schema's website fields
     * @param list<string> $known hosts known to list entries (learned directories)
     */
    private function __construct(private readonly array $schemaWebsites, private readonly string $identity, private readonly array $known) {}

    /** @param iterable<DatasetRow> $rows @param list<string> $known */
    public static function of(iterable $rows, array $schema, array $known = []): self
    {
        $h = new self(Normalizer::websiteFieldNames($schema), Normalizer::identityFieldName($schema) ?? '',
            array_values(array_filter(array_map([self::class, 'bare'], $known))));
        foreach ($rows as $r) {
            if ($r->reviewState !== 'cut') { $h->note($r->fields); }
        }
        return $h;
    }

    /** A row's values, written or stored. @param array<string,mixed> $fields */
    public function note(array $fields): void
    {
        $key = implode(' ', PageLayout::nameWords(is_scalar($fields[$this->identity] ?? null) ? (string) $fields[$this->identity] : ''));
        foreach ($this->schemaWebsites as $f) {
            $v = $fields[$f] ?? null;
            if (!is_scalar($v) || trim((string) $v) === '') { continue; }
            $abs = preg_match('#^[a-z][a-z0-9+.-]*://#i', trim((string) $v)) === 1 ? trim((string) $v) : 'http://' . trim((string) $v);
            $host = self::bare((string) parse_url($abs, PHP_URL_HOST));
            if ($host === '') { continue; }
            if (OwnWebsite::isHomePage($abs)) {
                $this->home[$host] = true;
            } elseif ($key !== '') {
                $this->pages[$host][$key] = true;
            }
        }
    }

    /** @param list<string> $listingHosts the search's listing hosts @return list<string> the hosts known to list entries, sorted */
    public function directories(array $listingHosts): array
    {
        $min = (int) (PageLayout::vocabulary()['shared_min_entities'] ?? 3);
        $out = array_fill_keys(array_merge($this->known, array_map([self::class, 'bare'], $listingHosts)), true);
        foreach ($this->pages as $host => $entries) {
            if (count($entries) >= $min) { $out[$host] = true; }
        }
        unset($out['']);
        $out = array_map('strval', array_keys($out));
        sort($out);
        return $out;
    }

    /** @return list<string> the hosts whose home page is an entry's website, sorted; never a platform or a learned directory */
    public function homes(): array
    {
        $min = (int) (PageLayout::vocabulary()['shared_min_entities'] ?? 3);
        $out = [];
        foreach (array_keys($this->home) as $host) {
            if (!in_array($host, $this->known, true) && count($this->pages[$host] ?? []) < $min) { $out[] = (string) $host; }
        }
        sort($out);
        return $out;
    }

    private static function bare(string $host): string
    {
        $host = strtolower(trim($host));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
