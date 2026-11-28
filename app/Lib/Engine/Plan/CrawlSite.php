<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan;

/**
 * A crawl of one site's section as a plannable action (the parked planner_crawl; docs/crawl-tool.md, "Planned crawls"): a
 * start page on the site, the address pattern of the pages that hold the rows, their role (lists_rows: each page lists many
 * rows; holds_detail: each page is one row's own) and a fallback. The planner is offered it only where the search's providers
 * can crawl (Arsenal::crawls()); the plan check makes it a crawl the pass can start (SourcePlan::toBody: the body's `crawls`),
 * and the pass starts it through the crawl tool (Campaign\CrawlTool::startPlanned) without waiting for the host to prove
 * productive, within the tool's caps and the pass's credits.
 *
 * A pattern is a path on the site as the crawl API matches it (Campaign\CrawlScope): `*` stands for the text of one path
 * segment, `**` for any depth, one with `?` is matched against the query too; a path with no `*` is a section, its pages at
 * any depth (`/members/` is `/members/**`). Never the whole site.
 */
final class CrawlSite
{
    /** The parked switch (app/Config/parked.json). */
    public const SWITCH = 'planner_crawl';

    public const LISTS_ROWS = 'lists_rows';
    public const HOLDS_DETAIL = 'holds_detail';

    /** Most patterns a planned crawl takes (the model may write a section and its paging). */
    public const MAX_PATTERNS = 3;

    /** Longest pattern taken. */
    private const MAX_LENGTH = 200;

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /**
     * The include patterns of a crawl on $site from what the model wrote ($pattern: one pattern, or a few apart by spaces or
     * commas; each a path, or an address on the site): each a path starting with "/", a path with no `*` its section at any
     * depth; at most MAX_PATTERNS. Left out: an address on another host, a pattern of the whole site (`/`, `/**`), one with a
     * space or a control character, one too long. [] when none is left.
     *
     * @return list<string>
     */
    public static function patterns(string $pattern, string $site): array
    {
        $site = SourcePlan::host($site);
        $out = [];
        foreach (preg_split('/[\s,]+/u', trim($pattern), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $p) {
            $p = (string) preg_replace('/#.*$/', '', $p);
            if (preg_match('#^(?:https?:)?//#i', $p) || ($site !== '' && preg_match('#^(?:www\.)?' . preg_quote($site, '#') . '(?=/|$)#i', $p))) {
                $full = preg_match('#^https?://#i', $p) ? $p : (str_starts_with($p, '//') ? 'https:' . $p : 'https://' . $p);
                $host = SourcePlan::host($full);
                if ($site === '' || ($host !== $site && !str_ends_with($host, '.' . $site))) { continue; }
                $p = (string) (parse_url($full, PHP_URL_PATH) ?? '');
                $q = parse_url($full, PHP_URL_QUERY);
                $p = ($p === '' ? '/' : $p) . (is_string($q) && $q !== '' ? '?' . $q : '');
            }
            if (!str_starts_with($p, '/') || strlen($p) > self::MAX_LENGTH || preg_match('/[\x00-\x1f\x7f]/', $p)) { continue; }
            if (!str_contains($p, '*')) { $p = rtrim($p, '/') . '/**'; }
            if (in_array($p, ['/**', '/**/', '/**/*'], true)) { continue; }
            $out[$p] = true;
            if (count($out) >= self::MAX_PATTERNS) { break; }
        }
        return array_keys($out);
    }

    /** A role as the plan check keeps it: holds_detail when the model said so, else lists_rows. */
    public static function role(string $role): string
    {
        return strtolower(trim($role)) === self::HOLDS_DETAIL ? self::HOLDS_DETAIL : self::LISTS_ROWS;
    }

    /**
     * The crawls a run of the plan starts (ofBody) with the switch on; off, none, whatever the plan holds (switching it off stops
     * a plan's crawls, and the plan card no longer lists them).
     *
     * @param array<string, mixed> $body
     * @return list<array{url: string, include: list<string>, role: string, pages: int, why: string}>
     */
    public static function planned(array $body): array
    {
        return self::on() ? self::ofBody($body) : [];
    }

    /**
     * The crawls a plan body asks for (its `crawls`, SourcePlan::toBody), as the pass starts them: each with its start page,
     * its patterns, its role, the pages the plan sized it at (0: not said) and why; an entry with no start page or no
     * pattern is left out.
     *
     * @param array<string, mixed> $body
     * @return list<array{url: string, include: list<string>, role: string, pages: int, why: string}>
     */
    public static function ofBody(array $body): array
    {
        $out = [];
        foreach ((array) ($body['crawls'] ?? []) as $c) {
            if (!is_array($c) || !is_string($c['url'] ?? null) || !preg_match('#^https?://[^/\s]+#i', $c['url'])) { continue; }
            $include = array_values(array_filter(array_map('strval', (array) ($c['include'] ?? [])), static fn(string $p): bool => str_starts_with($p, '/')));
            if ($include === []) { continue; }
            $out[] = ['url' => $c['url'], 'include' => array_slice($include, 0, self::MAX_PATTERNS), 'role' => self::role((string) ($c['role'] ?? '')),
                'pages' => max(0, (int) ($c['pages'] ?? 0)), 'why' => is_scalar($c['why'] ?? null) ? (string) $c['why'] : ''];
        }
        return $out;
    }
}
