<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Enrich\{DetailPhase, PageLinks};
use App\Lib\Harvester\Entity\{FillStore, GapFiller};
use App\Lib\Harvester\Frontier\Frontier;

/**
 * Detail pages as part of discovery: on a host whose listings leave wanted fields to the
 * entities' own pages (learned this search, or known from earlier ones), each listing step is
 * followed by the detail pages of the rows it inserted or merged into, and each round starts with
 * the host's rows not read there yet (a backlog). They count as discovery (pages, credits, the
 * cursor's yield), outside the gap fill's share and read cap, and stop at the scheduler's detail
 * limits, checked before each read. Which hosts and fields: DetailPhase. The fields a host's
 * detail pages don't give plainly may then be revealed by a click (RevealReads), within what is
 * left of the same limits. Also keeps what each host's fetched pages cost this pass, for the host
 * knowledge.
 */
final class DetailReads
{
    /** Detail pages read (saved copies included), fetched, and the fields they filled. */
    private int $read = 0;
    private int $fetched = 0;
    private int $filled = 0;
    /** @var array<string, array{0: float, 1: int}> bare host => [credits, pages fetched] this pass */
    private array $hostSpend = [];
    /** @var array<string,int> bare host => detail pages fetched there this pass (detail.max_per_host_pass) */
    private array $hostDetail = [];
    private readonly bool $on;
    /** @var array<string,int> bare host => pages its current step's read() used (readSingles takes what is left of max_per_step) */
    private array $stepUsed = [];
    /** @var array<string,?int> bare host => its current step's own cap on detail pages (read(); null: none) */
    private array $stepCap = [];

    /** @param array{max_per_step:int, max_per_host_pass:int}|null $limits */
    public function __construct(
        private readonly ?DetailPhase $phase,
        private readonly ?array $limits,
        private readonly ?GapFiller $filler,
        private readonly ?FillStore $store,
        private readonly CostMeter $meter,
        private readonly CampaignScheduler $scheduler,
        private readonly PassEvents $events,
        /** Page reveals of the fields the hosts' detail pages don't give plainly (null: off). */
        private readonly ?RevealReads $reveal = null,
    ) {
        $this->on = $phase !== null && $phase->candidates() !== [];
    }

    /** @var ?callable(string $host): array<string, array{0:int, 1:int}> what the rows' own pages on a host gave the enrichment since last asked */
    private $enrichYield = null;

    /** The enrichment's yield per host (RowEnricher::takeYield), for the parked change enrichment_evidence. */
    public function useEnrichmentYield(?callable $take): void
    {
        $this->enrichYield = $take;
    }

    /**
     * The parked change enrichment_evidence: the pages the enrichment already read on $host count toward what its detail
     * pages give, so a field they never gave is dropped before the LLM reads the same pages again for it (said in the Log).
     */
    private function enrichmentEvidence(string $host): void
    {
        if (!$this->on || $this->enrichYield === null || !\App\Lib\Harvester\Parked::on('enrichment_evidence')) { return; }
        $by = ($this->enrichYield)($host);
        if ($by === []) { return; }
        $dropped = $this->phase->noteEnrichment($host, $by);
        if ($dropped !== []) {
            $this->events->notice(PageLinks::bare($host) . "'s detail pages, read for the rows' contact details, never gave " . implode(', ', $dropped)
                . ': not read again for ' . (count($dropped) === 1 ? 'it' : 'them'));
        }
    }

    /** False when detail reads are off, or no host is a candidate for them. */
    public function on(): bool { return $this->on; }

    /** @return ?callable(string $host): list<string> the fields the phase dropped on a host (null: no phase) */
    public function drops(): ?callable { return $this->phase?->drops(); }

    /**
     * The search's start: the stored rows teach the same as a listing's (a host whose stored rows
     * link their own pages and lack a field holds it on its detail pages). On a new search over an
     * earlier frontier (Find more), rows on such hosts that lack links get them from saved listing
     * pages first (free), and the listing cursors those hosts' rows still lack them on read their
     * pages again (paid, at most the pages each read before).
     *
     * @return bool true when the frontier changed and is to be saved
     */
    public function start(Frontier $frontier): bool
    {
        $started = $this->on ? $this->phase->start($this->store->allRows(), $this->store) : ['attached' => [], 'learned' => []];
        foreach ($started['learned'] as $h => $fields) {
            $this->events->notice($h . "'s stored rows lack " . implode(', ', $fields) . ' and link their own pages: reading them');
        }
        if (!$this->on || !$frontier->rolledOver) {
            return false;
        }
        $this->attached($started['attached']);
        $needing = $this->phase->hostsNeedingLinks($this->store->allRows());
        foreach ($this->phase->reopenForRelink($needing) as $h => $pages) {
            if ($pages > 0) {
                $rows = $needing[$h]['unlinked'];
                $this->events->notice('reading ' . $pages . ' listing ' . ($pages === 1 ? 'page' : 'pages') . ' of ' . $h . ' again: ' . $rows . ' earlier '
                    . ($rows === 1 ? 'row lacks' : 'rows lack') . ' a link to its own page');
            }
        }
        return true;
    }

