<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\{Field, FieldAliases, SingleRecordExtractor};
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Read\RecipeFieldMapper;

/**
 * Turns what a read or a search returned into candidate rows ({data, provenance}): a listing
 * page's entries (keys aliased onto the dataset's fields, the entry's own link in provenance, an
 * entry the source already returned left out), SERP records that are rows already (Maps places,
 * job postings), and a page that is not a directory as one lead when the job opts in.
 */
final class CandidateRows
{
    /** entry-key aliases → canonical schema field names */
    private const ALIASES = FieldAliases::MAP;

    /** generic page titles that are not a real business/person name */
    private const GENERIC_TITLES = ['accueil', 'home', 'bienvenue', 'welcome', 'index', 'homepage', 'الرئيسية', 'الصفحة الرئيسية'];

    /** @var list<Field>|list<string> the dataset's fields */
    private array $schema = [];
    /** Maps SERP records that are rows already onto the schema. */
    private ?RecipeFieldMapper $mapper = null;
    /** Turns a non-directory page into one validated record (deterministic + LLM fallback). */
    private ?SingleRecordExtractor $singleRecord = null;
    /** When true, a non-directory page (e.g. a single practice homepage) becomes ONE lead. */
    private bool $captureSinglePages = false;
    /** @var callable(array{stage:string,message:string,url:string}):void */
    private $notice;

    /** @param callable(array{stage:string,message:string,url:string}):void $notice */
    public function __construct(callable $notice)
    {
        $this->notice = $notice;
    }

    /** @param list<Field>|list<string> $schema */
    public function useSchema(array $schema): void { $this->schema = $schema; }

    /** A job ad's sentence naming what its search looked for is its row's evidence (buyer_sources, parked: BuyerSources::jobQuote). */
    private bool $quoteJobs = false;

    public function quoteJobs(bool $on): void { $this->quoteJobs = $on; }

    /** @return list<Field>|list<string> */
    public function schema(): array { return $this->schema; }

    public function useFieldMapper(?RecipeFieldMapper $mapper): void { $this->mapper = $mapper; }

    public function useSingleRecordExtractor(SingleRecordExtractor $e): void { $this->singleRecord = $e; }

    public function captureSinglePages(bool $on): void { $this->captureSinglePages = $on; }

    /**
     * A listing page's entries, aliased onto the dataset's fields, with the hash of the page's
     * identity set (null when no entry names one): two pages with the same hash are the same page.
     *
     * @param list<array<string,mixed>> $entries
     * @return array{0: list<array{0: array<string,mixed>, 1: array<string,mixed>}>, 1: ?string} [data, entry] pairs, identity hash
     */
    public function entries(array $entries): array
    {
        $identity = $this->identityField();
        $datas = [];
        $ids = [];
        foreach ($entries as $entry) {
            $data = $this->canonicalize($entry);
            $datas[] = [$data, $entry];
            $id = mb_strtolower(trim((string) (is_scalar($data[$identity] ?? null) ? $data[$identity] : '')));
            if ($id !== '') { $ids[$id] = true; }
        }
        ksort($ids);
        return [$datas, $ids === [] ? null : md5((string) json_encode(array_keys($ids)))];
    }

