<?php
namespace App\Lib\Harvester\Knowledge;

use App\Lib\Clock;
use App\Lib\Harvester\Entity\SchemaFields;
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Reveal\PageLayout;

/**
 * What the searches on this server learned about each host, kept across searches and datasets
 * (as the host facts of the rules store):
 *
 *     {host: {detail_fields_seen: {fieldKey: count}, detail_yield: {fieldKey: [reads, filled]},
 *             credits: float, pages: int, updated_at}}
 *
 * - `detail_fields_seen`: how many searches found the host's listings without a field that its
 *   detail pages hold. Keyed by the field's kind (fieldKey): its type when the type says what the
 *   value is (phone, email, url, price, date, ...), so it carries over to a search whose columns
 *   are named differently; `type:<name>` when its schema has more than one field of the type;
 *   else `text:<its normalised name>` (SchemaFields::kind).
 * - `detail_yield`: per field kind, the detail pages read for it and how many filled it, and when
 *   that was last noted (`detail_yield_at`, Unix seconds); counts older than Frontier::DROP_TTL
 *   start again from the next reads. A search
 *   that read a field on enough pages without filling it once forgets one count of it
 *   (forgetDetailFields), so a host that stopped giving it falls out.
 * - `credits` / `pages`: what the host's pages (listings and detail pages) cost when fetched, for
 *   credit estimates before a search has measured its own.
 * - `reveal`: per page layout (Reveal\PageLayout), how the host's pages reveal what they hide
 *   behind a user action: `{layout: {recipe, keys, verified_at, reads, filled, failed_at,
 *   discovered_at}}`. `recipe` is the recipe that filled a wanted field (a learned, published or
 *   auto one), `keys` the field kinds it revealed, `reads`/`filled` the pages read with it since
 *   and how many filled a field; `failed_at` when every way failed on the probe pages (or the
 *   recipe was unlearned), `discovered_at` when the reading LLM was last asked for a recipe.
 *   Anything older than Frontier::DROP_TTL is not used. `reveal_credits` / `reveal_pages`: what
 *   the host's reveal reads cost. `reveal_await_failed_at`: when an awaited reveal of one of its
 *   pages came back as the page without the script having run (Reveal\AwaitFallbackRevealDriver):
 *   its reveals are run with the scroll wait instead for Frontier::DROP_TTL.
 * - `site_contacts`: the contact values the host shows as its own (its chrome, its own
 *   structured data: Attribution\PageLayout), by their comparable key (`phone:<last digits>`,
 *   `email:<address>`, `url:<host/path>`) => {pages (the last 5 that showed it), schema (its own
 *   structured data gives it), shared (the most distinct entities one search found the host
 *   giving it with others: Attribution\SharedPhones), at}: never a listed entity's value once
 *   seen on 2 pages, in its structured data or given to many entities, for 30 days; an entry's
 *   own block showing it later unlearns it, unless a search found it given to many entities.
 * - `crawl`: what the host's last crawl job came to (noteCrawl): its verdict, the tool, the pages
 *   read, the pages by why they gave nothing, and when. A refused host (blocked, robots) is out of
 *   the crawl's reach, never counted as a host without rows; it is not crawled again for 30 days.
 * - `relayed_rows`: per search (a short hash of its dataset, never its id or rows), the rows the
 *   host gave whose own page was read for them (`tried`) and how many of those it confirmed
 *   (`confirmed`), and when (`at`). A host whose rows were tried in several searches and never
 *   once confirmed by their own page is a weak source (weakSource): its pages are documents or
 *   listings of records it does not own. NOT ACTIVE: nothing writes or reads it in a pass yet;
 *   no outcome is a reliable signal so far (a row never confirmed is mostly a row whose own page
 *   was never read), so the writer and reader wait for the counts of own-page reads.
 *
 * The facts are the host facts of the rules store (RulesStore, storage/scourjet/knowledge/rules.json):
 * this class is the API over them, and the store keeps them with the layouts' rules. Every change is
 * a read-modify-write under the store's lock, written atomically. That lock is a leaf: nothing
 * else is locked while it is held. Given the path of the earlier host knowledge file
 * (knowledge/hosts.json), the store beside it is used and the file imported into it; without a
 * file the knowledge is kept in memory (tests).
 *
 * Given a second store ($fetch: hosted, the install's, KnowledgeScope), the facts about fetching a
 * host's pages, which hold no customer content (FETCH_FACTS: what its pages and reveal reads cost,
 * what a crawl of it came to), are read from and written to it, and every other fact (taken from a
 * workspace's searches, rows and marks) to the first. Each change goes to one store, under its lock.
 */
