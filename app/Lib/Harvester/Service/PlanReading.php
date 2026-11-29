<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Enrich\GapFillCandidates;
use App\Lib\Harvester\Entity\{Normalizer, SchemaFields};
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Llm\Models;
use App\Lib\Harvester\Provider\{ProviderCatalog, ProviderInstance};
use App\Lib\Harvester\Read\PageCountry;

/**
 * The plan card's Reading lines (spec 6.1; operator 2026-11-23): how a run of the plan reads, as this install is configured, so a
 * person sees what gets called. Each line is said only from configuration, never guessed. The hosted edition says no provider
 * and no model (fetch and models below; operator 2026-11-29), only the lines a person can act on:
 *
 *   fetch     the provider that leads the search's chains (its own provider routing, else providers.yml's; hosted: Ujeebu, as
 *             HostedEnvironment::providerSelection makes every pass), for its searches (when a source is a search: /serp) and its
 *             pages, "JavaScript when needed" (the page reader renders a page when its site guide or a plain read says so). An
 *             instance whose key is not set is passed over, as ProviderResolver passes it over, when any of the chain's keys are
 *             known here (none known: the chain's first)
 *   country   the countries the planned sources' pages are read from (Read\PageCountry, as a run decides it: a listing's or a
 *             site's own country-code domain, a search's own country when its place names one), said only when one needs a
 *             country other than the page provider's default exit (providers.yml default_exit_country)
 *   models    the AI that reads pages and the one that checks rows: harvester.yml's reading.llm (a run reads pages with it, in both
 *             editions: Settings holds its key) and the fast model the judge asks (Llm\Models::fastOf), each named readably
 *   own page  each row's own page read for what its listing leaves out: the gap fill and detail reads, on while gap_fill.max_share
 *             is above 0 and the search has a column besides its name
 *   own site  each row's own website read for its missing phone or email (the gap fill's site types, GapFillCandidates::SITE_TYPES),
 *             when the search has a website column and such columns
 */
final class PlanReading
{
    /** @var ?array{0: ProviderCatalog, 1: HarvesterConfig} providers.yml and harvester.yml, as read */
    private static ?array $files = null;

    /** @param ?array<string, string> $env the keys an instance needs, by their variable (null: this process's environment) */
    public function __construct(private readonly ProviderCatalog $providers, private readonly HarvesterConfig $config, private readonly ?array $env = null) {}

    /** This install's: providers.yml and harvester.yml (read once a process), and the process's environment. */
    public static function installed(): self
    {
        if (self::$files === null) {
            $dir = dirname(__DIR__, 3) . '/Config';
            try { $config = HarvesterConfig::fromFile($dir . '/harvester.yml'); } catch (\Throwable) { $config = HarvesterConfig::defaults(); }
            self::$files = [ProviderCatalog::fromFile($dir . '/providers.yml'), $config];
        }
        return new self(self::$files[0], self::$files[1]);
    }

    /**
     * @param array<string, list<string>> $selection the search's provider routing (endpoint => instances, in order; [] for the install's)
     * @param list<array<string, mixed>> $sources the plan's source lines (PlanSources::of)
     * @param list<array<string, mixed>> $schema the search's columns the card shows
     * @param array<string, mixed> $searchSources the search's own sources (its place: serp_location, location), [] when not given
     * @param string $objective the search's request (its place when the sources give none)
     * @return list<string>
     */
    public function lines(array $selection, array $sources, array $schema, array $searchSources = [], string $objective = ''): array
    {
        $out = [];
        $selection = \App\Lib\Edition\Extensions::keys()->providerSelection($selection);
        $searches = array_filter($sources, static fn(array $l): bool => ($l['endpoint'] ?? '') === '/serp') !== [];
        $pages = $this->lead('scrape', $selection);
        $search = $searches ? $this->lead('serp', $selection) : '';
        // The hosted edition names no provider and no model (operator 2026-11-29): its pages are always fetched by Ujeebu, and
        // the AI it uses is its own business; a self-hosted install chose both and sees them.
        $hosted = \App\Lib\Account\Edition::isHosted();
        if ($hosted) {
            // Nothing to name.
        } elseif ($pages !== '' && $search === $pages) {
            $out[] = 'Searches and pages fetched with ' . $pages . ', JavaScript when needed';
        } else {
            if ($search !== '') { $out[] = 'Searches with ' . $search; }
            if ($pages !== '') { $out[] = 'Pages fetched with ' . $pages . ', JavaScript when needed'; }
        }
        $country = $pages !== '' ? $this->countryLine($selection, $sources, $searchSources, $objective) : '';
        if ($country !== '') { $out[] = $country; }

        // A run's page reader asks reading.llm (its model, else the fast one on Anthropic); its judge asks the fast model.
        $reading = $this->config->readingLlm();
        $model = trim($reading['model']);
        $judge = Models::fastOf($this->config);
        if ($hosted) {
            // Nothing to name.
        } elseif (($reading['provider'] === 'anthropic' || !empty($reading['routed'])) && ($model === '' || $model === $judge)) {
            $out[] = 'AI reads pages and checks rows with ' . self::model($judge) . (!empty($reading['routed']) && $reading['provider'] !== 'anthropic' ? ' (' . (string) ($reading['label'] ?? '') . ')' : '');
        } else {
            if ($model !== '') { $out[] = 'AI reads pages with ' . self::model($model) . ' (' . ucfirst($reading['provider']) . ')'; }
            $out[] = 'AI checks rows with ' . self::model($judge);
        }

        if ($this->config->gapFillMaxShare() > 0) {
            $readable = SchemaFields::pageReadable($schema);
            $identity = Normalizer::identityFieldName($schema);
            if (array_diff($readable, [$identity]) !== []) { $out[] = "Each row's own page read for what its listing leaves out"; }
            $websites = Normalizer::websiteFieldNames($schema);
            $site = [];
            foreach ($schema as $f) {
                [$name, $type] = Normalizer::describe($f);
                if (in_array($type, GapFillCandidates::SITE_TYPES, true) && in_array($name, $readable, true) && !in_array($name, $websites, true)) {
                    $site[] = self::lower(Workbook::label($name));
                }
            }
            if ($websites !== [] && $site !== []) { $out[] = "Each row's own website read for a missing " . self::either($site); }
        }
        return $out;
    }

