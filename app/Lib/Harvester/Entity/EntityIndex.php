<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * A pass's view of the dataset's entities: the EntityResolver over every stored row (cut ones
 * included), kept current as rows are saved, plus two things the resolver doesn't know:
 * - the hosts seen acting as listings, which are never an entity's own website. When a new
 *   one is seen the resolver is rebuilt, so no stored row keeps a website key on it;
 * - exact duplicates: a candidate whose non-empty values all equal a stored row's is that
 *   row, even when it carries too little for the resolver to decide (it adds nothing but a
 *   source, so merging it can't lose anything);
 * - the links the listings gave each row's card to its own page (cardLinks(): its sightings'
 *   detail links), handed to the resolver, which joins the very same name on the same link;
 * - a data API record's identity keys (its sightings' record.keys: Engine\DataApi\ApiDescription::keysOf,
 *   "github:owner/name", "doi:10.48550/arxiv.2312.10997", "youtube:UC..."): a candidate sharing one with a stored row
 *   is that row, whatever else differs (the same paper from two indexes, the same repository from two searches),
 *   before the resolver's rules (RECORD).
 *
 * Homonyms and the exact path: two different entities whose listings carry the very same
 * values (say a name alone, nothing else) collapse into one row here. Nothing in the data
 * tells them apart, and before the resolver such listings were skipped as duplicates
 * anyway; the merge only adds the second listing to the row's sources. As soon as either
 * listing carries a differing value the contents differ, this path no longer applies, and
 * the resolver's conservative rules decide.
 */
final class EntityIndex
{
    /** A merge on a data API record's identity key (the same record, or one another source gives of the same entity). */
    public const RECORD = 'record';

    /** @var array<string, array{0: array, 1: array, 2: list<string>, 3: list<string>, 4: list<string>, 5: list<string>}> row id => [fields, fieldSources, address locality, path locality, place hints, card links], in insertion order */
    private array $rows = [];
    /** @var array<string, string> content key => row id */
    private array $exact = [];
    /** @var array<string, string> a data API record's identity key => row id (the first row that holds it) */
    private array $recordKeys = [];
    /** @var array<string, true> */
    private array $listingHosts = [];
    private EntityResolver $resolver;
    private LocalityEvidence $locality;
    /** The whole dataset's resolver, when rows are added one by one (emptyFor()). */
    private ?EntityResolver $seed = null;

    /** @var list<string> */
    private readonly array $dedupSpec;

    /**
     * @param list<string> $regions ISO2 phone regions of the search
     * @param list<string> $dedupSpec the dataset's duplicate key; [] when not set
     * @param list<string> $listingHosts hosts already known to act as listings
     * @param bool $dedupUserSet the user set the key (it merges on its own); a default key goes
     *                           through the resolver's ordinary rules (EntityResolver::dedupSpecFor)
     * @param array{share?:float, min_rows?:int} $genericTokens when a name token is generic for the dataset
     */
    public function __construct(
        private readonly array $schema,
        private readonly array $regions = [],
        array $dedupSpec = [],
        array $listingHosts = [],
        private readonly bool $dedupUserSet = false,
        private readonly array $genericTokens = [],
    ) {
        $this->dedupSpec = EntityResolver::dedupSpecFor($dedupSpec, $dedupUserSet, $schema);
        foreach ($listingHosts as $h) {
            $h = self::host((string) $h);
            if ($h !== '') { $this->listingHosts[$h] = true; }
        }
        $this->locality = LocalityEvidence::none($schema);
        $this->resolver = $this->newResolver();
    }

