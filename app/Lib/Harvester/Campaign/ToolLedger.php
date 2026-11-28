<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Clock;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};

/**
 * A pass's own accounting by tool: every step of the pass is the step of one tool, the tool of the
 * root its cursor came from (a web search of a type, a site's own search, an answer engine, a page
 * the plan named), and what the step cost (credits, AI dollars, seconds) and gave (entities new
 * or merged, pages read) is that tool's. Rows are told to their tool at the pass end by the pages
 * and searches they came from (sawPage, toolOfRow): what each tool's rows came to (kept or cut)
 * is counted then (Knowledge\ToolOutcomes), from the dataset's own rows.
 *
 * Accounting only: it reads nothing, decides nothing and changes no step. It is on in every pass,
 * so the tool knowledge base learns from every search, with the tool policy on or off; the policy
 * (Discovery\ToolPolicy) reads it within the pass to pause a tool that gives nothing.
 *
 * Tool ids: serp:<search type> (a search of the plan or the evaluator, and the listings and leads
 * its results led to), site_search:<domain>, answer:<engine> (and the lead searches it named),
 * crawl and crawl:sitemap (a crawl job's pages, a sitemap listing's addresses: Campaign\CrawlTool),
 * seed_url (a page the plan named), lead_search (a lead's search whose root is gone), fill (what the
 * pass spent outside its steps: gap fill, detail backlogs).
 */
final class ToolLedger
{
    /** Most pages and searches kept for telling rows to their tool. */
    private const MAX_KEYS = 20000;

    /** @var array<string, array{calls:int, pages:int, entities:int, merged:int, credits:float, ai_usd:float, seconds:float}> */
    private array $tools = [];
    /** @var array<string, string> page url => tool */
    private array $pages = [];
    /** @var array<string, string> "<source>|<query>" => tool, for rows a search answered as rows (maps, jobs) */
    private array $searches = [];
    /** @var \Closure():float|null the pass's AI dollars so far */
    private ?\Closure $aiUsd;
    private float $startedAt;
    private float $startAi;

    /**
     * @param ?callable():float $aiUsd the pass's AI spend so far (LlmMeter::usdSpent)
     * @param ?string $kind the kind of row the pass collects (Knowledge\ToolCatalog::kindOf)
     * @param string $ownType the search's own search type (serp_search_type): a query that sets none searches it
     */
    public function __construct(?callable $aiUsd = null, public readonly ?string $kind = null, private readonly string $ownType = 'search')
    {
        $this->aiUsd = $aiUsd !== null ? \Closure::fromCallable($aiUsd) : null;
        $this->startedAt = Clock::micro();
        $this->startAi = $this->ai();
    }

    /** The tool a cursor's step is a step of: its root's. */
    public function toolOf(Cursor $c, ?Frontier $frontier = null): string
    {
        $root = $c;
        for ($i = 0; $i < 32 && $root->parent !== null && $frontier !== null; $i++) {
            $up = $frontier->get($root->parent);
            if ($up === null) { break; }
            $root = $up;
        }
        return self::rootTool($root, $this->ownType);
    }

    /** The tool of a root cursor (or of a cursor whose root is unknown). */
    public static function rootTool(Cursor $root, string $ownType = 'search'): string
    {
        // A data API's records (Engine\DataApi, parked data_apis): data_api:<id>.
        if (\App\Lib\Engine\DataApi\DataApiTool::isApi($root)) {
            return 'data_api:' . strtolower((string) $root->params[\App\Lib\Engine\DataApi\DataApiTool::PARAM]);
        }
        // A crawl job (Campaign\CrawlTool, parked crawl_tool): crawl, or crawl:sitemap for a sitemap listing.
        if (is_string($root->params['crawl'] ?? null) && $root->params['crawl'] !== '') {
            return $root->params['crawl'];
        }
        if ($root->kind === Cursor::SITE_SEARCH) {
            return 'site_search:' . self::bare((string) ($root->params['site'] ?? $root->host));
        }
        if (is_string($root->params['answer_engine'] ?? null) && $root->params['answer_engine'] !== '') {
            // Google's AI mode is a search type of the SERP API; the other engines are endpoints of their own.
            $engine = strtolower($root->params['answer_engine']);
            return $engine === 'ai' ? 'serp:ai' : 'answer:' . $engine;
        }
        if ($root->isQuery()) {
            if ($root->isLeadFollowUp() && $root->parent !== null) { return 'lead_search'; }
            $type = is_string($root->params['search_type'] ?? null) && $root->params['search_type'] !== '' ? $root->params['search_type'] : $ownType;
            return 'serp:' . strtolower(trim($type) ?: 'search');
        }
        if ($root->isLeadFollowUp()) { return 'lead_page'; }
        return $root->kind === Cursor::LISTING ? 'listing' : 'seed_url';
    }

    /** @return array{0: float, 1: float} the clock and the AI spend when a step starts */
    public function begin(): array
    {
        return [Clock::micro(), $this->ai()];
    }