final class HostKnowledge
{
    /** The facts about fetching a host's pages: no request, row, value or mark in them. */
    public const FETCH_FACTS = ['credits', 'pages', 'crawl', 'reveal_credits', 'reveal_pages', 'reveal_await_failed_at'];

    private readonly RulesStore $rules;
    /** Where the fetch facts are kept: the same store, or (hosted) the install's. */
    private readonly RulesStore $fetch;

    public function __construct(string|RulesStore|null $store = null, ?RulesStore $fetch = null)
    {
        $this->rules = $store instanceof RulesStore ? $store
            : new RulesStore($store === null ? null : dirname($store) . '/rules.json', $store);
        $this->fetch = $fetch ?? $this->rules;
    }

    /** The rules store the facts are kept in. */
    public function rules(): RulesStore
    {
        return $this->rules;
    }

    /** The kind a field of $schema is learned under (SchemaFields::kind). */
    public static function fieldKey(mixed $field, array $schema = []): string
    {
        return SchemaFields::kind($field, $schema);
    }

    /**
     * The value keys of the contact details the host is known to show as its own
     * (Attribution\PageLayout::valueKey): seen so on $minPages pages or more, or in its own
     * structured data, within the last $maxDays days.
     *
     * @return list<string>
     */
    public function siteContacts(string $host, int $minPages = 2, int $maxDays = 30, ?int $now = null): array
    {
        $now ??= Clock::now();
        $out = [];
        foreach ((array) ($this->own()[self::bare($host)]['site_contacts'] ?? []) as $key => $e) {
            if (!is_array($e) || (int) ($e['at'] ?? 0) < $now - $maxDays * 86400) { continue; }
            if (!empty($e['schema']) || !empty($e['shared']) || count((array) ($e['pages'] ?? [])) >= $minPages) { $out[] = (string) $key; }
        }
        return $out;
    }

    /** The host shows a contact as its own on $page (in its own structured data: $schema). At most 5 pages are kept. */
    public function noteSiteContact(string $host, string $key, string $page, bool $schema = false, ?int $now = null): void
    {
        if ($key === '' || self::bare($host) === '') {
            return;
        }
        $at = $now ?? Clock::now();
        $this->change(self::bare($host), static function (array $h) use ($key, $page, $schema, $at): array {
            $all = array_filter((array) ($h['site_contacts'] ?? []), 'is_array');   // an older list form is dropped
            $e = (array) ($all[$key] ?? []);
            $pages = array_values(array_unique(array_merge((array) ($e['pages'] ?? []), $page !== '' ? [$page] : [])));
            $all[$key] = ['pages' => array_slice($pages, -5), 'schema' => !empty($e['schema']) || $schema, 'at' => $at]
                + (!empty($e['shared']) ? ['shared' => (int) $e['shared']] : []);
            $h['site_contacts'] = $all;
            return $h;
        });
    }