    /**
     * A round's start: once a pass per host, earlier rows' links from saved copies.
     *
     * @return list<string> the hosts with a backlog of detail pages
     */
    public function backlogHosts(): array
    {
        if (!$this->on) {
            return [];
        }
        $this->attached($this->phase->attachBacklog($this->store->allRows(), $this->store)['attached']);
        return $this->phase->backlogHosts();
    }

    /**
     * A listing page's rows teach the frontier which wanted fields the host leaves to its detail
     * pages; a field learned anew is kept for later searches too.
     */
    public function learn(string $host, array $candidates): void
    {
        if (!$this->on || $host === '') { return; }
        $new = $this->phase->learn($host, $candidates);
        if ($new !== []) {
            $this->events->notice(PageLinks::bare($host) . ' lists ' . implode(', ', $new) . ' only on its detail pages: reading them');
        }
    }

    /**
     * Read $host's detail pages: $urls (a step's rows), or its backlog (null); at most $cap of them (a step's own cap, within
     * the detail limits: engine v2 reads a source's sample before more is spent on it; null: the limits alone).
     *
     * @param ?list<string> $urls
     * @return array{rows:int, filled:int, filled_rows:int, pages:int, stopped:bool}
     */
    public function read(string $host, ?array $urls, ?int $cap = null): array
    {
        $out = ['rows' => 0, 'filled' => 0, 'filled_rows' => 0, 'pages' => 0, 'stopped' => false];
        $this->enrichmentEvidence($host);
        $fields = $this->on ? $this->phase->fieldsFor($host) : [];
        $h = PageLinks::bare($host);
        $this->stepUsed[$h] = 0;
        $this->stepCap[$h] = $cap;
        $revealing = $this->on && $this->reveal !== null && $this->reveal->fieldsFor($host) !== [];
        if (($fields === [] && !$revealing) || $urls === []) { return $out; }
        $limit = min($this->limits['max_per_step'], $cap ?? PHP_INT_MAX, $this->limits['max_per_host_pass'] - ($this->hostDetail[$h] ?? 0));
        $this->filler->stopWhen(fn(): bool => $this->scheduler->detailStop());
        // A host whose detail pages gave nothing yet this search is probed on learn_after pages
        // first: a field they never give is dropped before the step's full share is fetched.
        // Once a field yielded, the step goes on to its share.
        while ($fields !== [] && $limit > 0 && !$this->scheduler->detailStop()) {
            $batch = $this->phase->yielded($host) ? $limit : min($limit, $this->phase->probe());
            $before = $this->meter->total();
            $got = $this->filler->detailReads($this->store, $host, $fields, $urls, $batch);
            $this->hostDetail[$h] = ($this->hostDetail[$h] ?? 0) + $got['pages'];
            $this->hostSpend[$h] = [($this->hostSpend[$h][0] ?? 0.0) + ($this->meter->total() - $before), ($this->hostSpend[$h][1] ?? 0) + $got['pages']];
            foreach (['rows', 'filled', 'filled_rows', 'pages'] as $k) { $out[$k] += $got[$k]; }
            $out['stopped'] = $got['stopped'];
            $limit -= $got['pages'];
            // Per field: what the pages gave. A field read on learn_after pages or more that they
            // seldom fill is no longer read on this host this search, and the host knowledge
            // forgets a count of it.
            $dropped = $this->phase->noteYield($host, $got['by_field']);
            if ($dropped !== []) {
                $this->events->notice($h . "'s detail pages seldom or never give " . implode(', ', $dropped) . ': no longer read for ' . (count($dropped) === 1 ? 'it' : 'them'));
            }
            // A probe that used its pages on a host that has now yielded goes on (a probe ends as
            // `stopped` when its pages are used); otherwise the step is done.
            $probe = $batch < $limit + $got['pages'];
            if (!$probe || $got['pages'] < $batch || !$this->phase->yielded($host)) {
                break;
            }
            $fields = $this->phase->fieldsFor($host);
        }
        // The fields its detail pages don't give plainly (dropped, here or earlier): revealed by
        // a click where the pages show a control for them, within what is left of the limits.
        $revealed = ['rows' => 0, 'filled' => 0];
        if ($this->on && $this->reveal !== null && $limit > 0 && !$this->scheduler->detailStop()) {
            $this->reveal->stopWhen(fn(): bool => $this->scheduler->detailStop());
            $before = $this->meter->total();
            $revealed = $this->reveal->read($host, $urls, $limit);
            $this->hostDetail[$h] = ($this->hostDetail[$h] ?? 0) + $revealed['pages'];
            $this->hostSpend[$h] = [($this->hostSpend[$h][0] ?? 0.0) + ($this->meter->total() - $before), ($this->hostSpend[$h][1] ?? 0) + $revealed['pages']];
            foreach (['rows', 'filled', 'filled_rows', 'pages'] as $k) { $out[$k] += $revealed[$k]; }
            $out['stopped'] = $out['stopped'] || $revealed['stopped'];
        }
        $this->read += $out['rows']; $this->fetched += $out['pages']; $this->filled += $out['filled'];
        $this->stepUsed[$h] = $out['pages'];
        $this->events->flushNotices();
        if ($out['rows'] > 0) {
            $this->events->emit('read ' . $out['rows'] . ' detail ' . ($out['rows'] === 1 ? 'page' : 'pages') . ' on ' . $h
                . ($revealed['rows'] > 0 ? ' (' . $revealed['rows'] . ' revealed)' : '') . ': '
                . $out['filled'] . ' ' . ($out['filled'] === 1 ? 'field' : 'fields') . ' filled', 'progress', 'discover');
        }
        return $out;
    }

