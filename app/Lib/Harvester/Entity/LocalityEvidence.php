<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * Where an entity is, read from evidence a row already carries when the schema has no locality
 * column. These tokens are derived evidence, kept in the row's notes (`notes.locality`). They
 * are never a field value. The resolver uses them as it uses a locality field: present on both
 * sides and agreeing.
 *
 * Evidence, for each sighting (a row's first source and every listing it was seen on):
 * - an address the source gave (`address` in provenance, e.g. a maps place's address), and the
 *   values of `address`-typed fields: all their tokens;
 * - the path of the listing and detail urls: the city slug of `/category/rivertown/...`. A path
 *   token counts only when some row's address-like value in the dataset names it (an
 *   address-typed or locality field, or an address kept in provenance): a department or a
 *   product category in a path is no place. It must also not be a name word generic for the
 *   dataset, a pagination word, a number, a word of the search's own location or its country's name (the whole search
 *   is there), or a word of the row's own name (a name slug is not a place). A path-only
 *   locality is never the only place agreement of a soft (no strong key) merge.
 *
 * Path parts of more than MAX_PART_TOKENS tokens are an entity's slug or a title, never a place.
 */
final class LocalityEvidence
{
    private const MAX_PART_TOKENS = 3;

    /** @var array<string,true>|null */
    private static ?array $paginationWords = null;

    /**
     * @param array<string,true> $places path tokens the dataset vouches for as places
     * @param array<string,true> $stop tokens never taken from a path
     * @param array<string,true> $hinted path tokens the urls of two hosts or more carry (hints())
     */
    private function __construct(
        private readonly array $schema,
        private readonly array $places,
        private readonly array $stop,
        private readonly array $hinted = [],
    ) {}

    /** No path token is vouched for: only addresses count. */
    public static function none(array $schema): self
    {
        return new self($schema, [], []);
    }

    /**
     * The evidence a dataset's rows vouch for.
     *
     * @param list<DatasetRow> $rows every row of the dataset
     * @param mixed $serpLocation `sources.serp_location`: its words are never a place of one row
     * @param array{share?:float, min_rows?:int} $genericTokens when a name token is generic (EntityResolver)
     */
    public static function fromRows(array $rows, array $schema, mixed $serpLocation = null, array $genericTokens = []): self
    {
        $stop = [];
        foreach ([...(array) $serpLocation, ...Normalizer::countryNamesOf($serpLocation)] as $loc) {
            foreach (IdentityTokens::place((string) $loc) as $t) { $stop[$t] = true; }
        }

        // Name words generic for the dataset, counted over every name value the rows were seen
        // with (their field sources): a merge keeps those, so it changes nothing here.
        $idField = Normalizer::identityFieldName($schema);
        $nameRows = [];
        $names = 0;
        foreach ($rows as $row) {
            $values = $idField !== null ? array_map(static fn($e) => is_array($e) ? ($e['value'] ?? null) : null, (array) ($row->fieldSources[$idField] ?? [])) : [];
            if ($values === [] && $idField !== null) { $values = [$row->fields[$idField] ?? null]; }
            foreach ($values as $v) {
                if (!is_scalar($v)) { continue; }
                $names++;
                foreach (array_unique(IdentityTokens::significant(IdentityTokens::sequence((string) $v))) as $t) {
                    $nameRows[$t] = ($nameRows[$t] ?? 0) + 1;
                }
            }
        }
        $share = (float) ($genericTokens['share'] ?? EntityResolver::GENERIC_SHARE);
        $minRows = (int) ($genericTokens['min_rows'] ?? EntityResolver::GENERIC_MIN_ROWS);
        foreach ($nameRows as $t => $n) {
            if ($n > $minRows && $n > $names * $share) { $stop[(string) $t] = true; }
        }

        // Path tokens count only when some row's address-like value names them.
        $probe = new self($schema, [], $stop);
        $addressed = [];
        $placeFields = Normalizer::localityFieldNames($schema);
        foreach ($rows as $row) {
            foreach ($probe->addressTokens($row->fields, self::sightingsOf($row)) as $t) { $addressed[$t] = true; }
            foreach ($placeFields as $name) {
                // Every value the row was seen with, so a merge (which keeps one) changes nothing here.
                $values = [$row->fields[$name] ?? null, ...array_map(static fn($e) => is_array($e) ? ($e['value'] ?? null) : null, (array) ($row->fieldSources[$name] ?? []))];
                foreach ($values as $v) {
                    foreach (is_scalar($v) ? IdentityTokens::place((string) $v) : [] as $t) { $addressed[$t] = true; }
                }
            }
        }
        $places = [];
        $hosts = [];
        foreach ($rows as $row) {
            foreach (self::sightingsOf($row) as $s) {
                foreach (self::urlsOf($s) as $url) {
                    foreach ($probe->pathParts($url) as [, $tokens]) {
                        foreach ($tokens as $t) {
                            if (isset($addressed[$t])) { $places[$t] = true; }
                            $hosts[$t][self::host($url)] = true;
                        }
                    }
                }
            }
        }
        $hinted = [];
        foreach ($hosts as $t => $on) {
            if (count($on) >= 2 && !isset($places[$t])) { $hinted[(string) $t] = true; }
        }
        return new self($schema, $places, $stop, $hinted);
    }

    /** @return list<string> the locality tokens of a stored row */
    public function ofRow(DatasetRow $row): array
    {
        return $this->tokensFor($row->fields, self::sightingsOf($row));
    }

    /**
     * A stored row's locality tokens, split: [address tokens, path tokens].
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public function splitOfRow(DatasetRow $row): array
    {
        return $this->split($row->fields, self::sightingsOf($row));
    }

    /**
     * The locality tokens of an entity, split by where they come from: [the addresses', the
     * url paths' (only those not already an address token)]. A path-only locality is weaker
     * evidence: the resolver never lets it be the only place agreement of a soft merge.
     *
     * @param list<array{url?:string, detail_url?:string, address?:string}> $sightings
     * @return array{0: list<string>, 1: list<string>}
     */
    public function split(array $fields, array $sightings): array
    {
        $own = [];
        $idField = Normalizer::identityFieldName($this->schema);
        $v = $idField !== null ? ($fields[$idField] ?? '') : '';
        foreach (is_scalar($v) ? IdentityTokens::sequence((string) $v) : [] as $t) { $own[$t] = true; }

        $address = $this->addressTokens($fields, $sightings);
        $path = [];
        foreach ($sightings as $s) {
            foreach (self::urlsOf($s) as $url) {
                foreach ($this->pathParts($url) as [, $tokens]) {
                    foreach ($tokens as $t) {
                        if (isset($this->places[$t]) && !isset($own[$t]) && !in_array($t, $address, true)) { $path[] = $t; }
                    }
                }
            }
        }
        return [$address, array_values(array_unique($path))];
    }

    /**
     * Where an entity may be, by weaker evidence than split(): path tokens no address vouches
     * for that the urls of two hosts or more carry (a city slug two directories both use, but
     * also a category word they share), its own name's words left out. Never an agreement: only
     * a name-alone merge reads them, as places that must not differ (EntityResolver).
     *
     * @param list<array{url?:string, detail_url?:string, address?:string}> $sightings
     * @return list<string>
     */
    public function hints(array $fields, array $sightings): array
    {
        if ($this->hinted === []) { return []; }
        $own = [];
        $idField = Normalizer::identityFieldName($this->schema);
        $v = $idField !== null ? ($fields[$idField] ?? '') : '';
        foreach (is_scalar($v) ? IdentityTokens::sequence((string) $v) : [] as $t) { $own[$t] = true; }
        $out = [];
        foreach ($sightings as $s) {
            foreach (self::urlsOf($s) as $url) {
                foreach ($this->pathParts($url) as [, $tokens]) {
                    foreach ($tokens as $t) {
                        if (isset($this->hinted[$t]) && !isset($own[$t])) { $out[$t] = true; }
                    }
                }
            }
        }
        return array_map('strval', array_keys($out));
    }

    /** @return list<string> a stored row's place hints (hints()) */
    public function hintsOfRow(DatasetRow $row): array
    {
        return $this->hints($row->fields, self::sightingsOf($row));
    }

    /**
     * The locality tokens of an entity with these values, seen on these sightings.
     *
     * @param list<array{url?:string, detail_url?:string, address?:string}> $sightings
     * @return list<string>
     */
    public function tokensFor(array $fields, array $sightings): array
    {
        [$address, $path] = $this->split($fields, $sightings);
        return array_values(array_unique(array_merge($address, $path)));
    }

    /**
     * Address tokens: the sightings' `address`, and the values of `address`-typed fields.
     *
     * @return list<string>
     */
    private function addressTokens(array $fields, array $sightings): array
    {
        $texts = [];
        foreach ($sightings as $s) {
            if (is_string($s['address'] ?? null)) { $texts[] = $s['address']; }
        }
        foreach ($this->schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($type === 'address' && is_scalar($fields[$name] ?? null)) { $texts[] = (string) $fields[$name]; }
        }
        $out = [];
        foreach ($texts as $text) {
            array_push($out, ...IdentityTokens::significant(IdentityTokens::place($text)));
        }
        return array_values(array_unique($out));
    }

    /**
     * A url's path parts that could name a place, each with its slot: the host, the path's
     * first segment (which page template it is) and the part's position. A part is a segment
     * without its file extension, split at `:` and `=`, of at most MAX_PART_TOKENS tokens; its
     * tokens leave out numbers, tokens under 3 characters, pagination words and the stop list.
     *
     * @return list<array{0: string, 1: non-empty-list<string>}>
     */
    private function pathParts(string $url): array
    {
        $host = self::host($url);
        if ($host === '') { return []; }
        $segments = array_values(array_filter(explode('/', rawurldecode((string) (parse_url($url, PHP_URL_PATH) ?? ''))), static fn($x) => $x !== ''));
        $template = mb_strtolower($segments[0] ?? '');
        $out = [];
        foreach ($segments as $i => $segment) {
            $segment = preg_replace('/\.[A-Za-z0-9]{2,5}$/', '', $segment) ?? $segment;
            foreach (preg_split('/[:=]/', $segment) ?: [] as $j => $part) {
                $tokens = IdentityTokens::place($part);
                if ($tokens === [] || count($tokens) > self::MAX_PART_TOKENS) { continue; }
                $kept = array_values(array_filter($tokens, fn(string $t): bool => mb_strlen($t) >= IdentityTokens::MIN_SHARED_LEN
                    && !ctype_digit($t) && !isset($this->stop[$t]) && !isset(self::paginationWords()[$t])));
                if ($kept !== []) { $out[] = ["$host|$template|$i.$j", $kept]; }
            }
        }
        return $out;
    }

    /** @return list<array> the row's first source and every listing it was seen on */
    private static function sightingsOf(DatasetRow $row): array
    {
        return array_values(array_filter(array_merge([$row->source], $row->sources), 'is_array'));
    }

    /** @return list<string> */
    private static function urlsOf(array $sighting): array
    {
        $out = [];
        foreach (['url', 'detail_url'] as $k) {
            if (is_string($sighting[$k] ?? null) && $sighting[$k] !== '') { $out[] = $sighting[$k]; }
        }
        return array_values(array_unique($out));
    }

    private static function host(string $url): string
    {
        $h = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    /** @return array<string,true> app/Config/pagination_words.json, folded */
    private static function paginationWords(): array
    {
        if (self::$paginationWords === null) {
            $words = (array) (json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/pagination_words.json'), true)['words'] ?? []);
            self::$paginationWords = [];
            foreach ($words as $w) {
                foreach (IdentityTokens::sequence((string) $w) as $t) { self::$paginationWords[$t] = true; }
            }
        }
        return self::$paginationWords;
    }
}