    /**
     * The host gave a contact on $page to one of the $entities distinct entities a search found it given to
     * (Attribution\SharedPhones): the host's own, confirmed at once by the search's own rows.
     */
    public function noteSharedContact(string $host, string $key, string $page, int $entities, ?int $now = null): void
    {
        if ($key === '' || self::bare($host) === '' || $entities <= 0) {
            return;
        }
        $at = $now ?? Clock::now();
        $this->change(self::bare($host), static function (array $h) use ($key, $page, $entities, $at): array {
            $all = array_filter((array) ($h['site_contacts'] ?? []), 'is_array');
            $e = (array) ($all[$key] ?? []);
            $pages = array_values(array_unique(array_merge((array) ($e['pages'] ?? []), $page !== '' ? [$page] : [])));
            $all[$key] = ['pages' => array_slice($pages, -5), 'schema' => !empty($e['schema']), 'shared' => max($entities, (int) ($e['shared'] ?? 0)), 'at' => $at];
            $h['site_contacts'] = $all;
            return $h;
        });
    }

    /**
     * The host was seen showing the contact in an entry's own block: it is not the host's own. A contact a search found
     * given to many entities (`shared`) stays: one entry's block does not undo its own rows' verdict; it ages out with
     * the others. False when it stays so.
     */
    public function forgetSiteContact(string $host, string $key): bool
    {
        $e = ((array) ($this->own()[self::bare($host)]['site_contacts'] ?? []))[$key] ?? null;
        if (!is_array($e)) {
            return true;
        }
        if (!empty($e['shared'])) {
            return false;
        }
        $this->change(self::bare($host), static function (array $h) use ($key): array {
            unset($h['site_contacts'][$key]);
            return $h;
        });
        return true;
    }

    /** @return list<string> the field kinds some search found only on the host's detail pages */
    public function detailKeys(string $host): array
    {
        $seen = (array) ($this->own()[self::bare($host)]['detail_fields_seen'] ?? []);
        return array_values(array_map('strval', array_keys(array_filter($seen, static fn($n) => (int) $n > 0))));
    }

    /**
     * The field kinds the host's detail pages are known to seldom or never give: read for the
     * kind on $minReads pages or more, filled on fewer than $minFillRate of them, and noted within
     * the last $maxAge seconds (sites change: older knowledge, or knowledge without a date, is not
     * used).
     *
     * @return list<string>
     */
    public function barrenKeys(string $host, int $minReads, float $minFillRate, int $maxAge, ?int $now = null): array
    {
        $h = (array) ($this->own()[self::bare($host)] ?? []);
        $now ??= Clock::now();
        $out = [];
        foreach ((array) ($h['detail_yield'] ?? []) as $k => $y) {
            $reads = (int) ($y[0] ?? 0);
            $at = (int) ($h['detail_yield_at'][$k] ?? 0);
            if ($at > 0 && $now - $at <= $maxAge && $reads >= max(1, $minReads) && (int) ($y[1] ?? 0) < $minFillRate * $reads) {
                $out[] = (string) $k;
            }
        }
        return $out;
    }

    /** @return list<string> the hosts some search found holding fields on their detail pages */
    public function detailHosts(): array
    {
        $out = [];
        foreach ($this->own() as $host => $h) {
            if (array_filter((array) ($h['detail_fields_seen'] ?? []), static fn($n) => (int) $n > 0) !== []) {
                $out[] = (string) $host;
            }
        }
        return $out;
    }

    /** A search found the host's listings without these field kinds (its detail pages hold them). @param list<string> $keys */
    public function noteDetailFields(string $host, array $keys): void
    {
        if ($keys === [] || self::bare($host) === '') {
            return;
        }
        $this->change(self::bare($host), static function (array $h) use ($keys): array {
            foreach (array_unique($keys) as $k) {
                $h['detail_fields_seen'][$k] = (int) ($h['detail_fields_seen'][$k] ?? 0) + 1;
            }
            return $h;
        });
    }

