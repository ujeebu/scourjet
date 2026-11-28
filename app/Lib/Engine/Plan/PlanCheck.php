<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan;

/**
 * The code check of a source plan (source-selection 6.1: tools in the install's arsenal, hosts that are not blocked,
 * a size the budget covers). What can be fixed is fixed and said in a note on the plan card; what cannot sends the
 * answer back to the model once (`retry`), then to v1's planner.
 *
 * - A tool the arsenal lacks is dropped; a site's own search the guides do not describe falls back to a web search on
 *   the site (or its listing page when the model gave one).
 * - A blocked or login-walled host is dropped.
 * - "Named" holds only for a site or address the request's own words name (the person's input is pinned, never a guess).
 * - A plan with no plain web search gets one: simple tools are never left out.
 * - A crawl of a site's section (the parked planner_crawl) needs its start page on the site and a pattern, runs only where the
 *   providers can crawl, never on a host blocked, login-walled or whose pages the read facts avoid, within the crawl tool's
 *   caps and the pass's credits; at most the tool's max_jobs a plan (crawl()).
 * - A data API's records (the parked data_apis) only from an API the arsenal lists for the search, its filters checked against its
 *   description (Engine\DataApi\Filters: an unknown filter or a value that is none left out, saying why), one with none of the
 *   filters the API needs left out; at most data_api.max_actions a plan, ranked first after the person's own sources.
 * - Duplicates go; the plan is cut to its most actions.
 * - An action on an address a quick first answer from a model with web search cites (the parked scout_answer) is marked
 *   cited: the address exists, it is no guess of the planner's.
 */
final class PlanCheck
{
    /** @var list<string> */
    private array $notes = [];
    private bool $retry = false;

    /**
     * @param ?\App\Lib\Engine\Access\ReadFacts $reads what earlier searches measured of reading hosts' pages (the parked
     *        read_failure_feedback): a listing or a site's own search whose page type is avoided there is reached another way
     *        (a web search on the site), never dropped; null: off
     * @param int $passCredits the credits of one pass (the search's budget): a planned crawl (planner_crawl) is sized within its
     *        share of them; 0: not known, the crawl tool's max_pages
     * @param array<string, true> $cited the addresses a quick first answer from a model with web search cites, by
     *        Scout\ScoutAnswer::pageKey (the parked scout_answer): they exist, so an action on one is marked cited, a verified
     *        address and no guess; none: off
     */
    public function __construct(private readonly Arsenal $arsenal, private readonly int $maxActions, private readonly ?\App\Lib\Engine\Access\ReadFacts $reads = null,
        private readonly int $passCredits = 0, private readonly array $cited = []) {}

