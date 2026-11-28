<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Harvester\Entity\Countries;
use App\Lib\Harvester\Provider\ProviderCatalog;

/**
 * The country a page is read from through the page provider's geo targeting (`proxy_country`, an uppercase ISO 3166-1
 * alpha-2 code), or none:
 *
 * - the host's country-code domain when it names one country: shop.example.co.uk and example.uk are GB, example.de is DE
 *   (the country vocabulary's domains, Entity\Countries::ofHost, and app/Config/cctld-countries.json `domains`). A ccTLD
 *   that file lists as used generically (`generic`: .io, .co, .ai, .tv, .me, .fm...) or as no single country's
 *   (`not_one_country`: .eu) names none, and neither does a generic domain (.com, .org, .app);
 * - else the search's own country, when its place names exactly one: sources.serp_location, else sources.location, read
 *   as the engine reads a search's countries (Countries::resolve: "Lyon, France" is France; "Europe", "US, UK" or a list
 *   of two are several, "Austin, TX" names none); a search with no place at all: the one country its request names with
 *   location wording ("operating in Portugal": Countries::locationsIn);
 * - none when that country is the page provider's default exit (providers.yml `default_exit_country`: Ujeebu's is US): a
 *   read from there is what the provider does anyway, so the request stays as it was.
 *
 * Only the country is decided here: it never asks for a dearer proxy type. A read with a country is another copy of the
 * page than one read from the default exit: the saved pages keep it apart (modeSuffix). No site is named in code.
 */
final class PageCountry
{
    /** The request parameter a page read carries its country in (Ujeebu's; ScraperAPI maps it to its own). */
    public const PARAM = 'proxy_country';

    /** @var ?array{domains: array<string, string>, generic: array<string, string>, not_one_country: array<string, string>} */
    private static ?array $data = null;

    /** @var array<string, ?string> host => its country, as decided */
    private array $hosts = [];

    /**
     * @param array<string, string> $domains domain label => ISO2 (a label that is not its country's code)
     * @param array<string, true> $none domain labels that name no country (generic, or no single country's)
     */
    private function __construct(
        private readonly ?string $searchCountry,
        private readonly ?string $defaultExit,
        private readonly array $domains,
        private readonly array $none,
        private readonly Countries $countries,
    ) {}

    /**
     * The page countries of a search: its sources (serp_location, location), its request (for a search with no place) and
     * the page provider's default exit country (null: none known, every country is sent).
     *
     * @param array<string, mixed> $sources
     * @param ?array<string, mixed> $data cctld-countries.json as decoded (null: the installed file)
     */
    public static function forSearch(array $sources, string $objective = '', ?string $defaultExit = null, ?Countries $countries = null, ?array $data = null): self
    {
        $countries ??= Countries::standard();
        $d = $data !== null ? self::parse($data) : self::installedData();
        $place = $sources['serp_location'] ?? $sources['location'] ?? null;
        $codes = self::hasPlace($place) ? ($countries->resolve($place) ?? []) : $countries->locationsIn($objective);
        $codes = array_values(array_unique(array_map('strtoupper', $codes)));
        $exit = is_string($defaultExit) && preg_match('/^[A-Za-z]{2}$/', trim($defaultExit)) === 1 ? strtoupper(trim($defaultExit)) : null;
        return new self(count($codes) === 1 ? $codes[0] : null, $exit, $d['domains'],
            array_fill_keys([...array_keys($d['generic']), ...array_keys($d['not_one_country'])], true), $countries);
    }

    /**
     * The page countries of a search read through this install's page providers: the default exit of the instance that leads
     * the scrape chain for its provider routing (ProviderCatalog::lead, providers.yml).
     *
     * @param array<string, mixed> $sources
     * @param array<string, list<string>> $selection the search's provider routing (endpoint => instances; [] for the install's)
     * @param ?array<string, string> $env the keys an instance needs, by their variable (null: this process's environment)
     */
    public static function installed(array $sources, string $objective = '', array $selection = [], ?array $env = null): self
    {
        static $catalog = null;
        $catalog ??= ProviderCatalog::installed();
        $lead = $catalog->lead('scrape', \App\Lib\Edition\Extensions::keys()->providerSelection($selection), $env ?? getenv());
        return self::forSearch($sources, $objective, $lead?->defaultExitCountry);
    }