    /**
     * Built from a dataset's rows. Hosts that served as a listing for any of them (a row read
     * from a listing page, or a host two or more rows were seen on) are listing hosts. The rows
     * also vouch for the places their urls name (LocalityEvidence): each row, and each candidate
     * matched later, gets its derived locality from them.
     *
     * @param iterable<DatasetRow> $rows
     * @param mixed $serpLocation `sources.serp_location`
     * @param array{share?:float, min_rows?:int} $genericTokens
     */
    public static function fromRows(iterable $rows, array $schema, mixed $serpLocation, array $dedupSpec = [], bool $dedupUserSet = false, array $genericTokens = []): self
    {
        $rows = is_array($rows) ? $rows : iterator_to_array($rows, false);
        $index = self::emptyFor($rows, $schema, $serpLocation, $dedupSpec, $dedupUserSet, $genericTokens);
        foreach ($rows as $row) {
            $index->addRow($row);
        }
        return $index;
    }

    /**
     * An index that knows what a dataset's rows vouch for (its listing hosts, the places their
     * urls name) but holds none of them yet: rows are added one by one (a re-match).
     *
     * @param list<DatasetRow> $rows
     * @param array{share?:float, min_rows?:int} $genericTokens
     */
    public static function emptyFor(array $rows, array $schema, mixed $serpLocation, array $dedupSpec = [], bool $dedupUserSet = false, array $genericTokens = []): self
    {
        $index = new self($schema, Normalizer::regionsFrom($serpLocation), $dedupSpec, self::listingHostsOf($rows, $schema), $dedupUserSet, $genericTokens);
        $index->locality = LocalityEvidence::fromRows($rows, $schema, $serpLocation, $genericTokens);
        // What the whole dataset says is generic holds from the first row added (EntityResolver::seed).
        $index->seed = $index->newResolver();
        foreach ($rows as $row) {
            [$address, $path] = $index->locality->splitOfRow($row);
            $index->seed->add($row->id, $row->fields, $row->fieldSources, $address, $path, $index->locality->hintsOfRow($row), self::cardLinksOfRow($row));
        }
        $index->resolver = $index->newResolver();
        return $index;
    }

    /** The normaliser the resolver keys values with (its regions and listing hosts). */
    public function normalizer(): Normalizer
    {
        return new Normalizer($this->regions, $this->listingHosts());
    }

    /** The duplicate key the resolver uses (EntityResolver::dedupSpecFor). @return list<string> */
    public function dedupSpec(): array
    {
        return $this->dedupSpec;
    }

    /**
     * The hosts that served as a listing for a dataset's rows: a row read from a listing page,
     * or a host two or more rows were seen on. A row read from a page of its own website (a firm's
     * own page, read for it alone) is no listing of that host: its site stays its website key.
     *
     * @param list<DatasetRow> $rows
     * @param list<array<string,mixed>|object> $schema the dataset's columns (its website columns: readOnOwnSite())
     * @return list<string>
     */
    public static function listingHostsOf(array $rows, array $schema = []): array
    {
        $hosts = [];
        $count = [];
        foreach ($rows as $row) {
            $seenOn = [];
            foreach (array_merge([$row->source], $row->sources) as $s) {
                $h = self::host((string) ($s['host'] ?? ''), (string) ($s['url'] ?? ''));
                if ($h !== '') { $seenOn[$h] = true; }
            }
            foreach (array_keys($seenOn) as $h) { $count[$h] = ($count[$h] ?? 0) + 1; }
            if (($row->source['source'] ?? '') === 'extract') {
                $h = self::host((string) ($row->source['host'] ?? ''), (string) ($row->source['url'] ?? ''));
                if ($h !== '' && !self::readOnOwnSite($row->fields, $h, $schema)) { $hosts[$h] = true; }
            }
        }
        foreach ($count as $h => $n) {
            if ($n >= 2) { $hosts[(string) $h] = true; }
        }
        return array_map('strval', array_keys($hosts));
    }