    /**
     * @param string $request the person's own words: the request and what they typed in Setup
     * @param ?Playbook\Playbook $book the playbook parts the plan combines (the parked playbook_parts): a tool a part gives the
     *        verification role goes after the discovery sources, never dropped; null: off
     * @param string $language the search's own language (its actions with no language of their own are in it): with the parked
     *        multi_country_reading, a search on a site of one country in another language than its country's is noted, a
     *        preference, never a fix nor a retry
     */
    public function check(SourcePlan $plan, string $request, ?Playbook\Playbook $book = null, string $language = ''): SourcePlan
    {
        $this->notes = [];
        $this->retry = false;
        $types = $this->arsenal->searchTypes();
        $words = mb_strtolower($request);
        $out = [];
        $seen = [];
        $dropped = 0;
        $siteLanguage = \App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Entity\CountryGroups::SWITCH);
        $noted = [];
        $crawls = 0;
        $crawlAt = [];   // site => its crawl's place in $out
        $apis = 0;
        foreach ($plan->actions as $a) {
            $a = $this->fixed($a, $types, $plan->oneRow);
            if ($a === null) { $dropped++; continue; }
            if ($a['tool'] === SourcePlan::CRAWL_SITE) {
                // One crawl a site a pass (the crawl tool's rule): a second one's patterns join the first's.
                if (isset($crawlAt[$a['site']])) {
                    $k = $crawlAt[$a['site']];
                    $out[$k]['include'] = array_slice(array_values(array_unique([...$out[$k]['include'], ...$a['include']])), 0, CrawlSite::MAX_PATTERNS);
                    continue;
                }
                // A pass runs at most the crawl tool's max_jobs crawls (the API runs two jobs an account): the first ones kept.
                if (++$crawls > ($max = (int) $this->arsenal->crawlSettings()['max_jobs'])) {
                    $this->notes[] = 'Left out crawling ' . $a['site'] . ': at most ' . $max . ' crawls a pass';
                    $dropped++;
                    continue;
                }
                $crawlAt[$a['site']] = count($out);
            }
            $a['pinned'] = $a['named'] && $this->namedIn($a, $words);
            // An address the first answer cites exists (it read it): a verified address, not a guessed one (scout_answer).
            if ($this->cited !== [] && $a['url'] !== '' && isset($this->cited[\App\Lib\Engine\Scout\ScoutAnswer::pageKey($a['url'])])) { $a['cited'] = true; }
            $key = $a['tool'] . '|' . $a['site'] . '|' . mb_strtolower($a['query']) . '|' . $a['url'] . '|' . $a['language'] . '|' . mb_strtolower($a['place']);
            if (isset($seen[$key])) { continue; }
            $seen[$key] = true;
            // At most data_api.max_actions data API actions a plan (data_apis), the first ones kept.
            if ($a['tool'] === SourcePlan::DATA_API && ++$apis > ($maxApis = max(1, (int) \App\Lib\Engine\Thresholds::get('data_api.max_actions')))) {
                $this->notes[] = 'Left out ' . $a['query'] . ': at most ' . $maxApis . ' data API actions a plan';
                continue;
            }
            $out[] = $a;
            // A site of one country searched in another language than its country's: its pages are written in theirs (a preference).
            if ($siteLanguage && ($m = SiteLanguage::mismatch($a, $language)) !== null && !isset($noted[$m['site']])) {
                $noted[$m['site']] = true;
                $this->notes[] = $m['site'] . ' serves ' . $m['country'] . ': its search words are in ' . $m['used'] . ', its pages in '
                    . implode(', ', $m['languages']) . ' (words in its language would find more)';
            }
        }
        if ($plan->actions === [] || $out === [] || $dropped * 2 > count($plan->actions)) {
            $this->retry = true;
        }
        // (Only when a web search is there: a self-hosted install may have no search provider.)
        if ($out !== [] && in_array('search', $types, true) && array_filter($out, static fn(array $a): bool => $a['tool'] === 'web_search') === []) {
            $subject = trim($plan->oneRow);
            // The first search's words (a data API action's are its filters' label, no search words).
            $words = array_values(array_filter($out, static fn(array $a): bool => $a['tool'] !== SourcePlan::DATA_API));
            $first = ($words[0]['query'] ?? '') !== '' ? $words[0]['query'] : $subject;
            if ($first !== '') {
                $out[] = ['tool' => 'web_search', 'query' => $first, 'site' => '', 'url' => '', 'language' => '', 'place' => '', 'role' => '',
                    'fallback' => '', 'named' => false, 'pinned' => false, 'why' => 'a plain web search: simple tools are never left out'];
                $this->notes[] = 'Added a plain web search';
            }
        }
        // The person's named sources first, then the model's order; a tool the playbook gives the verification role (it confirms
        // rows, it does not find them for this kind of request) after the discovery sources.
        $late = [];
        if ($book !== null) {
            foreach ($out as $a) {
                if (!$a['pinned'] && $book->role($a['tool']) === 'verification') { $late[$a['tool']] = $book->verificationPart($a['tool']); }
            }
            foreach ($late as $tool => $part) {
                $this->notes[] = str_replace('_', ' ', $tool) . ' after the discovery sources: for this kind of request it confirms rows, it does not find them (playbook ' . $part . ')';
            }
        }
        // A data API's records (data_apis) come first after the person's own: structured, free and checked as any row.
        usort($out, static function (array $x, array $y) use ($late): int {
            return [(int) $y['pinned'], $x['tool'] === SourcePlan::DATA_API ? 0 : 1, isset($late[$x['tool']]) ? 1 : 0]
                <=> [(int) $x['pinned'], $y['tool'] === SourcePlan::DATA_API ? 0 : 1, isset($late[$y['tool']]) ? 1 : 0];
        });
        if (count($out) > $this->maxActions) {
            $this->notes[] = 'Kept the first ' . $this->maxActions . ' of ' . count($out) . ' planned actions';
            $out = array_slice($out, 0, $this->maxActions);
        }
        return $plan->with($out, [...$plan->notes, ...$this->notes]);
    }

    /** True when the answer should go back to the model once more. */
    public function retry(): bool
    {
        return $this->retry;
    }

    /** @return list<string> what the check changed, in plain words */
    public function notes(): array
    {
        return $this->notes;
    }

    /** @param list<string> $types @return ?array<string, mixed> */
    private function fixed(array $a, array $types, string $oneRow = ''): ?array
    {
        $tool = $a['tool'];
        // A crawl of a site's section (the parked planner_crawl); off, it is an unknown tool as before.
        if ($tool === SourcePlan::CRAWL_SITE && CrawlSite::on()) { return $this->crawl($a); }
        // A data API's records (the parked data_apis); off, it is an unknown tool as before.
        if ($tool === SourcePlan::DATA_API && \App\Lib\Engine\DataApi\DataApis::on()) { return $this->dataApi($a); }
        if (isset(SourcePlan::SEARCH_TOOLS[$tool])) {
            if (!in_array(SourcePlan::SEARCH_TOOLS[$tool], $types, true) || $a['query'] === '') {
                $this->notes[] = 'Left out ' . str_replace('_', ' ', $tool) . ($a['query'] !== '' ? ' "' . $a['query'] . '"' : '') . ': '
                    . ($a['query'] !== '' ? $this->arsenal->whyNot($tool) : 'not available');
                return null;
            }
            return $a;
        }
        $site = $a['site'] !== '' ? $a['site'] : SourcePlan::host($a['url']);
        $a['site'] = $site;
        if ($site === '' && $tool !== SourcePlan::READ_LISTING) { return null; }
        if (($site !== '' && $this->arsenal->offLimits($site)) || ($a['url'] !== '' && $this->arsenal->offLimits($a['url']))) {
            $this->notes[] = 'Left out ' . $site . ': blocked or behind a login';
            return null;
        }
        if ($this->reads !== null && $site !== '') {
            // A page type whose reads kept failing there is reached another way: a web search on the site finds its pages.
            $type = $tool === SourcePlan::SITE_SEARCH ? \App\Lib\Engine\Access\PageType::SITE_SEARCH
                : ($tool === SourcePlan::READ_LISTING ? \App\Lib\Engine\Access\PageType::ofUrl($a['url'] !== '' ? $a['url'] : 'https://' . $site . '/') : null);
            if ($type !== null && $this->reads->verdict($site, $type) === \App\Lib\Engine\Access\ReadFacts::AVOID && ($a['query'] !== '' || trim($oneRow) !== '')) {
                $tool = SourcePlan::SITE_WEB_SEARCH;
                $a['query'] = $a['query'] !== '' ? $a['query'] : trim($oneRow);
                $a['url'] = '';
                $this->notes[] = $site . "'s " . substr(\App\Lib\Engine\Access\PageType::label($type), 4) . ' failed to read in earlier searches: searched on the web instead';
            }
        }
        if ($tool === SourcePlan::SITE_SEARCH && $this->arsenal->siteSearch($site) === null) {
            $tool = self::validUrl($a['url'], $site) ? SourcePlan::READ_LISTING : SourcePlan::SITE_WEB_SEARCH;
            $this->notes[] = ($this->arsenal->hasSiteSearches() ? $site . ' has no search ScourJet can use: '
                : $site . "'s own search is not available (" . $this->arsenal->whyNot(SourcePlan::SITE_SEARCH) . '): ')
                . ($tool === SourcePlan::READ_LISTING ? 'its listing page is read instead' : 'searched on the web instead');
        }
        if ($tool === SourcePlan::READ_LISTING && !self::validUrl($a['url'], $site)) {
            if ($site === '' || $a['query'] === '') { return null; }
            $tool = SourcePlan::SITE_WEB_SEARCH;
        }
        if (in_array($tool, [SourcePlan::SITE_SEARCH, SourcePlan::SITE_WEB_SEARCH], true) && $a['query'] === '') { return null; }
        if (!in_array($tool, [SourcePlan::SITE_SEARCH, SourcePlan::SITE_WEB_SEARCH, SourcePlan::READ_LISTING], true)) {
            $this->notes[] = 'Left out a step with an unknown tool (' . $tool . ')';
            return null;
        }
        // A tool this install's providers do not serve (self-hosted: a web search with no search provider, a page read with
        // no page provider) is left out, saying why.
        if ($tool === SourcePlan::SITE_WEB_SEARCH && !in_array('search', $types, true)) {
            $this->notes[] = 'Left out searching ' . $site . ' on the web: ' . $this->arsenal->whyNot($tool);
            return null;
        }
        if ($tool === SourcePlan::READ_LISTING && !$this->arsenal->readsPages()) {
            $this->notes[] = 'Left out reading ' . ($site !== '' ? $site : $a['url']) . ': ' . $this->arsenal->whyNot($tool);
            return null;
        }
        $a['tool'] = $tool;
        return $a;
    }

    /**
     * A planned crawl (CrawlSite, the parked planner_crawl) as the pass can start it, or null with the reason in a note: its
     * start page on the site, its patterns (a path with no `*` its section), its role. Left out where this search's providers
     * cannot crawl, with no start page on the site or no pattern, on a host blocked or behind a login, or whose start page's or
     * rows' pages the read facts avoid, and where the pass's credits leave its share less than a page. Its pages a pass are
     * the crawl tool's max_pages, at most what its share of the pass's credits buys (the lower of max_credits and max_share).
     *
     * @return ?array<string, mixed>
     */
    private function crawl(array $a): ?array
    {
        $site = $a['site'] !== '' ? $a['site'] : SourcePlan::host($a['url']);
        $label = $site !== '' ? $site : 'a site';
        if (!$this->arsenal->crawls()) {
            $this->notes[] = 'Left out crawling ' . $label . ': ' . $this->arsenal->whyNot(SourcePlan::CRAWL_SITE);
            return null;
        }
        if ($site === '' || !self::validUrl($a['url'], $site)) {
            $this->notes[] = 'Left out crawling ' . $label . ': a crawl needs its start page on the site';
            return null;
        }
        if ($this->arsenal->offLimits($site) || $this->arsenal->offLimits($a['url'])) {
            $this->notes[] = 'Left out crawling ' . $site . ': blocked or behind a login';
            return null;
        }
        $include = CrawlSite::patterns((string) ($a['pattern'] ?? ''), $site);
        if ($include === []) {
            $this->notes[] = 'Left out crawling ' . $site . ': a crawl needs the address pattern of the pages that hold the rows';
            return null;
        }
        $role = CrawlSite::role($a['role']);
        if ($this->reads !== null) {
            $types = array_unique([\App\Lib\Engine\Access\PageType::ofUrl($a['url']),
                $role === CrawlSite::HOLDS_DETAIL ? \App\Lib\Engine\Access\PageType::DETAIL : \App\Lib\Engine\Access\PageType::LISTING]);
            foreach ($types as $type) {
                if ($this->reads->verdict($site, $type) === \App\Lib\Engine\Access\ReadFacts::AVOID) {
                    $this->notes[] = 'Left out crawling ' . $site . ': ' . \App\Lib\Engine\Access\PageType::label($type) . ' failed to read in earlier searches';
                    return null;
                }
            }
        }
        $s = $this->arsenal->crawlSettings();
        $pages = (int) $s['max_pages'];
        if ($this->passCredits > 0) {
            $share = (int) floor(min((float) $s['max_credits'], $this->passCredits * (float) $s['max_share']));
            $pages = min($pages, (int) floor($share / max(1e-9, (float) $s['page_credits'])));
            if ($pages < 1) {
                $this->notes[] = 'Left out crawling ' . $site . ': its share of the pass\'s ' . $this->passCredits . ' credits (' . $share
                    . ') is less than a page (' . (0 + $s['page_credits']) . ' credits)';
                return null;
            }
        }
        return ['site' => $site, 'include' => $include, 'role' => $role, 'pages' => $pages] + $a;
    }

    /**
     * A data API action (the parked data_apis) as the pass can read it, or null with the reason in a note: an API the arsenal lists
     * for the search, its filters checked against its description (each one left out said), at least one of those the API needs.
     * Its words are its filters' label (the action's key, the pass's action and the plan card's line).
     *
     * @return ?array<string, mixed>
     */
    private function dataApi(array $a): ?array
    {
        $id = (string) ($a['api'] ?? '');
        $api = $this->arsenal->dataApi($id);
        if ($api === null) {
            // One whose own terms this search's use of the data does not fit (data_api_terms) says so.
            foreach ($this->arsenal->dataApisLeftOut() as $o) {
                if ($o['api']->id() === strtolower(trim($id))) {
                    $this->notes[] = 'Left out ' . $o['api']->name() . ' for its terms: ' . $o['why'];
                    return null;
                }
            }
            // One the edition does not offer (turned off in Settings > Data sources, its key not set; hosted: not on the list) says so.
            $off = $id !== '' ? $this->arsenal->dataApiOff($id) : null;
            if ($off !== null) {
                $this->notes[] = 'Left out ' . (\App\Lib\Engine\DataApi\DataApis::installed()->get($id)?->name() ?? $id) . ': ' . $off;
                return null;
            }
            $this->notes[] = 'Left out the data API ' . ($id !== '' ? $id : '(none named)') . ': '
                . ($this->arsenal->dataApis() === [] ? 'no data API fits this search' : 'not one listed for this search');
            return null;
        }
        [$filters, $notes] = \App\Lib\Engine\DataApi\Filters::check($api, is_array($a['filters'] ?? null) ? $a['filters'] : []);
        array_push($this->notes, ...$notes);
        if ($filters === [] || !\App\Lib\Engine\DataApi\Filters::enough($api, $filters)) {
            $this->notes[] = 'Left out ' . $api->name() . ': a request to it needs one of its filters ' . implode(', ', $api->needsOneOf());
            return null;
        }
        return ['tool' => SourcePlan::DATA_API, 'api' => $api->id(), 'filters' => $filters, 'query' => \App\Lib\Engine\DataApi\Filters::label($api, $filters),
            'site' => '', 'url' => '', 'role' => '', 'fallback' => ''] + $a;
    }

    /**
     * True when the request's own words name the action's source: its site, or its address, as a whole host (a host inside
     * another, "x.test" in "box.test", is none). Hosts and addresses only: a kind of search named in words is the model's
     * reading, never pinned (no words of one language in code).
     */
    private function namedIn(array $a, string $words): bool
    {
        if ($a['url'] !== '' && str_contains($words, mb_strtolower($a['url']))) { return true; }
        return $a['site'] !== '' && preg_match('/(?<![\p{L}\p{N}.-])(?:www\.)?' . preg_quote($a['site'], '/') . '(?![\p{L}\p{N}-])/u', $words) === 1;
    }

    private static function validUrl(string $url, string $site): bool
    {
        if (!preg_match('#^https?://#i', $url)) { return false; }
        $host = SourcePlan::host($url);
        return $host !== '' && ($site === '' || $host === $site || str_ends_with($host, '.' . $site));
    }
}
