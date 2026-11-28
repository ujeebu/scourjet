<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Entity\Countries;

/**
 * The data APIs this install knows (app/Config/data_apis/*.json, one ApiDescription each; docs/data-apis.md), behind the parked
 * switch data_apis. A search is offered only those that fit it (relevant()): its kind of row or its words hold one of an API's
 * fit words, and its place, when it names one, is in the API's coverage (an API whose coverage says `place_required`, a national
 * registry, only when it names a place and every place it names is inside); at most data_api.listed_max, the best fitting first.
 * An API whose key is required (GitHub's, YouTube's) is offered only once this server holds that key (ApiDescription::available).
 * With the parked data_api_terms on, an API whose own terms the search's ask does not fit (ApiTerms::conflict on its DataUse: how
 * its rows will be used, how often it repeats) is offered to none of its plans either (leftOutForTerms() says which and why).
 *
 * Which of them a search may be offered at all is the edition's (forEdition(): Edition\KeyResolver::dataSources, a
 * DataSourceChoice): self-hosted the ones turned on in Settings > Data sources, hosted the approved list; the edition's own
 * terms for an API (hosted: one approved for some uses only) are read beside the API's (conflict()), always.
 */
final class DataApis
{
    /** The parked switch (app/Config/parked.json). */
    public const SWITCH = 'data_apis';

    private static ?self $installed = null;

    /**
     * @param array<string, ApiDescription> $apis
     * @param ?DataSourceChoice $choice the edition's choice these are offered by (offeredBy()); null: every one, no terms of its own
     */
    public function __construct(private readonly array $apis, private readonly ?DataSourceChoice $choice = null) {}

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /** The bundled descriptions (read once; a file that fails its check stops the install loudly: a test reads them all). */
    public static function installed(): self
    {
        return self::$installed ??= self::fromDir(dirname(__DIR__, 3) . '/Config/data_apis');
    }

    /**
     * The bundled descriptions the edition offers (Edition\KeyResolver::dataSources): what the planner, the plan check, the
     * plan card and a pass read. Asked again each call, so a person's switch counts from the next plan or pass.
     */
    public static function forEdition(): self
    {
        return self::installed()->offeredBy(\App\Lib\Edition\Extensions::keys()->dataSources());
    }

    /** These descriptions as $choice offers them: those it does not are left out, and its own terms are read beside each API's. */
    public function offeredBy(DataSourceChoice $choice): self
    {
        return new self(array_filter($this->apis, static fn(ApiDescription $a): bool => $choice->offers($a)), $choice);
    }

    /**
     * Why a search whose rows are used so may not read $api, in words after its name: the edition's own terms for it (hosted:
     * an API approved for some uses only), else, with data_api_terms on, the API's own (ApiTerms::conflict); null when it may.
     */
    public function conflict(ApiDescription $api, DataUse $use): ?string
    {
        $why = $this->choice?->conflict($api, $use);
        if ($why !== null) { return $why; }
        return ApiTerms::on() ? $api->terms()->conflict($use) : null;
    }

    public static function fromDir(string $dir): self
    {
        $apis = [];
        foreach (glob(rtrim($dir, '/') . '/*.json') ?: [] as $f) {
            $a = ApiDescription::fromFile($f);
            if (isset($apis[$a->id()])) { throw new \InvalidArgumentException('data API ' . $a->id() . ' is described twice'); }
            $apis[$a->id()] = $a;
        }
        ksort($apis);
        return new self($apis);
    }

    public function get(string $id): ?ApiDescription
    {
        return $this->apis[strtolower(trim($id))] ?? null;
    }

    /** @return array<string, ApiDescription> */
    public function all(): array
    {
        return $this->apis;
    }