    /**
     * True when a row was read from a page of its own website: a website column's host (without
     * `www.`) is the page's host. Such a page is the entity's own, never a listing of other entries.
     *
     * @param array<string,mixed> $fields
     * @param list<array<string,mixed>|object> $schema
     */
    public static function readOnOwnSite(array $fields, string $pageHost, array $schema): bool
    {
        $page = self::host($pageHost);
        if ($page === '') { return false; }
        foreach (Normalizer::websiteFieldNames($schema) as $f) {
            $v = $fields[$f] ?? null;
            if (!is_string($v) || trim($v) === '') { continue; }
            if (self::host('', preg_match('#^[a-z][a-z0-9+.-]*://#i', trim($v)) === 1 ? trim($v) : 'http://' . trim($v)) === $page) { return true; }
        }
        return false;
    }

    /** A host acted as a listing (it served a page of entries). */
    public function sawListing(string $host): void
    {
        $host = self::host($host);
        if ($host === '' || isset($this->listingHosts[$host])) { return; }
        $this->listingHosts[$host] = true;
        $this->resolver = $this->newResolver();
        foreach ($this->rows as $id => [$fields, $fieldSources, $locality, $path, $hints, $cards]) {
            $this->resolver->add((string) $id, $fields, $fieldSources, $locality, $path, $hints, $cards);
        }
    }

    /**
     * @param list<array{url?:string, detail_url?:string, address?:string}> $sightings where the
     *        candidate was seen (its provenance): its derived locality is read from them
     * @param array<string, list<array{value:mixed}>> $fieldSources every value it was seen with
     */
    public function match(array $fields, array $sightings = [], array $fieldSources = []): MatchResult
    {
        // The same data API record (or the same entity's record from another API): that row.
        foreach (self::recordKeysOf($sightings) as $k) {
            if (isset($this->recordKeys[$k])) { return MatchResult::merge($this->recordKeys[$k], self::RECORD); }
        }
        [$address, $path] = $this->locality->split($fields, $sightings);
        $m = $this->resolver->match($fields, null, $address, $fieldSources, $path, $this->locality->hints($fields, $sightings), self::cardLinks($sightings));
        if ($m->kind === MatchResult::MERGE) { return $m; }
        $key = self::contentKey($fields);
        if ($key !== null && isset($this->exact[$key])) {
            return MatchResult::merge($this->exact[$key], 'exact');
        }
        return $m;
    }

    /**
     * Indexes a saved row, or re-indexes it after a merge changed it.
     *
     * @param list<string> $locality its derived locality tokens from addresses
     * @param list<string> $pathLocality those read from its url paths only (LocalityEvidence::split)
     * @param list<string> $cardLinks the links its listings gave its card, to its own page (cardLinks())
     */
    public function add(string $rowId, array $fields, array $fieldSources = [], array $locality = [], array $pathLocality = [], array $placeHints = [], array $cardLinks = []): void
    {
        $this->rows[$rowId] = [$fields, $fieldSources, $locality, $pathLocality, $placeHints, $cardLinks];
        $this->resolver->add($rowId, $fields, $fieldSources, $locality, $pathLocality, $placeHints, $cardLinks);
        $key = self::contentKey($fields);
        if ($key !== null) { $this->exact[$key] ??= $rowId; }
    }

    /** Indexes a saved row with the locality its evidence gives it. */
    public function addRow(DatasetRow $row): void
    {
        [$address, $path] = $this->locality->splitOfRow($row);
        $this->add($row->id, $row->fields, $row->fieldSources, $address, $path, $this->locality->hintsOfRow($row), self::cardLinksOfRow($row));
        foreach (self::recordKeysOf(array_values(array_filter(array_merge([$row->source], $row->sources), 'is_array'))) as $k) {
            $this->recordKeys[$k] ??= $row->id;
        }
    }