    /**
     * The entry names of a page's entries (from entries()), folded as the repeated-page check
     * compares them: lower case, trimmed; entries with no name are left out.
     *
     * @param list<array{0: array<string,mixed>, 1: array<string,mixed>}> $datas
     * @return list<string>
     */
    public function names(array $datas): array
    {
        $identity = $this->identityField();
        $out = [];
        foreach ($datas as [$data]) {
            $n = mb_strtolower(trim((string) (is_scalar($data[$identity] ?? null) ? $data[$identity] : '')));
            if ($n !== '') { $out[$n] = true; }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * The page's entries as candidate rows. The entry's own detail-page link (an engine field) is
     * carried in provenance, not kept as a data field. An entry the cursor's source already
     * returned (an earlier page served again, or a repeat on this page) is left out: the same
     * values, not just the same name; a namesake with other values is another entry.
     *
     * @param list<array{0: array<string,mixed>, 1: array<string,mixed>}> $datas from entries()
     * @return array{0: list<array{data:array<string,mixed>,provenance:array<string,mixed>}>, 1: int} the rows, and the entries new to the source
     */
    public function pageRows(array $datas, Cursor $c, string $url, string $query, int $page, ?string $via, ?string $lang = null): array
    {
        $identity = $this->identityField();
        $rows = [];
        $new = 0;
        // A detail link is an entry's own page only when no entry of another name on the page shares it (the fragment aside,
        // Enrich\PageLinks::canonical): a table of contents' anchors ("blog.test/?source=post_page...#1022") or one link
        // every entry carries is no entry's page, and is never read as one (battery run 1: 25 reads of a blogging site's
        // home page for 25 SaaS companies). An entry the page repeats keeps its link.
        $links = [];
        $names = [];
        foreach (array_values($datas) as $i => [$data, $entry]) {
            $links[$i] = trim((string) ($entry['_detail_url'] ?? $entry['detail_url'] ?? ''));
            if ($links[$i] !== '') {
                $names[\App\Lib\Harvester\Enrich\PageLinks::canonical($links[$i])][mb_strtolower(trim((string) (is_scalar($data[$identity] ?? null) ? $data[$identity] : '')))] = true;
            }
        }
        foreach (array_values($datas) as $i => [$data, $entry]) {
            $k = $links[$i] !== '' ? \App\Lib\Harvester\Enrich\PageLinks::canonical($links[$i]) : '';
            $detailUrl = $k !== '' && count($names[$k] ?? []) === 1 ? $links[$i] : '';
            // The page's words naming the entry a user of the request's subject (buyer_sources): its evidence, never a value.
            $quote = is_scalar($entry['_relation_quote'] ?? null) ? \App\Lib\Harvester\Discovery\BuyerSources::clip((string) $entry['_relation_quote']) : '';
            unset($data['_detail_url'], $data['detail_url'], $data['_relation_quote']);
            $name = mb_strtolower(trim((string) (is_scalar($data[$identity] ?? null) ? $data[$identity] : '')));
            if ($name !== '' && !$c->remember(substr(md5((string) json_encode(self::entrySignature($data))), 0, 12))) {
                continue;
            }
            $new++;
            $prov = ['source' => 'extract', 'url' => $url, 'query' => $query, 'page' => $page];
            if ($via !== null) {
                $prov['via'] = $via;
            }
            if ($lang !== null) {
                $prov['lang'] = $lang;   // the page is in another language than the search's (Read\PageLanguage)
            }
            if ($detailUrl !== '' && preg_match('#^https?://#i', $detailUrl)) {
                $prov['detail_url'] = $detailUrl;
            }
            if ($quote !== '') { $prov['relation_quote'] = $quote; }
            $rows[] = ['data' => $data, 'provenance' => $prov];
        }
        return [$rows, $new];
    }

    /**
     * SERP records that are rows already (Maps places, job postings) as candidates. With a schema
     * they are mapped onto it like a recipe's items, under a stable pseudo-recipe key per kind
     * ('serp:maps', 'serp:jobs'), so the mapping (names, aliases, types, then one cached LLM call)
     * is learned once. The record's own link goes to provenance (detail_url), never into the data.
     * Records that do not fit the schema (no identity value) are dropped, with a notice.
     *
     * @param 'maps'|'jobs' $kind
     * @param list<array<string,mixed>> $records
     * @return list<array{data:array<string,mixed>,provenance:array<string,mixed>}>
     */
    public function serpRows(string $kind, array $records, string $query): array
    {
        // A maps place's own page is the row's source (it gives the row a host), never a field
        // and never a page to read: it rides along unmapped. So does its address, as locality
        // evidence in provenance (it may also map onto an address column).
        $quoteJobs = $this->quoteJobs && $kind === 'jobs';
        // The record itself, as the text its values are checked against (the parked evidence_gate: Engine\Evidence\ProviderRecord).
        $keepRecord = \App\Lib\Engine\Evidence\EvidenceGate::on();
        $records = array_map(static function (array $r) use ($quoteJobs, $query, $keepRecord): array {
            if ($keepRecord && ($text = \App\Lib\Engine\Evidence\ProviderRecord::text($r)) !== '') { $r['__record_text'] = $text; }
            // A job ad names the tool its search looked for: the sentence naming it is the hiring company's evidence (buyer_sources).
            if ($quoteJobs) {
                $quote = \App\Lib\Harvester\Discovery\BuyerSources::jobQuote(is_string($r['title'] ?? null) ? $r['title'] : '', is_string($r['description'] ?? null) ? $r['description'] : '', $query);
                if ($quote !== '') { $r['__relation_quote'] = $quote; }
            }
            if (is_string($r['place_url'] ?? null) && $r['place_url'] !== '') {
                $r['__source_url'] = $r['place_url'];
            }
            if (is_string($r['address'] ?? null) && trim($r['address']) !== '') {
                $r['__source_address'] = trim($r['address']);
            }
            // The sites the result was listed through (a job board: `via`, the title of the apply link taken).
            $via = array_values(array_unique(array_filter(array_map(static fn($v): string => is_string($v) ? trim($v) : '',
                [$r['via'] ?? null, ((array) ($r['apply_links'] ?? []))[0]['title'] ?? null]), static fn(string $v): bool => $v !== '')));
            if ($via !== []) { $r['__listed_via'] = $via; }
            unset($r['jobs'], $r['maps'], $r['place_url']);
            return $r;
        }, $records);
        if ($this->schema === []) {
            // No schema to map onto: the record's own keys (aliased), its link as url.
            $datas = array_map(function (array $r): array {
                $link = is_string($r['link'] ?? null) ? $r['link'] : '';
                if ($link !== '') {
                    $r['url'] ??= $link;
                    $r['_detail_url'] = $link;
                    unset($r['link']);
                }
                $source = $r['__source_url'] ?? null;
                $address = $r['__source_address'] ?? null;
                $via = $r['__listed_via'] ?? null;
                $quote = $r['__relation_quote'] ?? null;
                $record = $r['__record_text'] ?? null;
                unset($r['__source_url'], $r['__source_address'], $r['__listed_via'], $r['__relation_quote'], $r['__record_text']);
                return $this->canonicalize($r) + ($source !== null ? ['__source_url' => $source] : [])
                    + ($address !== null ? ['__source_address' => $address] : []) + ($via !== null ? ['__listed_via' => $via] : [])
                    + ($quote !== null ? ['__relation_quote' => $quote] : []) + ($record !== null ? ['__record_text' => $record] : []);
            }, $records);
        } else {
            $this->mapper ??= new RecipeFieldMapper(null, '', null);
            $datas = $this->mapper->mapItems('serp:' . $kind, $records, $this->schema, true);
            $dropped = count($records) - count($datas);
            if ($dropped > 0) {
                ($this->notice)(['stage' => $kind, 'url' => '', 'message' => "{$dropped} of " . count($records) . " {$kind} results did not fit the dataset fields"]);
            }
        }
        $out = [];
        foreach ($datas as $data) {
            $link = trim((string) ($data['_detail_url'] ?? ''));
            $place = trim((string) ($data['__source_url'] ?? ''));
            $address = trim((string) ($data['__source_address'] ?? ''));
            $via = array_values(array_filter((array) ($data['__listed_via'] ?? []), 'is_string'));
            $quote = is_string($data['__relation_quote'] ?? null) ? $data['__relation_quote'] : '';
            $record = is_string($data['__record_text'] ?? null) ? $data['__record_text'] : '';
            unset($data['_detail_url'], $data['__source_url'], $data['__source_address'], $data['__listed_via'], $data['__relation_quote'], $data['__record_text']);
            $prov = ['source' => $kind, 'query' => $query] + ($address !== '' ? ['address' => $address] : []) + ($via !== [] ? ['listed_via' => $via] : [])
                + ($quote !== '' ? ['relation_quote' => $quote] : [])
                // Its values came from the provider's record, not a page (evidence_gate): the record's kind and text ride along.
                + ($record !== '' ? ['record' => $kind, 'record_text' => $record] : []);
            // A value that is only the name of the site the result was listed through (a job board as
            // the company) is the listing's, not the entity's: left empty, still wanted.
            $data = self::withoutListingSite($data, $via);
            // A maps place's city column holds the city its address names, never empty nor the whole address.
            if ($kind === 'maps' && $address !== '') { $data = $this->withCity($data, $address); }
            if ($link !== '' && preg_match('#^https?://#i', $link)) {
                $prov['url'] = $link;
                $prov['detail_url'] = $link;
            } elseif ($place !== '' && preg_match('#^https?://#i', $place)) {
                $prov['url'] = $place;   // the row's source only: never a page to read
                $prov['readable'] = false;
            }
            $out[] = ['data' => $data, 'provenance' => $prov];
        }
        return $out;
    }

    /**
     * A maps place's values with each city column (Read\DerivedValues::cityColumn) holding the city its address names
     * (Entity\AddressCity): an empty one is filled, one the mapping gave the whole address is that address's city. A
     * column with a city of its own, or an address that names none, stays as it is. Battery run 1: the maps places of a
     * search asking for a city and no address left the city empty (tea-shops-germany: 0 of 40 rows) or gave it the whole
     * address (refugee-legal-aid-germany), as the mapping's one cached LLM call had paired them.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function withCity(array $data, string $address): array
    {
        $city = null;
        foreach ($this->schema as $f) {
            [$name, $type] = $f instanceof \App\Lib\Harvester\Field ? [$f->name, strtolower($f->type)] : [is_string($f) ? $f : '', 'string'];
            if ($name === '' || !\App\Lib\Harvester\Read\DerivedValues::cityColumn($name, $type)) { continue; }
            $have = is_scalar($data[$name] ?? null) ? trim((string) $data[$name]) : '';
            if ($have !== '' && \App\Lib\Harvester\Entity\CityNames::fold($have) !== \App\Lib\Harvester\Entity\CityNames::fold($address)) { continue; }
            $city ??= \App\Lib\Harvester\Entity\AddressCity::of($address) ?? '';
            if ($city !== '') { $data[$name] = $city; }
        }
        return $data;
    }

    /**
     * The record's values less any that only names a site it was listed through (folded, whole):
     * "remote quest jobs" for a result listed via "Remote Quest Jobs". A longer name that holds it
     * ("Home Goods Co" listed via "Home Goods Co Careers") is kept.
     *
     * @param array<string, mixed> $data
     * @param list<string> $via
     * @return array<string, mixed>
     */
    private static function withoutListingSite(array $data, array $via): array
    {
        $sites = array_filter(array_map(static fn(string $v): string => \App\Lib\Harvester\Language\TextUnits::fold($v), $via), static fn(string $v): bool => $v !== '');
        if ($sites === []) { return $data; }
        foreach ($data as $f => $v) {
            if (is_string($v) && in_array(\App\Lib\Harvester\Language\TextUnits::fold($v), $sites, true)) { unset($data[$f]); }
        }
        return $data;
    }

    /**
     * Page 1 that is not a directory (e.g. a single practice homepage) as ONE validated lead,
     * when the job opted in and the reader did not call it a listing. Prefers the robust
     * SingleRecordExtractor (deterministic fields + LLM fallback + quality gate); falls back to
     * a title-only name otherwise.
     *
     * @param array<string,mixed> $read the listing read of the page
     * @param array<string,mixed> $hints
     * @return list<array{data:array<string,mixed>,provenance:array<string,mixed>}>
     */
    public function singlePageRows(string $current, string $query, array $read, array $hints): array
    {
        if (!$this->captureSinglePages || ($read['page_type'] ?? '') === 'listing') {
            return [];
        }
        $prov = ['source' => 'single-page', 'url' => $current, 'query' => $query, 'page' => 1]
            + (is_string($read['lang'] ?? null) && $read['lang'] !== '' ? ['lang' => $read['lang']] : []);
        if ($this->singleRecord !== null) {
            // The listing read already asked this page's recipe, or already fetched the page (its
            // markdown, or its HTML without a markdown source): don't pay for either again — the
            // record is read from what was fetched.
            $text = null;
            if (in_array($read['via'] ?? '', ['markdown-llm', 'html-llm'], true)) {
                foreach (['text', 'html'] as $k) {
                    if ($text === null && is_string($read[$k] ?? null) && trim($read[$k]) !== '') {
                        $text = $read[$k];
                    }
                }
            }
            $rec = $this->singleRecord->extract($current, array_filter([
                'skip_recipe' => ($read['via'] ?? '') === 'recipe',
                'settings' => $hints['settings'] ?? null,
                'text' => $text,
            ]));
            return $rec !== null ? [['data' => $rec, 'provenance' => $prov]] : [];
        }
        $name = self::cleanName($read['title'] ?? null);
        return $name !== null ? [['data' => ['name' => $name, 'url' => $current], 'provenance' => $prov]] : [];
    }

    /**
     * Derive a usable lead name from a page title: take the segment before the first
     * " | " / " - " / " – " / " — " separator, reject generic/empty titles. null = unusable.
     */
    private static function cleanName(?string $title): ?string
    {
        if ($title === null) {
            return null;
        }
        $name = trim((string) (preg_split('/\s+[|\x{2013}\x{2014}\-]\s+/u', $title)[0] ?? ''));
        if (mb_strlen($name) < 3 || mb_strlen($name) > 80 || !preg_match('/\p{L}/u', $name)) {
            return null;
        }
        if (in_array(mb_strtolower($name), self::GENERIC_TITLES, true)) {
            return null;
        }
        return $name;
    }

    /** The field whose values identify an entry: the schema's identity field, else its first field, else name. */
    private function identityField(): string
    {
        $first = null;
        foreach ($this->schema as $f) {
            $name = $f instanceof Field ? $f->name : (is_string($f) ? $f : null);
            if ($name === null) { continue; }
            $first ??= $name;
            if ($f instanceof Field ? $f->role === 'identity' : Field::inferRole($name, 'string') === 'identity') {
                return $name;
            }
        }
        return $first ?? 'name';
    }

    /** @param array<string,mixed> $entry @return array<string,mixed> */
    private function canonicalize(array $entry): array
    {
        $own = $this->schemaNames();
        $out = [];
        foreach ($entry as $k => $v) {
            // A key that is itself a schema field keeps its name (a "title" field stays "title").
            $key = isset($own[$k]) ? $k : (self::ALIASES[$k] ?? $k);
            if (!isset($out[$key]) || $out[$key] === null || $out[$key] === '') {
                $out[$key] = $v;
            }
        }
        return $out;
    }

    /** @return array<string,true> */
    private function schemaNames(): array
    {
        $out = [];
        foreach ($this->schema as $f) {
            $name = $f instanceof Field ? $f->name : (is_string($f) ? $f : '');
            if ($name !== '') { $out[$name] = true; }
        }
        return $out;
    }

    /** An entry's non-empty values with case and spacing folded, in key order. */
    private static function entrySignature(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if ($v === null || $v === '' || $v === []) { continue; }
            $out[(string) $k] = is_scalar($v) ? (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $v))) : $v;
        }
        ksort($out);
        return $out;
    }
}