    /**
     * Reveals of the single-record pages the step read on $host (RevealReads::readSingles), within
     * the same detail limits and stop check as detail reads.
     *
     * @return array{rows:int, filled:int, filled_rows:int, pages:int, stopped:bool}
     */
    public function readSingles(string $host): array
    {
        $out = ['rows' => 0, 'filled' => 0, 'filled_rows' => 0, 'pages' => 0, 'stopped' => false];
        $h = PageLinks::bare($host);
        if (!$this->on || $this->reveal === null || $h === '' || $this->scheduler->detailStop()) {
            return $out;
        }
        // What is left of the step's share after its detail reads (read() just ran for this step).
        $limit = min(min($this->limits['max_per_step'], $this->stepCap[$h] ?? PHP_INT_MAX) - ($this->stepUsed[$h] ?? 0), $this->limits['max_per_host_pass'] - ($this->hostDetail[$h] ?? 0));
        unset($this->stepUsed[$h], $this->stepCap[$h]);
        $this->reveal->stopWhen(fn(): bool => $this->scheduler->detailStop());
        $before = $this->meter->total();
        $got = $this->reveal->readSingles($host, $limit);
        $this->hostDetail[$h] = ($this->hostDetail[$h] ?? 0) + $got['pages'];
        $this->hostSpend[$h] = [($this->hostSpend[$h][0] ?? 0.0) + ($this->meter->total() - $before), ($this->hostSpend[$h][1] ?? 0) + $got['pages']];
        foreach (['rows', 'filled', 'filled_rows', 'pages'] as $k) { $out[$k] = $got[$k]; }
        $out['stopped'] = $got['stopped'];
        $this->read += $out['rows']; $this->fetched += $out['pages']; $this->filled += $out['filled'];
        $this->events->flushNotices();
        if ($out['rows'] > 0) {
            $this->events->emit('revealed ' . $out['rows'] . ' single-record ' . ($out['rows'] === 1 ? 'page' : 'pages') . ' on ' . $h . ': '
                . $out['filled'] . ' ' . ($out['filled'] === 1 ? 'field' : 'fields') . ' filled', 'progress', 'discover');
        }
        return $out;
    }

    /** A listing step's credits on its host (its detail pages are counted by read()). */
    public function listingSpend(string $host, float $credits): void
    {
        $h = PageLinks::bare($host);
        $this->hostSpend[$h] = [($this->hostSpend[$h][0] ?? 0.0) + $credits, $this->hostSpend[$h][1] ?? 0];
    }

    /**
     * What each host's fetched pages cost this pass: the listing and detail credits, the detail
     * pages and $listingPages (host => listing pages fetched).
     *
     * @param array<string,int> $listingPages
     * @return array<string, array{0: float, 1: int}> bare host => [credits, pages]
     */
    public function hostSpend(array $listingPages): array
    {
        $spend = $this->hostSpend;
        foreach ($listingPages as $host => $fresh) {
            $h = PageLinks::bare((string) $host);
            $spend[$h] = [$spend[$h][0] ?? 0.0, ($spend[$h][1] ?? 0) + (int) $fresh];
        }
        return $spend;
    }

    /** Detail pages fetched this pass (no saved copies, no failed reads). */
    public function fetched(): int { return $this->fetched; }

    /** @return array{pages:int, fetched:int, filled:int} */
    public function summary(): array
    {
        return ['pages' => $this->read, 'fetched' => $this->fetched, 'filled' => $this->filled];
    }

    /** Earlier rows given links to their own pages from their listing pages' saved copies (free). @param array<string,int> $byHost */
    private function attached(array $byHost): void
    {
        foreach ($byHost as $h => $got) {
            $this->events->emit('found ' . $got . ' earlier ' . ($got === 1 ? "row's" : "rows'") . ' own pages on ' . $h . ' in saved listing pages', 'progress', 'discover');
        }
    }
}