    /** What the host's detail pages gave per field kind: @param array<string, array{0:int, 1:int}> $byKey kind => [pages read for it, pages that filled it] */
    public function noteDetailYield(string $host, array $byKey, ?int $now = null): void
    {
        if ($byKey === [] || self::bare($host) === '') {
            return;
        }
        $now ??= Clock::now();
        $this->change(self::bare($host), static function (array $h) use ($byKey, $now): array {
            foreach ($byKey as $k => [$reads, $filled]) {
                // A yield older than DROP_TTL (or without a date) is not added to: sites change,
                // so the field is judged again on new reads alone.
                $at = (int) ($h['detail_yield_at'][$k] ?? 0);
                $y = $at > 0 && $now - $at <= Frontier::DROP_TTL ? (array) ($h['detail_yield'][$k] ?? [0, 0]) : [0, 0];
                $h['detail_yield'][$k] = [(int) ($y[0] ?? 0) + $reads, (int) ($y[1] ?? 0) + $filled];
                $h['detail_yield_at'][$k] = $now;
            }
            return $h;
        });
    }

    /** A search found these field kinds missing from the host's detail pages: one count less each (none left: not held there). @param list<string> $keys */
    public function forgetDetailFields(string $host, array $keys): void
    {
        $this->forgetCounts($host, array_fill_keys(array_unique($keys), 1));
    }

    /** @param array<string,int> $counts field kind => counts to forget */
    public function forgetCounts(string $host, array $counts): void
    {
        $keys = array_keys($counts);
        if ($keys === [] || self::bare($host) === '') {
            return;
        }
        $this->change(self::bare($host), static function (array $h) use ($counts): array {
            foreach ($counts as $k => $n) {
                if (isset($h['detail_fields_seen'][$k])) {
                    $h['detail_fields_seen'][$k] = max(0, (int) $h['detail_fields_seen'][$k] - max(1, (int) $n));
                }
            }
            return $h;
        });
    }

    /** What the host's fetched pages cost in a pass (pages read from saved copies left out). */
    public function notePages(string $host, float $credits, int $pages): void
    {
        if ($pages <= 0 || self::bare($host) === '') {
            return;
        }
        $this->changeFetch(self::bare($host), static function (array $h) use ($credits, $pages): array {
            $h['credits'] = round((float) ($h['credits'] ?? 0) + max(0.0, $credits), 2);
            $h['pages'] = (int) ($h['pages'] ?? 0) + $pages;
            return $h;
        });
    }

    /**
     * Credits per fetched page over $hosts (all known hosts when none of them is known), or null
     * when no page was ever measured.
     *
     * @param list<string> $hosts
     */
    public function creditsPerPage(array $hosts = []): ?float
    {
        $all = $this->fetchFacts();
        $known = array_intersect_key($all, array_flip(array_map([self::class, 'bare'], $hosts)));
        foreach ([$known, $all] as $set) {
            $pages = array_sum(array_map(static fn($h) => (int) ($h['pages'] ?? 0), $set));
            if ($pages > 0) {
                return array_sum(array_map(static fn($h) => (float) ($h['credits'] ?? 0), $set)) / $pages;
            }
        }
        return null;
    }

    /**
     * The host's reveal for pages of $layout: the entry of that layout only (a recipe is never
     * replayed on another layout), with a recipe verified within $maxAge and not failed since.
     * Null when there is none.
     *
     * @return array{layout: string, recipe: array<string,mixed>, keys: list<string>, verified_at: int, reads: int, filled: int}|null
     */
    public function reveal(string $host, string $layout, int $maxAge, ?int $now = null): ?array
    {
        return self::revealIn((array) ($this->own()[self::bare($host)] ?? []), $layout, $maxAge, $now ?? Clock::now());
    }