    /**
     * A step of $tool ended: what it cost from $before (begin()) and what it gave. A step of the
     * root cursor itself is a call of the tool (a search, a site search's page, an answer, a
     * planned page); the pages read under it by the cursors it led to are its pages.
     *
     * @param array{0: float, 1: float} $before
     */
    public function stepped(string $tool, Cursor $c, array $before, float $credits, int $new, int $merged, int $pages): void
    {
        $t = &$this->tools[$tool];
        $t ??= ['calls' => 0, 'pages' => 0, 'entities' => 0, 'merged' => 0, 'credits' => 0.0, 'ai_usd' => 0.0, 'seconds' => 0.0];
        if ($c->parent === null) { $t['calls']++; } else { $t['pages'] += max(0, $pages); }
        $t['entities'] += max(0, $new);
        $t['merged'] += max(0, $merged);
        $t['credits'] += max(0.0, $credits);
        $t['ai_usd'] += max(0.0, $this->ai() - $before[1]);
        $t['seconds'] += max(0.0, Clock::micro() - $before[0]);
        unset($t);
    }

    /** A page (or a search's rows) a step of $tool handed to the pipeline: its rows are that tool's. @param array<string,mixed> $meta */
    public function sawPage(string $tool, array $meta): void
    {
        $source = (string) ($meta['source'] ?? '');
        if (in_array($source, ['maps', 'jobs', 'data_api'], true)) {
            if (count($this->searches) < self::MAX_KEYS) { $this->searches[$source . '|' . (string) ($meta['query'] ?? '')] ??= $tool; }
            return;
        }
        $url = (string) ($meta['url'] ?? '');
        if ($url !== '' && count($this->pages) < self::MAX_KEYS) { $this->pages[$url] ??= $tool; }
    }

    /** The tool a stored row came from, by its source (DatasetRow::source); null when the pass did not see it. @param array<string,mixed> $source */
    public function toolOfRow(array $source): ?string
    {
        return self::rowTool($this->summary(), $source);
    }

    /** As toolOfRow, from a summary (summary()). @param array<string,mixed> $summary @param array<string,mixed> $source */
    public static function rowTool(array $summary, array $source): ?string
    {
        $kind = (string) ($source['source'] ?? '');
        if (in_array($kind, ['maps', 'jobs', 'data_api'], true)) {
            return isset($summary['searches'][$kind . '|' . (string) ($source['query'] ?? '')]) ? (string) $summary['searches'][$kind . '|' . (string) ($source['query'] ?? '')] : null;
        }
        $url = (string) ($source['url'] ?? '');
        return $url !== '' && isset($summary['pages'][$url]) ? (string) $summary['pages'][$url] : null;
    }

    /** What the pass's tools did so far, the step totals by tool. @return array<string, array{calls:int, pages:int, entities:int, merged:int, credits:float, ai_usd:float, seconds:float}> */
    public function tools(): array
    {
        return $this->tools;
    }

    /** One tool's totals so far (zeros when it ran no step). @return array{calls:int, pages:int, entities:int, merged:int, credits:float, ai_usd:float, seconds:float} */
    public function totals(string $tool): array
    {
        return $this->tools[$tool] ?? ['calls' => 0, 'pages' => 0, 'entities' => 0, 'merged' => 0, 'credits' => 0.0, 'ai_usd' => 0.0, 'seconds' => 0.0];
    }

    /**
     * The pass's accounting: each tool's totals, what the pass spent outside its steps as `fill`
     * (its whole credits and AI spend less the steps'), and the pages and searches its rows came from.
     *
     * @return array{kind: ?string, tools: array<string, array<string, int|float>>, pages: array<string,string>, searches: array<string,string>, seconds: float}
     */
    public function summary(?float $passCredits = null): array
    {
        $tools = $this->tools;
        if ($passCredits !== null) {
            $credits = $passCredits - array_sum(array_column($tools, 'credits'));
            $ai = ($this->ai() - $this->startAi) - array_sum(array_column($tools, 'ai_usd'));
            if ($credits > 0.0001 || $ai > 0.000001) {
                $tools['fill'] = ['calls' => 0, 'pages' => 0, 'entities' => 0, 'merged' => 0, 'credits' => round(max(0.0, $credits), 4), 'ai_usd' => round(max(0.0, $ai), 6), 'seconds' => 0.0];
            }
        }
        foreach ($tools as &$t) {
            $t['credits'] = round((float) $t['credits'], 4);
            $t['ai_usd'] = round((float) $t['ai_usd'], 6);
            $t['seconds'] = round((float) $t['seconds'], 2);
        }
        unset($t);
        return ['kind' => $this->kind, 'tools' => $tools, 'pages' => $this->pages, 'searches' => $this->searches,
            'seconds' => round(Clock::micro() - $this->startedAt, 2)];
    }

    private function ai(): float
    {
        try { return $this->aiUsd !== null ? (float) ($this->aiUsd)() : 0.0; } catch (\Throwable) { return 0.0; }
    }

    private static function bare(string $host): string
    {
        $h = strtolower(trim($host));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
