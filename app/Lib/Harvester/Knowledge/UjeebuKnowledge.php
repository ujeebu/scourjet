<?php
namespace App\Lib\Harvester\Knowledge;

use App\Lib\Harvester\Repository\File\AtomicFile;

/**
 * Read model of Ujeebu's public site/recipe knowledge base. Prefers the newest synced copy under
 * <storage>/versions/<id> (pointed to by <storage>/current); falls back to the bundled snapshot.
 */
final class UjeebuKnowledge
{
    /** @var array<string,SiteGuide> */
    private array $sites = [];
    /** @var list<Recipe> */
    private array $recipes = [];
    /** @var list<SearchRecipe> */
    private array $search = [];
    /** @var array{search_types:list<string>,params:list<string>,enums:array<string,list<string>>} */
    private array $serp = ['search_types' => [], 'params' => [], 'enums' => []];
    /** @var array<string,list<string>> GET parameter names by API path, from the API description */
    private array $endpoints = [];
    /** @var array<string,list<string>> JSON body field names of the POST form of an API path, from the API description */
    private array $bodies = [];
    private string $version = '';
    private ?string $syncedAt = null;

    private function __construct() {}

    public static function load(string $storageDir, string $bundleDir): self
    {
        $current = @file_get_contents(rtrim($storageDir, '/') . '/current');
        $id = is_string($current) ? trim($current) : '';
        if ($id !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $id)) {
            try {
                return self::fromDir(rtrim($storageDir, '/') . '/versions/' . $id);
            } catch (\Throwable $e) {
                error_log('SJ knowledge: synced copy ' . $id . ' unusable, using bundle: ' . $e->getMessage());
            }
        }
        return self::fromDir($bundleDir);
    }

    /** Synced copies of this install: <SCOURJET_STORAGE or storage/scourjet>/knowledge/ujeebu. */
    public static function defaultStorageDir(): string
    {
        $root = getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 4) . '/storage/scourjet';
        return rtrim($root, '/') . '/knowledge/ujeebu';
    }

    /** The snapshot shipped with the app. */
    public static function defaultBundleDir(): string
    {
        return dirname(__DIR__, 3) . '/Config/knowledge/ujeebu';
    }

    /** This install's knowledge (synced copy, else bundle); null when neither loads, so callers use built-in defaults. */
    public static function installed(): ?self
    {
        try {
            return self::load(self::defaultStorageDir(), self::defaultBundleDir());
        } catch (\Throwable $e) {
            error_log('SJ knowledge: no usable copy, using built-in defaults: ' . $e->getMessage());
            return null;
        }
    }

    /** @throws \RuntimeException when the directory does not hold a usable copy */
    public static function fromDir(string $dir): self
    {
        $sites = AtomicFile::readJson($dir . '/sites.json');
        $recipes = AtomicFile::readJson($dir . '/recipes.json');
        $swagger = AtomicFile::readJson($dir . '/swagger.json');
        $meta = is_file($dir . '/meta.json') ? AtomicFile::readJson($dir . '/meta.json') : [];
        if (!is_array($sites['sites'] ?? null) || !is_array($recipes['recipes'] ?? null)) {
            throw new \RuntimeException("Knowledge copy {$dir} is not in the expected format");
        }
        $k = new self();
        $k->version = (string) ($meta['version'] ?? basename($dir));
        $k->syncedAt = isset($meta['synced_at']) ? (string) $meta['synced_at'] : null;
        $k->serp = self::serpFrom($swagger);
        foreach ((array) ($swagger['paths'] ?? []) as $path => $ops) {
            $names = [];
            foreach ((array) ($ops['get']['parameters'] ?? []) as $p) {
                if (is_array($p) && isset($p['name'])) {
                    $names[] = (string) $p['name'];
                }
            }
            if ($names !== []) {
                $k->endpoints[(string) $path] = $names;
            }
            $body = (array) ($ops['post']['requestBody']['content']['application/json']['schema'] ?? []);
            if (is_string($body['$ref'] ?? null) && str_starts_with($body['$ref'], '#/components/schemas/')) {
                $body = (array) ($swagger['components']['schemas'][substr($body['$ref'], strlen('#/components/schemas/'))] ?? []);
            }
            if (is_array($body['properties'] ?? null) && $body['properties'] !== []) {
                $k->bodies[(string) $path] = array_values(array_map('strval', array_keys($body['properties'])));
            }
        }

        $byDomain = [];
        foreach ($recipes['recipes'] as $r) {
            $rc = is_array($r) ? Recipe::fromFeed($r) : null;
            if ($rc !== null) {
                $k->recipes[] = $rc;
                $byDomain[$rc->domain][] = $rc;
            }
        }
        foreach ($sites['sites'] as $s) {
            if (!is_array($s) || empty($s['domain'])) {
                continue;
            }
            $domain = strtolower((string) $s['domain']);
            $rs = $byDomain[$domain] ?? [];
            $k->sites[$domain] = new SiteGuide(
                $domain,
                (string) ($s['site'] ?? $domain),
                (string) ($s['category'] ?? ''),
                (string) ($s['status'] ?? ''),
                $rs ? $rs[0]->settings : [],
                $rs,
                is_array($s['reveal'] ?? null) ? $s['reveal'] : null,
                is_numeric($s['price']['credits_per_page'] ?? null) ? (float) $s['price']['credits_per_page'] : null,
            );
            $sr = SearchRecipe::fromFeed($s);
            if ($sr !== null) {
                $k->search[] = $sr;
            }
        }
        return $k;
    }

    /** @return array{search_types:list<string>,params:list<string>,enums:array<string,list<string>>} enums: allowed values by param */
    public static function serpFrom(array $swagger): array
    {
        $types = [];
        $names = [];
        $enums = [];
        foreach ((array) ($swagger['paths']['/serp']['get']['parameters'] ?? []) as $p) {
            if (!is_array($p) || !isset($p['name'])) {
                continue;
            }
            $names[] = (string) $p['name'];
            if (is_array($p['schema']['enum'] ?? null)) {
                $enums[(string) $p['name']] = array_values(array_map('strval', $p['schema']['enum']));
            }
            if ($p['name'] === 'search_type') {
                $types = $enums['search_type'] ?? [];
            }
        }
        return ['search_types' => $types, 'params' => $names, 'enums' => $enums];
    }

    public function version(): string
    {
        return $this->version;
    }

    public function syncedAt(): ?string
    {
        return $this->syncedAt;
    }

    /** @return array{sites:int,recipes:int,search:int,blocked:int} */
    public function counts(): array
    {
        return [
            'sites' => count($this->sites),
            'recipes' => count($this->recipes),
            'search' => count($this->search),
            'blocked' => count(array_filter($this->sites, fn(SiteGuide $s) => $s->isBlocked())),
        ];
    }

    /** Matches the host or any parent domain of it, so www. and subdomains find the base site. */
    public function site(string $hostOrUrl): ?SiteGuide
    {
        $host = self::host($hostOrUrl);
        while ($host !== '' && str_contains($host, '.')) {
            if (isset($this->sites[$host])) {
                return $this->sites[$host];
            }
            $host = substr($host, (int) strpos($host, '.') + 1);
        }
        return null;
    }

    /** The recipe of the URL's site: the page type when given, else the most specific pattern match. */
    public function recipeFor(string $url, ?string $pageType = null): ?Recipe
    {
        $site = $this->site($url);
        if ($site === null) {
            return null;
        }
        $best = null;
        foreach ($site->recipes as $r) {
            if ($pageType !== null && $r->pageType !== $pageType) {
                continue;
            }
            if ($r->matches($url) && ($best === null || $r->specificity() > $best->specificity())) {
                $best = $r;
            }
        }
        if ($best === null && $pageType !== null) {
            foreach ($site->recipes as $r) {
                if ($r->pageType === $pageType) {
                    return $r;
                }
            }
        }
        return $best;
    }

    /** @return list<SearchRecipe> */
    public function searchRecipes(?string $category = null): array
    {
        return array_values(array_filter($this->search, fn(SearchRecipe $s) => $category === null || $s->category === $category));
    }

    /** The site search of a host (or its parent domain), if the site has one. */
    public function searchRecipeFor(string $hostOrUrl): ?SearchRecipe
    {
        $site = $this->site($hostOrUrl);
        foreach ($site === null ? [] : $this->search as $s) {
            if ($s->domain === $site->domain) {
                return $s;
            }
        }
        return null;
    }

    /**
     * True when a plan seed points at a host the guides mark blocked or login-walled: a URL, a
     * site:<host> operator in a query, a {query} whose query does either, or a {site} search.
     */
    public function seedIsOffLimits(mixed $seed): bool
    {
        $hosts = [];
        if (is_array($seed) && is_string($seed['site'] ?? null)) {
            $hosts[] = $seed['site'];
        } elseif (is_array($seed) && is_scalar($seed['query'] ?? null)) {
            $seed = (string) $seed['query'];
        }
        if (is_string($seed)) {
            if (preg_match('#^https?://#i', trim($seed))) {
                $hosts[] = trim($seed);
            }
            if (preg_match_all('/\bsite:([^\s"\)]+)/i', $seed, $m)) {
                array_push($hosts, ...$m[1]);
            }
        }
        foreach ($hosts as $h) {
            if ($this->site($h)?->isOffLimits()) {
                return true;
            }
        }
        return false;
    }

    public function recipeNamed(string $name): ?Recipe
    {
        foreach ($this->recipes as $r) {
            if ($r->name === $name) {
                return $r;
            }
        }
        return null;
    }

    /**
     * The category the text is about: a category name (or its singular, underscores as spaces)
     * written as a word in it, optionally pluralized. When several appear, the strongest wins: the
     * first one used as a head noun (followed by the end, punctuation or a linking word, as in
     * "jobs for software engineers"), else the last one (in a compound the head comes last).
     */
    public function inferCategory(string $text): ?string
    {
        $t = mb_strtolower($text);
        $head = null;
        $headPos = PHP_INT_MAX;
        $last = null;
        $lastPos = -1;
        foreach ($this->categories() as $c) {
            $phrase = str_replace('_', ' ', mb_strtolower($c));
            // a plural's singular also counts ("job postings"); "-ss"/"-ws" endings are not plurals (e.g. a mass noun)
            $forms = array_unique([$phrase, (string) preg_replace('/(?<![sw])s$/', '', $phrase)]);
            foreach ($forms as $f) {
                if (mb_strlen($f) < 3) {
                    continue;
                }
                if (!preg_match_all('/(?<![\p{L}\p{N}])' . preg_quote($f, '/') . 's?(?![\p{L}\p{N}])(\s*[\p{L}\p{N}]+)?/u', $t, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                    continue;
                }
                foreach ($m as $hit) {
                    $pos = (int) $hit[0][1];
                    $next = trim((string) ($hit[1][0] ?? ''));
                    if (($next === '' || in_array($next, self::LINK_WORDS, true)) && $pos < $headPos) {
                        $head = $c;
                        $headPos = $pos;
                    }
                    if ($pos > $lastPos) {
                        $last = $c;
                        $lastPos = $pos;
                    }
                }
            }
        }
        return $head ?? $last;
    }

    /** Words after which a category word is the head of its phrase, not a modifier. */
    private const LINK_WORDS = ['for', 'in', 'at', 'near', 'from', 'with', 'and', 'or', 'of', 'on', 'to', 'by', 'across', 'around', 'that', 'which', 'who', 'where'];

    /**
     * Compact summary for the synthesizer and planner, built from the data only: the SERP
     * surface, categories with site counts, and for the category its site searches (with their
     * param names) and sites with listing or detail recipes; then the site searches of other
     * categories whose results fit (see fittingSearches); then the hosts never to plan.
     * @param list<string> $schemaFields the dataset's field names, when known
     */
    public function promptText(?string $category = null, array $schemaFields = []): string
    {
        $lines = [];
        if ($this->serp['search_types'] !== []) {
            $lines[] = 'serp search_type: ' . implode(', ', $this->serp['search_types']);
        }
        if ($this->serp['params'] !== []) {
            $lines[] = 'serp params: ' . implode(', ', $this->serp['params']);
        }
        $counts = [];
        foreach ($this->sites as $s) {
            if ($s->category !== '') {
                $counts[$s->category] = ($counts[$s->category] ?? 0) + 1;
            }
        }
        ksort($counts);
        $lines[] = 'site categories: ' . implode(', ', array_map(fn($c, $n) => "{$c} ({$n})", array_keys($counts), $counts));

        if ($category !== null && isset($counts[$category])) {
            $search = [];
            foreach ($this->searchRecipes($category) as $sr) {
                $guide = $this->sites[$sr->domain] ?? null;
                if ($guide !== null && $guide->isOffLimits()) {
                    continue;
                }
                $search[] = $sr->domain . '(' . implode(', ', array_column($sr->params, 'name')) . ')';
            }
            $read = [];
            foreach ($this->sites as $s) {
                if ($s->category !== $category || $s->isOffLimits()) {
                    continue;
                }
                $types = array_values(array_unique(array_filter(
                    array_map(fn(Recipe $r) => $r->pageType, $s->recipes),
                    fn($t) => $t === 'listing' || $t === 'detail',
                )));
                if ($types !== []) {
                    $read[] = $s->domain . '(' . implode(', ', $types) . ')';
                }
            }
            $lines[] = "category {$category}:";
            if ($search !== []) {
                $lines[] = '  site search (input {site, search:{param: value}}): ' . implode('; ', $search);
            }
            if ($read !== []) {
                $lines[] = '  recipes (pages read with them): ' . implode('; ', $read);
            }
        }

        $fit = $this->fittingSearches($category !== null && isset($counts[$category]) ? $category : null, $schemaFields);
        if ($fit !== []) {
            $lines[] = '  site search from other categories whose results fit these fields (input {site, search:{param: value}}): ' . implode('; ', $fit);
        }

        $off = [];
        foreach ($this->sites as $s) {
            if ($s->isOffLimits()) {
                $off[] = $s->domain;
            }
        }
        sort($off);
        if ($off !== []) {
            $lines[] = 'blocked or login wall, never plan: ' . implode(', ', $off);
        }
        return implode("\n", $lines);
    }

    /**
     * Site searches outside $category whose result recipe's item fields all fit the objective: they
     * are among the item fields of $category's own result recipes, or among the words of the
     * dataset field names ("job_title" → job, title). At least two item fields must be known.
     * @param list<string> $schemaFields
     * @return list<string> "domain(param, …)"
     */
    private function fittingSearches(?string $category, array $schemaFields): array
    {
        $ref = [];
        foreach ($category !== null ? $this->searchRecipes($category) : [] as $sr) {
            foreach ($this->recipeNamed($sr->resultRecipe)?->itemFields ?? [] as $f) {
                $ref[$f] = true;
            }
        }
        foreach ($schemaFields as $name) {
            $name = strtolower((string) $name);
            $ref[$name] = true;
            foreach (preg_split('/[^a-z0-9]+/', $name) ?: [] as $w) {
                if ($w !== '') {
                    $ref[$w] = true;
                }
            }
        }
        if ($ref === []) {
            return [];
        }
        $out = [];
        foreach ($this->search as $sr) {
            if ($sr->category === $category || ($this->sites[$sr->domain] ?? null)?->isOffLimits()) {
                continue;
            }
            $item = $this->recipeNamed($sr->resultRecipe)?->itemFields ?? [];
            if (count($item) >= 2 && array_diff($item, array_keys($ref)) === []) {
                $out[] = $sr->domain . '(' . implode(', ', array_column($sr->params, 'name')) . ')';
            }
        }
        return $out;
    }

    /** @return list<string> */
    public function categories(): array
    {
        $c = array_unique(array_filter(array_map(fn(SiteGuide $s) => $s->category, $this->sites)));
        sort($c);
        return array_values($c);
    }

    /** @return list<string> the GET parameter names the API description lists for $path ([] when it does not describe it) */
    public function endpointParams(string $path): array
    {
        return $this->endpoints[$path] ?? [];
    }

    /** @return list<string> the JSON body fields the POST form of $path takes (the API description's request schema) */
    public function bodyParams(string $path): array
    {
        return $this->bodies[$path] ?? [];
    }

    /** True when $path takes every one of $params, as a GET parameter or a POST body field. @param list<string> $params */
    public function accepts(string $path, array $params): bool
    {
        return array_diff($params, array_merge($this->endpointParams($path), $this->bodyParams($path))) === [];
    }

    /** @return array{search_types:list<string>,params:list<string>,enums:array<string,list<string>>} */
    public function serpParams(): array
    {
        return $this->serp;
    }

    /** @return array<string,string> status by domain, for diffing */
    public function siteStatuses(): array
    {
        return array_map(fn(SiteGuide $s) => $s->status, $this->sites);
    }

    /** @return list<string> */
    public function recipeNames(): array
    {
        return array_map(fn(Recipe $r) => $r->name, $this->recipes);
    }

    private static function host(string $hostOrUrl): string
    {
        $s = trim($hostOrUrl);
        $h = str_contains($s, '://') ? (string) parse_url($s, PHP_URL_HOST) : (string) preg_replace('~[/?#:].*$~', '', $s);
        return rtrim(strtolower($h), '.');
    }
}