    /** reveal() over one host's entry. @param array<string,mixed> $h */
    private static function revealIn(array $h, string $layout, int $maxAge, int $now): ?array
    {
        $working = [];
        foreach ((array) ($h['reveal'] ?? []) as $l => $e) {
            $at = (int) ($e['verified_at'] ?? 0);
            if (is_array($e['recipe'] ?? null) && $at > 0 && $now - $at <= $maxAge && (int) ($e['failed_at'] ?? 0) <= $at) {
                $working[(string) $l] = ['layout' => (string) $l, 'recipe' => $e['recipe'], 'keys' => array_values(array_map('strval', (array) ($e['keys'] ?? []))),
                    'verified_at' => $at, 'reads' => (int) ($e['reads'] ?? 0), 'filled' => (int) ($e['filled'] ?? 0)];
            }
        }
        // A reveal kept under the layout's earlier key (no page to recompute it from) is read as its own.
        return $working[$layout] ?? (isset($working[PageLayout::legacy($layout)]) ? ['layout' => $layout] + $working[PageLayout::legacy($layout)] : null);
    }

    /** The host's working reveals, by layout. @return array<string, array{layout: string, recipe: array<string,mixed>, keys: list<string>, verified_at: int, reads: int, filled: int}> */
    public function reveals(string $host, int $maxAge, ?int $now = null): array
    {
        $h = (array) ($this->own()[self::bare($host)] ?? []);
        $out = [];
        foreach (array_keys((array) ($h['reveal'] ?? [])) as $l) {
            $r = self::revealIn($h, (string) $l, $maxAge, $now ?? Clock::now());
            if ($r !== null) {
                $out[(string) $l] = $r;
            }
        }
        return $out;
    }

    /** True when a reveal failed on the host within $maxAge and none worked there since. */
    public function revealFailed(string $host, int $maxAge, ?int $now = null): bool
    {
        $now ??= Clock::now();
        $failed = 0;
        $worked = 0;
        foreach ((array) ($this->own()[self::bare($host)]['reveal'] ?? []) as $e) {
            $failed = max($failed, (int) ($e['failed_at'] ?? 0));
            $worked = max($worked, is_array($e['recipe'] ?? null) ? (int) ($e['verified_at'] ?? 0) : 0);
        }
        return $failed > 0 && $now - $failed <= $maxAge && $failed >= $worked;
    }

    /** True when the reading LLM was asked for a recipe for the host's pages of $layout within $maxAge. */
    public function revealDiscovered(string $host, string $layout, int $maxAge, ?int $now = null): bool
    {
        $reveal = (array) ($this->own()[self::bare($host)]['reveal'] ?? []);
        $at = (int) ($reveal[$layout]['discovered_at'] ?? $reveal[PageLayout::legacy($layout)]['discovered_at'] ?? 0);
        return $at > 0 && ($now ?? Clock::now()) - $at <= $maxAge;
    }

