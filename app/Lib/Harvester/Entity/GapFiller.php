<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Harvester\Enrich\{AttemptRecord, CandidateProvider, DetailPhaseCandidates, GapFillCandidates, TargetedReader};
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Read\PageReader;

/**
 * Reads of the stored rows' own pages for their empty fields, through the shared targeted-read
 * path (TargetedReader):
 *
 * - the light gap fill (round): a row whose schema fields are still empty gets one fill attempt
 *   per field per search, from its detail page, its own website and that site's contact page
 *   (GapFillCandidates), merged with `via: fill`;
 * - detail reads (detailReads), part of discovery on hosts whose listings leave wanted fields to
 *   their detail pages: a row's detail page on that host is read for those fields
 *   (DetailPhaseCandidates), merged with `via: detail`.
 *
 * Both keep one attempt record per row and field (AttemptRecord), each entry tagged by its via,
 * so a gap fill does not read a detail page again for fields a detail read already read, nor for
 * fields the detail phase dropped on that page's host (DetailPhase::drops).
 */
final class GapFiller
{
    public const VIA = AttemptRecord::FILL;
    public const VIA_DETAIL = AttemptRecord::DETAIL;

    private readonly TargetedReader $targeted;

    public function __construct(PageReader $reader, ?UjeebuKnowledge $knowledge = null)
    {
        $this->targeted = new TargetedReader($reader, $knowledge);
    }

    /** The pass is over: the outages its reads met are recorded, unless the AI provider was down for it (TargetedReader::settleAiFailures). */
    public function settleAiFailures(bool $providerDown): int
    {
        return $this->targeted->settleAiFailures($providerDown);
    }

    /** Hosted: the hosts of Ujeebu's unreachable feed are not read (TargetedReader::skipUnreachable). @param array<string,string> $hosts */
    public function skipUnreachable(array $hosts): void
    {
        $this->targeted->skipUnreachable($hosts);
    }

    /** Where the pass keeps the sites' own contact details (given to no entity) and what was not kept. */
    public function useSiteContacts(?\App\Lib\Harvester\Attribution\SiteContacts $contacts): void
    {
        $this->targeted->useSiteContacts($contacts);
    }

    /** The pass's field-rule breaker (Validators\RuleBreaker): a rule it switched off checks no value read here either. */
    public function useRuleBreaker(?\App\Lib\Harvester\Validators\RuleBreaker $breaker): void
    {
        $this->targeted->useRuleBreaker($breaker);
    }

    /** Told each page a row with empty wanted columns could not be read from. @param ?callable(string $url): void $cb */
    public function onUnread(?callable $cb): void
    {
        $this->targeted->onUnread($cb);
    }

    /**
     * Told each row's detail page its reads read (TargetedReader::onDetailPage), the gap fill's and
     * the detail phase's alike: a page the fill read is a detail page the pass read.
     * @param ?callable(string $url): void $cb
     */
    public function onDetailPage(?callable $cb): void
    {
        $this->targeted->onDetailPage($cb);
    }

    /** The pass's stop check (credit cap, deadline, halt): no read starts once it is true. */
    public function stopWhen(?callable $stop): void
    {
        $this->targeted->stopWhen($stop);
    }

    /**
     * One fill round over the store's rows: each row with an empty field it hasn't tried in this
     * search gets one attempt. A row is recorded as tried only once a page was read for it.
     *
     * @param list<string>|null $only fill only these fields (a fill-only pass for a new column)
     * @param int|null $maxReads most pages the round may fetch (saved copies are free); null: no limit
     * @param ?callable(string $host): list<string> $dropped the fields the detail phase dropped on a host
     * @return array{rows:int, filled:int, pages:int, stopped:bool} rows attempted, fields filled,
     *         pages fetched and read (saved copies and failed reads not counted), and whether the
     *         round stopped early (budget, deadline, halt, LLM budget)
     */
    public function round(FillStore $store, ?array $only = null, ?int $maxReads = null, ?callable $dropped = null, bool $ownSiteFirst = false): array
    {
        $out = $this->targeted->run($store, new GapFillCandidates($only, $dropped, $ownSiteFirst), $maxReads);
        return ['rows' => $out['rows'], 'filled' => $out['filled'], 'pages' => $out['pages'], 'stopped' => $out['stopped']]
            + (($out['replaced'] ?? 0) > 0 ? ['replaced' => (int) $out['replaced']] : []);
    }

    /**
     * One round of another provider's reads (Engine\Fill\ColumnFill's pages for the columns a row lacks) through the same
     * targeted-read path as the gap fill: the same checks, page cache, site contacts and stop check.
     *
     * @param int|null $maxReads most pages the round may fetch (saved copies are free); null: no limit
     * @return array{rows:int, filled:int, filled_rows:int, pages:int, stopped:bool, by_field: array<string, array{0:int, 1:int, 2:int}>}
     */
    public function readWith(FillStore $store, CandidateProvider $provider, ?int $maxReads = null): array
    {
        return $this->targeted->run($store, $provider, $maxReads);
    }

    /**
     * Detail reads for $host: each row with a detail page on $host (one of $urls when given) that
     * lacks some of $fields not yet read there gets its detail page read, at most $maxReads
     * pages fetched (saved copies are free). The stop check (stopWhen) is asked before each read.
     *
     * @param list<string> $fields
     * @param list<string>|null $urls only these detail pages (null: any on the host)
     * @return array{rows:int, filled:int, filled_rows:int, pages:int, stopped:bool, by_field: array<string, array{0:int, 1:int}>}
     *         rows whose page was read, fields filled (on how many rows), pages fetched, whether
     *         the reads stopped early, and per field the pages read for it and how many filled it
     */
    public function detailReads(FillStore $store, string $host, array $fields, ?array $urls = null, ?int $maxReads = null): array
    {
        if ($fields === []) {
            return ['rows' => 0, 'filled' => 0, 'filled_rows' => 0, 'pages' => 0, 'stopped' => false, 'by_field' => []];
        }
        return $this->targeted->run($store, new DetailPhaseCandidates($host, $fields, $urls), $maxReads);
    }
}
