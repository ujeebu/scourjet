<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Harvester\Campaign\CrawlTool;
use App\Lib\Harvester\Frontier\Cursor;

/**
 * The family an action belongs to (spec 6.4: the action model learns per family, and leaves a family that stops
 * paying): a search of one type in one language, a site's own search, one host's pages, a lead's follow-up, an
 * answer engine. Keyed by the tool and its target only (R10): no family names a use case.
 */
final class Family
{
    public const SEARCH = 'search';
    public const ROWS_SEARCH = 'rows_search';
    public const SITE = 'site';
    public const PAGE = 'page';
    public const LEAD = 'lead';
    public const ANSWER = 'answer';
    /** A crawl job on a host and the pages it handed on (CrawlAction, the parked v2_crawl): `crawl:<host>`, `crawl:sitemap:<host>`. */
    public const CRAWL = 'crawl';
    /** The pages a quick first answer's rows cite on one host (Engine\Scout\ScoutReads, the parked scout_answer): `scout:<host>`. */
    public const SCOUT = 'scout';
    /** A data API's records (Engine\DataApi\DataApiTool, the parked data_apis): `api:<id>`, all its actions one family. */
    public const DATA_API = 'api';

    /**
     * @param string $tool the kind of tool, across targets: `search:<type>` (any language), `site`, `page`, `lead`,
     *        `answer:<engine>`; the cold start tries each kind of tool before each family
     */
    private function __construct(
        public readonly string $key,
        public readonly string $type,
        public readonly string $label,
        public readonly string $tool,
    ) {}

    public static function of(Cursor $c): self
    {
        // A data API's records (only made with data_apis on): its actions are one family, whatever their filters.
        if (\App\Lib\Engine\DataApi\DataApiTool::isApi($c)) {
            $id = strtolower((string) $c->params[\App\Lib\Engine\DataApi\DataApiTool::PARAM]);
            return new self(self::DATA_API . ':' . $id, self::DATA_API, $id . "'s records", 'data_api');
        }
        // A crawl job and its pages are an action family of their own once crawl is a v2 action (the parked v2_crawl); off, they
        // are their host's pages as before.
        if (CrawlTool::isCrawl($c) && CrawlAction::on()) {
            $tool = (string) $c->params['crawl'];
            $host = self::bare(CrawlTool::isRoot($c) ? Cursor::hostOf((string) ($c->params['crawl_request']['urls'][0] ?? '')) : ($c->host !== '' ? $c->host : Cursor::hostOf($c->value)));
            return new self($tool . ':' . $host, self::CRAWL, $tool === CrawlTool::SITEMAP ? $host . "'s sitemap pages" : $host . "'s crawled pages", $tool);
        }
        // A first answer's cited page (only made with scout_answer on): its host's cited pages are a family of their own.
        if (\App\Lib\Engine\Scout\ScoutReads::isScout($c)) {
            $host = self::bare($c->host !== '' ? $c->host : Cursor::hostOf($c->value));
            return new self(self::SCOUT . ':' . $host, self::SCOUT, $host . "'s pages the first answer cites", self::SCOUT);
        }
        if ($c->isLeadFollowUp()) {
            return new self(self::LEAD, self::LEAD, "leads' own pages", self::LEAD);
        }
        if (is_string($c->params['answer_engine'] ?? null) && $c->params['answer_engine'] !== '') {
            $engine = strtolower($c->params['answer_engine']);
            return new self('answer:' . $engine, self::ANSWER, $engine . ' answers', 'answer:' . $engine);
        }
        if ($c->isQuery()) {
            $type = self::searchType($c);
            $lang = is_string($c->params['lang'] ?? null) ? strtolower(trim($c->params['lang'])) : '';
            $rows = $c->kind === Cursor::MAPS_QUERY || $c->kind === Cursor::JOBS_QUERY;
            return new self('search:' . $type . ($lang !== '' ? ':' . $lang : ''), $rows ? self::ROWS_SEARCH : self::SEARCH,
                $type . ' searches' . ($lang !== '' ? ' in ' . $lang : ''), 'search:' . $type);
        }
        $host = self::bare($c->host !== '' ? $c->host : Cursor::hostOf($c->value));
        if ($c->kind === Cursor::SITE_SEARCH) {
            return new self('site:' . $host, self::SITE, $host . "'s own search", self::SITE);
        }
        return new self('page:' . $host, self::PAGE, $host . "'s pages", self::PAGE);
    }

    /**
     * The bare host a crawl cursor reads (its job's first address for the job itself, its own host for a page it handed on);
     * '' for any other cursor. A crawl reads its host's pages: a host whose pages are left is crawled no more.
     */
    public static function crawlHost(Cursor $c): string
    {
        if (!CrawlTool::isCrawl($c)) { return ''; }
        return self::bare(CrawlTool::isRoot($c) ? Cursor::hostOf((string) ($c->params['crawl_request']['urls'][0] ?? ''))
            : ($c->host !== '' ? $c->host : Cursor::hostOf($c->value)));
    }

    /** The search type of a query cursor: its own, else what its kind says, else a web search. */
    public static function searchType(Cursor $c): string
    {
        $t = is_string($c->params['search_type'] ?? null) ? strtolower(trim($c->params['search_type'])) : '';
        if ($t !== '') {
            return $t;
        }
        return match ($c->kind) {
            Cursor::MAPS_QUERY => 'maps',
            Cursor::JOBS_QUERY => 'jobs',
            default => 'search',
        };
    }

    /** A family's type from its key (of()'s keys). */
    public static function typeOfKey(string $key): string
    {
        return match (true) {
            $key === self::LEAD => self::LEAD,
            str_starts_with($key, 'crawl:') => self::CRAWL,
            str_starts_with($key, self::SCOUT . ':') => self::SCOUT,
            str_starts_with($key, self::DATA_API . ':') => self::DATA_API,
            str_starts_with($key, 'search:maps') || str_starts_with($key, 'search:jobs') => self::ROWS_SEARCH,
            str_starts_with($key, 'search:') => self::SEARCH,
            str_starts_with($key, 'site:') => self::SITE,
            str_starts_with($key, 'answer:') => self::ANSWER,
            default => self::PAGE,
        };
    }

    /** A host without its www. */
    public static function bare(string $host): string
    {
        $h = strtolower(trim($host));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