    /** @return list<string> the hosts with a working reveal (verified within $maxAge, not failed since) */
    public function revealHosts(int $maxAge, ?int $now = null): array
    {
        $out = [];
        foreach ($this->own() as $host => $h) {
            foreach (array_keys((array) ($h['reveal'] ?? [])) as $l) {
                if (self::revealIn((array) $h, (string) $l, $maxAge, $now ?? Clock::now()) !== null) {
                    $out[] = (string) $host;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * A recipe filled wanted fields on the host's pages of $layout: it is kept (verified now),
     * with the field kinds it revealed, and its pages counted.
     *
     * @param array<string,mixed> $recipe
     * @param list<string> $keys
     */
    public function noteRevealWorked(string $host, string $layout, array $recipe, array $keys, int $reads, int $filled, ?int $now = null): void
    {
        $now ??= Clock::now();
        $this->changeReveal($host, $layout, static function (array $e) use ($recipe, $keys, $reads, $filled, $now): array {
            // The same recipe verified again keeps its counts (its verification date aside).
            $plain = static fn($r): ?array => is_array($r) ? array_diff_key($r, ['verified_at' => 1, 'success_rate' => 1]) : null;
            $same = $plain($e['recipe'] ?? null) == $plain($recipe);
            $e['recipe'] = $recipe;
            $e['keys'] = array_values(array_unique(array_merge($same ? (array) ($e['keys'] ?? []) : [], $keys)));
            $e['verified_at'] = $now;
            $e['reads'] = ($same ? (int) ($e['reads'] ?? 0) : 0) + $reads;
            $e['filled'] = ($same ? (int) ($e['filled'] ?? 0) : 0) + $filled;
            unset($e['failed_at']);
            return $e;
        });
    }

    /**
     * What later pages read with the layout's recipe gave: counted; a recipe read on $minReads
     * pages or more that filled fewer than $minFillRate of them is unlearned (a failure).
     *
     * @return bool true when the recipe was unlearned
     */
    public function noteRevealYield(string $host, string $layout, int $reads, int $filled, int $minReads, float $minFillRate, ?int $now = null): bool
    {
        $now ??= Clock::now();
        $dropped = false;
        $this->changeReveal($host, $layout, static function (array $e) use ($reads, $filled, $minReads, $minFillRate, $now, &$dropped): array {
            if (!is_array($e['recipe'] ?? null)) {
                return $e;
            }
            $e['reads'] = (int) ($e['reads'] ?? 0) + $reads;
            $e['filled'] = (int) ($e['filled'] ?? 0) + $filled;
            if ($e['reads'] >= max(1, $minReads) && $e['filled'] < $minFillRate * $e['reads']) {
                unset($e['recipe'], $e['keys'], $e['verified_at']);
                $e['reads'] = $e['filled'] = 0;
                $e['failed_at'] = $now;
                $dropped = true;
            }
            return $e;
        });
        return $dropped;
    }

    /** Every way to reveal the host's pages of $layout failed on its probe pages. */
    public function noteRevealFailed(string $host, string $layout, ?int $now = null): void
    {
        $now ??= Clock::now();
        $this->changeReveal($host, $layout, static function (array $e) use ($now): array {
            $e['failed_at'] = $now;
            return $e;
        });
    }

    /** The reading LLM was asked for a recipe for the host's pages of $layout. */
    public function noteRevealDiscovery(string $host, string $layout, ?int $now = null): void
    {
        $now ??= Clock::now();
        $this->changeReveal($host, $layout, static function (array $e) use ($now): array {
            $e['discovered_at'] = $now;
            return $e;
        });
    }

    /** What the host's reveal reads cost (fetched pages). */
    public function noteRevealSpend(string $host, float $credits, int $pages): void
    {
        if ($pages <= 0 || self::bare($host) === '') {
            return;
        }
        $this->changeFetch(self::bare($host), static function (array $h) use ($credits, $pages): array {
            $h['reveal_credits'] = round((float) ($h['reveal_credits'] ?? 0) + max(0.0, $credits), 2);
            $h['reveal_pages'] = (int) ($h['reveal_pages'] ?? 0) + $pages;
            return $h;
        });
    }

    /** An awaited reveal of the host's page came back as the page without the script having run: await does not work there. */
    public function noteRevealAwaitFailed(string $host, ?int $now = null): void
    {
        if (self::bare($host) === '') {
            return;
        }
        $at = $now ?? Clock::now();
        $this->changeFetch(self::bare($host), static function (array $h) use ($at): array {
            $h['reveal_await_failed_at'] = $at;
            return $h;
        });
    }

    /** True when an awaited reveal failed so on the host within $maxAge. */
    public function revealAwaitFailed(string $host, int $maxAge, ?int $now = null): bool
    {
        $at = (int) ($this->fetchFacts()[self::bare($host)]['reveal_await_failed_at'] ?? 0);
        return $at > 0 && ($now ?? Clock::now()) - $at <= $maxAge;
    }

    /** Credits per reveal read over every host that had one, or null when none was measured. */
    public function revealCreditsPerPage(): ?float
    {
        $pages = 0;
        $credits = 0.0;
        foreach ($this->fetchFacts() as $h) {
            $pages += (int) ($h['reveal_pages'] ?? 0);
            $credits += (float) ($h['reveal_credits'] ?? 0);
        }
        return $pages > 0 ? $credits / $pages : null;
    }

    /** @param callable(array):array $fn the layout's reveal entry, changed */
    private function changeReveal(string $host, string $layout, callable $fn): void
    {
        if (self::bare($host) === '') {
            return;
        }
        $this->change(self::bare($host), static function (array $h) use ($layout, $fn): array {
            $h['reveal'][$layout] = $fn((array) ($h['reveal'][$layout] ?? []));
            return $h;
        });
    }

    /**
     * The host showed placeholders in place of its values (Validators\MaskedValue): $masked of the $rows a pass read on it.
     * Counts only, the latest kept: a later search reads it last (maskingHosts()).
     */
    public function noteMaskedValues(string $host, int $masked, int $rows, ?int $now = null): void
    {
        if (self::bare($host) === '' || $rows <= 0) { return; }
        $at = $now ?? Clock::now();
        $this->change(self::bare($host), static function (array $h) use ($masked, $rows, $at): array {
            $h['masked_values'] = ['masked' => max(0, min($rows, $masked)), 'rows' => $rows, 'at' => $at];
            return $h;
        });
    }

    /** The hosts that showed placeholders in place of most of their values within $maxAge seconds. @return list<string> */
    public function maskingHosts(int $maxAge, ?int $now = null): array
    {
        $now ??= Clock::now();
        $out = [];
        foreach ($this->own() as $host => $h) {
            $m = is_array($h['masked_values'] ?? null) ? $h['masked_values'] : null;
            if ($m === null || (int) ($m['at'] ?? 0) < $now - $maxAge || (int) ($m['rows'] ?? 0) <= 0) { continue; }
            if ((int) ($m['masked'] ?? 0) / (int) $m['rows'] > \App\Lib\Harvester\Campaign\PagePipeline::MASKED_SHARE) { $out[] = (string) $host; }
        }
        sort($out);
        return $out;
    }

    /** Searches a host must have given tried rows in before it can be a weak source. */
    public const WEAK_MIN_SEARCHES = 3;
    /** Rows of the host whose own page was read, across those searches, before it can be one. */
    public const WEAK_MIN_TRIED = 20;

    /**
     * One search's outcome for the rows the host gave: $tried had their own page read for them,
     * $confirmed of those were confirmed there. Counts only: no row, value or dataset id is kept.
     */
    public function noteRelayedRows(string $host, string $dataset, int $tried, int $confirmed, ?int $now = null): void
    {
        if (self::bare($host) === '' || $dataset === '' || $tried <= 0) { return; }
        $key = substr(sha1($dataset), 0, 12);
        $at = $now ?? Clock::now();
        $this->change(self::bare($host), static function (array $h) use ($key, $tried, $confirmed, $at): array {
            $h['relayed_rows'][$key] = ['tried' => $tried, 'confirmed' => max(0, min($tried, $confirmed)), 'at' => $at];
            return $h;
        });
    }

    /**
     * The host is a weak source: within $maxAge seconds, rows it gave were tried on their own page
     * in WEAK_MIN_SEARCHES searches or more, WEAK_MIN_TRIED rows or more in all, and none was ever
     * confirmed there. NOT ACTIVE: no pass reads it yet (see the class comment).
     */
    public function weakSource(string $host, int $maxAge, ?int $now = null): bool
    {
        $now ??= Clock::now();
        $searches = 0;
        $tried = 0;
        foreach ((array) ($this->own()[self::bare($host)]['relayed_rows'] ?? []) as $e) {
            if (!is_array($e) || (int) ($e['at'] ?? 0) < $now - $maxAge) { continue; }
            if ((int) ($e['confirmed'] ?? 0) > 0) { return false; }
            $searches++;
            $tried += (int) ($e['tried'] ?? 0);
        }
        return $searches >= self::WEAK_MIN_SEARCHES && $tried >= self::WEAK_MIN_TRIED;
    }

    /**
     * What a crawl job of the host came to (Campaign\CrawlTool, from Provider\Crawl\CrawlHostTally):
     * its verdict (read, listed, refused, timeout, missing, failed, unread), the tool, the pages it
     * read and the pages by why they gave nothing (blocked, robots, not_found, timeout...), when. A
     * refused host is out of reach for the crawl, never a host with nothing on it: nothing else is
     * noted against it.
     *
     * @param array<string, int> $reasons pages by error class
     */
    public function noteCrawl(string $host, string $verdict, string $tool, int $read, array $reasons = [], ?int $now = null): void
    {
        if (self::bare($host) === '' || $verdict === '') {
            return;
        }
        $at = $now ?? Clock::now();
        $this->changeFetch(self::bare($host), static function (array $h) use ($verdict, $tool, $read, $reasons, $at): array {
            $h['crawl'] = ['verdict' => $verdict, 'tool' => $tool, 'read' => max(0, $read), 'reasons' => array_map('intval', $reasons), 'at' => $at];
            return $h;
        });
    }

    /** The host's last crawl verdict within $maxAge seconds (noteCrawl), or null. @return ?array{verdict: string, tool: string, read: int, reasons: array<string,int>, at: int} */
    public function crawl(string $host, int $maxAge, ?int $now = null): ?array
    {
        $c = $this->fetchFacts()[self::bare($host)]['crawl'] ?? null;
        if (!is_array($c) || !is_string($c['verdict'] ?? null) || ($now ?? Clock::now()) - (int) ($c['at'] ?? 0) > $maxAge) {
            return null;
        }
        return ['verdict' => $c['verdict'], 'tool' => (string) ($c['tool'] ?? ''), 'read' => (int) ($c['read'] ?? 0),
            'reasons' => array_map('intval', (array) ($c['reasons'] ?? [])), 'at' => (int) $c['at']];
    }

    /**
     * Every host's facts as a search reads them: its own store's, and (kept apart: hosted) the install's fetch facts.
     *
     * @return array<string, array<string,mixed>>
     */
    public function all(): array
    {
        if ($this->fetch === $this->rules) {
            return $this->rules->hostFacts();
        }
        $out = $this->own();
        foreach ($this->fetchFacts() as $host => $facts) {
            $out[$host] = ($out[$host] ?? []) + $facts;
        }
        return $out;
    }

    /** The facts of the own store (kept apart: none of the fetch facts). @return array<string, array<string,mixed>> */
    private function own(): array
    {
        $all = $this->rules->hostFacts();
        if ($this->fetch === $this->rules) {
            return $all;
        }
        $out = [];
        foreach ($all as $host => $facts) {
            $facts = array_diff_key($facts, array_flip(self::FETCH_FACTS));
            if (array_diff_key($facts, ['updated_at' => 1]) !== []) { $out[$host] = $facts; }
        }
        return $out;
    }

    /** The fetch facts (kept apart: those alone, with when they changed). @return array<string, array<string,mixed>> */
    private function fetchFacts(): array
    {
        $all = $this->fetch->hostFacts();
        if ($this->fetch === $this->rules) {
            return $all;
        }
        $out = [];
        foreach ($all as $host => $facts) {
            $facts = array_intersect_key($facts, array_flip([...self::FETCH_FACTS, 'updated_at']));
            if (array_diff_key($facts, ['updated_at' => 1]) !== []) { $out[$host] = $facts; }
        }
        return $out;
    }

    /** @param callable(array):array $fn the host's entry, changed */
    private function change(string $host, callable $fn): void
    {
        $this->rules->changeHostFacts($host, $fn);
    }

    /** @param callable(array):array $fn the host's fetch facts, changed */
    private function changeFetch(string $host, callable $fn): void
    {
        $this->fetch->changeHostFacts($host, $fn);
    }

    private static function bare(string $host): string
    {
        $host = strtolower(trim($host));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