    /**
     * The APIs that fit a search, at most $max, the best first: each whose fit words its kind of row (the setup's reading, its
     * entity type and words) or its request hold, as whole words, its kind's hits first; one whose coverage holds none of the
     * search's countries (its place, else the places its request names) is left out, and one whose terms the search's ask does
     * not fit (conflict(): the edition's, and with data_api_terms on the API's own; leftOutForTerms()). With the search's prices
     * given, one they cannot price (a paid API whose account's rate cannot be read: DataApiPrices) is left out too.
     *
     * @return list<ApiDescription>
     */
    public function relevant(Dataset $d, int $max, ?DataApiPrices $prices = null): array
    {
        $use = DataUse::of($d);
        $fit = array_values(array_filter($this->fitting($d), fn(ApiDescription $a): bool => $this->conflict($a, $use) === null && ($prices === null || $prices->offers($a))));
        return array_slice($fit, 0, max(0, $max));
    }

    /**
     * The APIs that fit a search but whose terms its ask does not (conflict(): the edition's, and with data_api_terms on the
     * API's own; none when nothing restricts), each with why in words ("its data may not be sold or redistributed"): the
     * planner reads their records' own pages instead.
     *
     * @return list<array{api: ApiDescription, why: string}>
     */
    public function leftOutForTerms(Dataset $d): array
    {
        $use = DataUse::of($d);
        $out = [];
        foreach ($this->fitting($d) as $a) {
            $why = $this->conflict($a, $use);
            if ($why !== null) { $out[] = ['api' => $a, 'why' => $why]; }
        }
        return $out;
    }

    /** The edition's words for an API it does not offer ("it is off in Settings > Data sources"); '' with no choice. */
    public function offWords(): string
    {
        return $this->choice?->offWords() ?? '';
    }

    /** @return list<ApiDescription> every API that fits the search (its words, its place, its key), the best first */
    private function fitting(Dataset $d): array
    {
        $s = $d->sources;
        $u = is_array($s['understanding'] ?? null) ? $s['understanding'] : [];
        $kind = ' ' . ApiDescription::fold(implode(' ', array_filter(array_map(static fn($v): string => is_scalar($v) ? (string) $v : '',
            [$u['kind'] ?? null, $s['entity_type'] ?? null, ...(array) ($s['entity_terms'] ?? [])])))) . ' ';
        // A site's address the request names is no word of it ("the books.toscrape.com catalogue" asks no books index).
        $request = ' ' . ApiDescription::fold((string) preg_replace('~\b(?:https?://)?[\w-]+(?:\.[\w-]+)*\.[a-z]{2,24}\b(?:/\S*)?~i', ' ',
            $d->objective . ' ' . $d->request . ' ' . (is_string($u['criteria'] ?? null) ? $u['criteria'] : ''))) . ' ';
        $places = self::countries($d);
        $ranked = [];
        foreach ($this->apis as $id => $api) {
            // An API that needs a key this server does not hold is offered to no search.
            if (!$api->available()) { continue; }
            [$k, $r] = [0, 0];
            foreach ($api->fitWords() as $w) {
                if (str_contains($kind, ' ' . $w . ' ')) { $k++; }
                if (str_contains($request, ' ' . $w . ' ')) { $r++; }
            }
            if ($k + $r === 0) { continue; }
            if ($places !== [] && $api->coverage() !== [] && array_intersect($places, $api->coverage()) === []) { continue; }
            // A national registry (coverage.place_required) only for a search whose place is inside it: none said, or a region
            // beyond it (Europe), not offered.
            if ($api->placeRequired() && ($places === [] || array_diff($places, $api->coverage()) !== [])) { continue; }
            $ranked[] = [-$k, -$r, $id, $api];
        }
        usort($ranked, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        return array_column($ranked, 3);
    }

    /** @return list<string> the search's countries (alpha-2): its place's, else the places its request names; none: no place said */
    private static function countries(Dataset $d): array
    {
        $c = Countries::standard();
        $codes = $c->codesOf($d->sources['serp_location'] ?? $d->sources['location'] ?? null);
        if ($codes === []) { $codes = $c->locationsIn($d->objective); }
        return array_values(array_unique(array_map(static fn($x): string => strtoupper((string) $x), $codes)));
    }
}