    /** The country $url is read from (uppercase ISO2), or null: read from the provider's default exit. */
    public function of(string $url): ?string
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST)));
        if ($host === '' && preg_match('#^[a-z0-9.-]+(?:/|$)#i', $url) === 1) {
            $host = strtolower(explode('/', $url, 2)[0]);   // an address written without its scheme
        }
        if ($host === '') { return null; }
        if (!array_key_exists($host, $this->hosts)) {
            $c = $this->hostCountry($host) ?? $this->searchCountry;
            $this->hosts[$host] = $c !== null && $c !== $this->defaultExit ? $c : null;
        }
        return $this->hosts[$host];
    }

    /** The country $host's own domain names (uppercase ISO2), null for a generic one (the default exit is not applied). */
    public function hostCountry(string $host): ?string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        $dot = strrpos($host, '.');
        if ($dot === false) { return null; }
        $label = substr($host, $dot + 1);
        if (isset($this->none[$label])) { return null; }
        return $this->domains[$label] ?? $this->countries->ofHost($host);
    }

    /** The search's one country (uppercase ISO2) before the default exit is applied; null when it has none or several. */
    public function searchCountry(): ?string
    {
        return $this->searchCountry;
    }

    /** The page provider's default exit country (uppercase ISO2), null when not known. */
    public function defaultExit(): ?string
    {
        return $this->defaultExit;
    }

    /**
     * $opts with the country $url is read from (PARAM), when it has one; a country the caller already set is kept.
     *
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    public function apply(string $url, array $opts): array
    {
        $c = $this->of($url);
        return $c === null || (isset($opts[self::PARAM]) && $opts[self::PARAM] !== '') ? $opts : $opts + [self::PARAM => $c];
    }

    /** The part of a saved page's read mode that says the country it was read from (";proxy_country=GB"), '' for none. */
    public static function modeSuffix(?string $country): string
    {
        $c = strtoupper(trim((string) $country));
        return $c === '' ? '' : ';' . self::PARAM . '=' . $c;
    }

    /** The country a saved page's read mode says it was read from (modeSuffix), null for none. */
    public static function ofMode(string $mode): ?string
    {
        foreach (array_slice(explode(';', $mode), 1) as $part) {
            if (str_starts_with($part, self::PARAM . '=')) {
                $c = strtoupper(substr($part, strlen(self::PARAM) + 1));
                return $c !== '' ? $c : null;
            }
        }
        return null;
    }

    /** A search place that says something: a non-empty value, or a list holding one. */
    private static function hasPlace(mixed $place): bool
    {
        foreach ((array) $place as $p) {
            if (is_scalar($p) && trim((string) $p) !== '') { return true; }
        }
        return false;
    }

    /** cctld-countries.json, read once. @return array{domains: array<string, string>, generic: array<string, string>, not_one_country: array<string, string>} */
    private static function installedData(): array
    {
        if (self::$data === null) {
            $raw = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/cctld-countries.json'), true);
            self::$data = self::parse(is_array($raw) ? $raw : []);
        }
        return self::$data;
    }

    /** @param array<string, mixed> $raw @return array{domains: array<string, string>, generic: array<string, string>, not_one_country: array<string, string>} */
    private static function parse(array $raw): array
    {
        $domains = [];
        foreach ((array) ($raw['domains'] ?? []) as $label => $code) {
            if (is_string($code) && preg_match('/^[A-Za-z]{2}$/', $code) === 1) { $domains[strtolower((string) $label)] = strtoupper($code); }
        }
        $labels = static function (mixed $m): array {
            $out = [];
            foreach ((array) $m as $label => $why) { $out[strtolower((string) $label)] = (string) $why; }
            return $out;
        };
        return ['domains' => $domains, 'generic' => $labels($raw['generic'] ?? []), 'not_one_country' => $labels($raw['not_one_country'] ?? [])];
    }
}