    /**
     * A model's id as a name: a dated or versioned id of words and numbers ("claude-haiku-5-5", "claude-haiku-4-5-20251001") as
     * its words and its version ("Claude Haiku 5.5", "Claude Haiku 4.5"); any other id as it is ("gpt-4o", "llama3.1").
     */
    public static function model(string $id): string
    {
        $id = trim($id);
        if (!preg_match('/^([a-z]+(?:-[a-z]+)+)((?:-\d{1,2})+)(?:-\d{8})?$/', $id, $m)) { return $id; }
        $words = array_map('ucfirst', explode('-', $m[1]));
        return implode(' ', $words) . ' ' . implode('.', explode('-', ltrim($m[2], '-')));
    }

    /** Most countries named in the country line; more are counted. */
    private const MAX_COUNTRIES_NAMED = 3;

    /**
     * "Pages from Morocco sites read from Morocco when the provider allows it": the countries the planned sources' pages are
     * read from (a listing page's or a site's host, PageCountry::of; a search's own country for a search's pages), '' when
     * none needs one.
     *
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed> $search
     */
    private function countryLine(array $selection, array $lines, array $search, string $objective): string
    {
        $pc = PageCountry::forSearch($search, $objective, $this->leadInstance('scrape', $selection)?->defaultExitCountry);
        $own = $pc->searchCountry() !== $pc->defaultExit() ? $pc->searchCountry() : null;
        $codes = [];
        foreach ($lines as $l) {
            $host = self::lineHost($l);
            $c = $host !== '' ? $pc->of('https://' . $host . '/') : (($l['endpoint'] ?? '') === '/serp' ? $own : null);
            if ($c !== null) { $codes[$c] = true; }
        }
        $names = array_map(static fn(string $c): string => self::countryName($c), array_keys($codes));
        if ($names === []) { return ''; }
        if (count($names) === 1) { return 'Pages from ' . $names[0] . ' sites read from ' . $names[0] . ' when the provider allows it'; }
        $said = count($names) <= self::MAX_COUNTRIES_NAMED
            ? implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names) . ' sites'
            : 'sites of ' . count($names) . ' countries';
        return 'Pages from ' . $said . ' read from their own country when the provider allows it';
    }

    /** The host a source line reads: a listing page's, a site's own search's or a site: search's ('' for a search of the web). */
    private static function lineHost(array $l): string
    {
        $page = trim((string) ($l['page'] ?? ''));
        if ($page !== '') { return strtolower(explode('/', $page, 2)[0]); }
        return trim((string) ($l['via'] ?? '')) !== '' ? strtolower(trim((string) ($l['name'] ?? ''))) : '';
    }

    /** A country's name in English ("Morocco", "United Kingdom"), its code when none is known. */
    private static function countryName(string $code): string
    {
        $name = class_exists(\Locale::class) ? (string) \Locale::getDisplayRegion('-' . $code, 'en') : '';
        return $name !== '' && $name !== $code ? $name : $code;
    }

    /** The name of the instance that leads $endpoint's chain for $selection ('' when it has none). */
    private function lead(string $endpoint, array $selection): string
    {
        return $this->leadInstance($endpoint, $selection)?->display() ?? '';
    }

    /** The instance that leads $endpoint's chain for $selection (null when it has none). */
    private function leadInstance(string $endpoint, array $selection): ?ProviderInstance
    {
        $env = $this->env ?? getenv();
        $chain = [];
        foreach ((array) ($selection[$endpoint] ?? $this->providers->availableFor($endpoint)) as $name) {
            try { $i = $this->providers->instance((string) $name); } catch (\InvalidArgumentException) { continue; }
            if ($i->optInEnv !== null && (string) ($env[$i->optInEnv] ?? '') !== '1') { continue; }
            $chain[] = $i;
        }
        $keyed = array_values(array_filter($chain, static fn($i): bool => $i->keyEnv !== '' && (string) ($env[$i->keyEnv] ?? '') !== ''));
        return $keyed[0] ?? $chain[0] ?? null;
    }

    /** "phone", "phone or email", "phone, email or fax". @param list<string> $words */
    private static function either(array $words): string
    {
        $words = array_values(array_unique($words));
        return count($words) > 1 ? implode(', ', array_slice($words, 0, -1)) . ' or ' . end($words) : (string) ($words[0] ?? '');
    }

    private static function lower(string $s): string
    {
        $s = trim($s);
        return mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }
}
