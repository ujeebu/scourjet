<?php
namespace App\Lib\Harvester\Refresh;

/**
 * A row's stable identity in a refresh (goal F): before the name and place matching (Entity\EntityResolver) says which row
 * a listing is, the listing's own id says it when it has one that named exactly one row when the session began:
 *
 * - a data API record's API and id (Engine\DataApi);
 * - a search result's own address (a Maps place's link with its cid, a job posting's): the unreadable page the row came from;
 * - the entity's own page on a listing (its detail link);
 * - its name on the listing page it was read from: the same page naming the same entity again (a price that changed makes
 *   no other entity of it, where a matching that weighs every value could see one), when its other text values agree with
 *   the row's (a model beside a brand: "Roborock S8" on the page that listed "Roborock S7" is another entity).
 *
 * An id two rows share says nothing (a listing that links every entry to one page, two entries of one name on a page): it is
 * left out.
 */
final class RefreshIdentity
{
    /**
     * @param array<string, string> $byKey identity key => row id
     * @param array<string, array<string, string>> $agree row id => its text values a listing named as it must agree with
     */
    private function __construct(private readonly array $byKey, private readonly array $agree = []) {}

    /**
     * @param array{rows?: array<string, array<string, mixed>>} $snapshot Snapshot::of
     * @param list<string> $nameFields the columns a row is named by on its page (RefreshSessions::identityFields)
     * @param list<string> $agreeFields the text columns a listing named as a row must agree with it on (RefreshSessions::agreeFields)
     */
    public static function fromSnapshot(array $snapshot, array $nameFields = [], array $agreeFields = []): self
    {
        $seen = [];
        $agree = [];
        foreach ((array) ($snapshot['rows'] ?? []) as $id => $row) {
            $name = self::nameKey((array) ($row['fields'] ?? []), $nameFields);
            foreach ($agreeFields as $f) {
                $v = $row['fields'][$f] ?? null;
                if (is_scalar($v) && trim((string) $v) !== '') { $agree[(string) $id][$f] = \App\Lib\Harvester\Entity\IdentityTokens::fold((string) $v); }
            }
            foreach ((array) ($row['sources'] ?? []) as $s) {
                foreach (self::keysOf($s, $name) as $k) { $seen[$k][(string) $id] = true; }
            }
        }
        $by = [];
        foreach ($seen as $k => $ids) {
            if (count($ids) === 1) { $by[$k] = (string) array_key_first($ids); }
        }
        $out = new self($by, $agree);
        $out->nameFields = $nameFields;
        return $out;
    }

    /**
     * The row the listing is by its own id, or null.
     *
     * @param array<string, mixed> $seen where it was read (url, readable, record, detail_url)
     * @param array<string, mixed> $fields its values as read (its name)
     */
    public function rowFor(array $seen, array $fields = []): ?string
    {
        $entry = ['url' => $seen['url'] ?? null, 'kind' => ($seen['readable'] ?? true) === false ? Snapshot::SEARCH : Snapshot::LISTING,
            'record' => Snapshot::recordKey($seen['record'] ?? null), 'detail' => $seen['detail_url'] ?? null];
        foreach (self::keysOf($entry, self::nameKey($fields, $this->nameFields)) as $k) {
            if (!isset($this->byKey[$k])) { continue; }
            $id = $this->byKey[$k];
            // Its name on the page says it only when its other text values agree with the row's.
            if (str_starts_with($k, 'at:')) {
                foreach ($this->agree[$id] ?? [] as $f => $v) {
                    $in = $fields[$f] ?? null;
                    if (is_scalar($in) && trim((string) $in) !== '' && \App\Lib\Harvester\Entity\IdentityTokens::fold((string) $in) !== $v) { continue 2; }
                }
            }
            return $id;
        }
        return null;
    }

    /** @var list<string> the name columns the keys were built with */
    private array $nameFields = [];

    /** @return int how many ids name one row */
    public function size(): int
    {
        return count($this->byKey);
    }

    /**
     * The identity keys of a source entry (Snapshot's shape), strongest first: its record, its place, its own page, its name
     * on the page it was read from ($name: nameKey(), '' when it has none).
     *
     * @param array<string, mixed> $s
     * @return list<string>
     */
    private static function keysOf(array $s, string $name = ''): array
    {
        $out = [];
        if (is_string($s['record'] ?? null) && $s['record'] !== '') { $out[] = 'record:' . $s['record']; }
        if (($s['kind'] ?? '') === Snapshot::SEARCH && is_string($s['url'] ?? null) && $s['url'] !== '') { $out[] = 'place:' . self::norm($s['url']); }
        if (is_string($s['detail'] ?? null) && $s['detail'] !== '') { $out[] = 'page:' . self::norm($s['detail']); }
        if ($name !== '' && in_array($s['kind'] ?? '', [Snapshot::LISTING, Snapshot::OWN], true) && is_string($s['url'] ?? null) && $s['url'] !== '') {
            $out[] = 'at:' . self::norm($s['url']) . '|' . $name;
        }
        return $out;
    }

    /**
     * A row's name as a key: its name columns' values, folded (case, accents, spaces, punctuation), '' when it has none.
     *
     * @param array<string, mixed> $fields
     * @param list<string> $nameFields
     */
    private static function nameKey(array $fields, array $nameFields): string
    {
        $parts = [];
        foreach ($nameFields as $f) {
            $v = $fields[$f] ?? null;
            if (is_scalar($v) && trim((string) $v) !== '') { $parts[] = \App\Lib\Harvester\Entity\IdentityTokens::fold((string) $v); }
        }
        return trim(implode(' ', $parts));
    }

    /** An address as one entity's: no fragment, no trailing slash, the host in lower case. */
    private static function norm(string $url): string
    {
        $url = trim(preg_replace('/#.*$/', '', $url) ?? $url);
        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host)) { $url = str_replace($host, strtolower($host), $url); }
        return rtrim($url, '/');
    }
}