    /**
     * The identity keys of the data API records among a candidate's or a row's sightings (each sighting's record.keys).
     *
     * @param list<mixed> $sightings
     * @return list<string>
     */
    public static function recordKeysOf(array $sightings): array
    {
        $out = [];
        foreach ($sightings as $s) {
            if (!is_array($s) || !is_array($s['record'] ?? null)) { continue; }
            foreach ((array) ($s['record']['keys'] ?? []) as $k) {
                if (is_string($k) && trim($k) !== '') { $out[trim($k)] = true; }
            }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * The links the listings a row was seen on gave its card, to its own page: each sighting's
     * detail link that is not that listing page itself, nor the listing host's home page (a link
     * back to the site is no entry's page).
     *
     * @param list<array{url?:string, detail_url?:string}> $sightings
     * @return list<string>
     */
    public static function cardLinks(array $sightings): array
    {
        $out = [];
        foreach ($sightings as $s) {
            if (!is_array($s)) { continue; }
            $detail = trim((string) ($s['detail_url'] ?? ''));
            $page = trim((string) ($s['url'] ?? ''));
            if (preg_match('#^https?://#i', $detail) !== 1 || rtrim(strtolower($detail), '/') === rtrim(strtolower($page), '/')) { continue; }
            $dh = self::host('', $detail);
            if ($dh !== '' && $dh === self::host('', $page) && \App\Lib\Harvester\Attribution\OwnWebsite::isHomePage($detail)) { continue; }
            $out[$detail] = true;
        }
        return array_map('strval', array_keys($out));
    }

    /** @return list<string> the card links of a stored row's sightings (cardLinks()) */
    public static function cardLinksOfRow(DatasetRow $row): array
    {
        return self::cardLinks(array_values(array_filter(array_merge([$row->source], $row->sources), 'is_array')));
    }

    /** Drops a row (merged into another). */
    public function forget(string $rowId): void
    {
        unset($this->rows[$rowId]);
        $this->resolver->forget($rowId);
        foreach (array_keys($this->exact, $rowId, true) as $key) { unset($this->exact[$key]); }
        foreach (array_keys($this->recordKeys, $rowId, true) as $key) { unset($this->recordKeys[$key]); }
    }

    /** @return list<string> a stored row's derived locality tokens (LocalityEvidence) */
    public function localityOf(DatasetRow $row): array
    {
        return $this->locality->ofRow($row);
    }

    /**
     * @param list<array{url?:string, detail_url?:string, address?:string}> $sightings
     * @return list<string> a candidate's derived locality tokens
     */
    public function localityFor(array $fields, array $sightings): array
    {
        return $this->locality->tokensFor($fields, $sightings);
    }

    /**
     * The emails, phones and websites generic for the dataset (EntityResolver::genericKeys()).
     *
     * @return list<array{key:string, value:string}>
     */
    public function genericKeys(): array
    {
        return $this->resolver->genericKeys();
    }

    /** True when $token is a word of the dataset rather than of one entity (EntityResolver::isGenericToken). */
    public function isGenericToken(string $token): bool
    {
        return $this->resolver->isGenericToken($token);
    }

    /** @return list<string> */
    public function listingHosts(): array
    {
        return array_map('strval', array_keys($this->listingHosts));
    }

    private function newResolver(): EntityResolver
    {
        $r = new EntityResolver($this->schema, new Normalizer($this->regions, $this->listingHosts()), $this->dedupSpec, $this->dedupUserSet, $this->genericTokens);
        if ($this->seed !== null) { $r->seed($this->seed); }
        return $r;
    }

    /** The non-empty values, case and spacing folded; null when there are none. */
    private static function contentKey(array $fields): ?string
    {
        $norm = [];
        foreach ($fields as $k => $v) {
            if ($v === null || $v === [] || (is_string($v) && trim($v) === '')) { continue; }
            $s = is_scalar($v) ? (string) $v : (string) json_encode($v);
            $norm[(string) $k] = preg_replace('/\s+/u', ' ', mb_strtolower(trim($s)));
        }
        if ($norm === []) { return null; }
        ksort($norm);
        return md5((string) json_encode($norm));
    }

    private static function host(string $host, string $url = ''): string
    {
        if ($host === '' && $url !== '') {
            $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');
        }
        $host = strtolower(trim($host));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
