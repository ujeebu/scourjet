<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Harvester\{JobConfig, Row, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Attribution\{Attribution, PageLayout, SiteContacts};
use App\Lib\Harvester\Entity\{EntityIndex, EntityResolver, IdentityTokens, MatchResult, Normalizer};
use App\Lib\Harvester\Gate\RowGate;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Read\{EntityLink, ListCompleteness, PageLocation, Traceability};
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Store\RowSink;
use App\Lib\Harvester\Validators\{MaskedValue, PriceBasis, RangeEvidence};

/**
 * The per-page pipeline: normalize → dedup (batch + sink) → gate → judge → enrich →
 * primary-identity check → upsert. A value the page's text does not show is flagged unverified
 * (Read\Traceability) in the row's provenance `flags`; the countries the page places itself in
 * go to the normalizer as `page_countries`. Before any of that, a listing page's entries keep only
 * the values the page shows as theirs (Attribution\Attribution): the site's own contact details
 * and values outside an entry's own block are not given to it, and an entry named as the page's
 * own label is no entity. Runs on every page the discoverer hands over, so rows reach the
 * sink (and onRow) before the next page is fetched. What becomes of each row past the gate is
 * counted (RowFates: stored, or why not), said for the page and kept for the pass; with the
 * parked keep_accepted_rows, the rows of a page that come after the row target was met on it are
 * stored too (never enriched, marked past_target), never one that fails a check.
 */
final class PagePipeline
{
    private readonly RowGate $gate;
    /** LLM row-judging is off by default: learned preferences (steering), a job's semantic filter or what one row is (the plan's entity type) turn it on. */
    private readonly bool $useJudge;
    /** What one row of the search is ('' when not said). */
    private readonly string $entityType;
    /** What one row is as the judge is told it: with the one item the request names, when it names one. */
    private readonly string $judgeType;
    /** @var list<string> the field a row must have after escalation: the primary identity (none when the job keeps incomplete rows) */
    private readonly array $required;
    /** @var list<\App\Lib\Harvester\Field> */
    private readonly array $contactFields;
    /** @var list<\App\Lib\Harvester\Field> */
    private readonly array $identityFields;
    /** @var list<string> */
    private readonly array $fieldNames;
    /** @var array<string,string> field => type */
    private readonly array $types;
    private readonly ?string $identityField;
    /** The schema's one url column that is not a website: the link to an entry's own page (Read\EntityLink), or null. */
    private readonly ?string $entityLink;
    /** @var array<string,string> the contact fields the attribution rules read (Attribution::contactTypes) */
    private readonly array $contactTypes;
    /** True once this page said enrichment paused for the deadline (said once a page). */
    private bool $timeNoted = false;

    /** @param list<string> $escalationFields fields whose absence escalates a row to enrichment */
    public function __construct(
        private readonly JobConfig $config,
        private readonly RowNormalizer $normalizer,
        private readonly RowJudge $judge,
        private readonly RowEnricher $enricher,
        private readonly RowSink $sink,
        private readonly SteeringProfile $steering,
        array $escalationFields,
        private readonly CampaignScheduler $scheduler,
        private readonly PassTally $tally,
        private readonly PassEvents $events,
        private readonly int $runId,
        private readonly ?SiteContacts $siteContacts = null,
    ) {
        $this->gate = new RowGate($config, $steering, $escalationFields);
        $this->entityType = \App\Lib\Harvester\Strictness::on('entity_kind') ? trim((string) ($config->sources()['entity_type'] ?? '')) : '';
        // What one row is, when the plan says it, is judged too: a row of another kind is dropped.
        // The one item the request names (Entity\ItemQualifiers): the judge sees it on each offer.
        $item = \App\Lib\Harvester\Entity\ItemQualifiers::phrase(\App\Lib\Harvester\Entity\ItemQualifiers::of($config->sources()['item'] ?? null));
        // The assignment read before drafting (understand_first) says what makes a row in scope: the judge is told it with the kind.
        $criteria = $this->entityType !== '' && is_array($config->sources()['understanding'] ?? null)
            ? trim((string) ($config->sources()['understanding']['criteria'] ?? '')) : '';
        $kindAs = $criteria !== '' ? $this->entityType . ' (in scope: ' . $criteria . ')' : $this->entityType;
        $this->judgeType = $item === '' ? $kindAs
            : trim(($kindAs !== '' ? $kindAs : 'row') . ' of exactly this item: ' . $item . ' (a row for another item, model, variant or condition is another kind)');
        $this->useJudge = $config->semanticFilter() || $steering->hasSoftContext() || $this->judgeType !== '';
        $schema = $config->schema();
        // Only the primary identity (the entity's name or title: the first identity field) is
        // needed to store a row. Every other required column is wanted: a row without it is stored
        // incomplete (its missingFields), for the detail reads and the gap fill to complete. Jobs
        // can opt out of even that (keep_incomplete).
        $primary = Normalizer::identityFieldName($schema);
        $this->required = !(bool) ($config->sources()['keep_incomplete'] ?? false) && $primary !== null ? [$primary] : [];
        $this->contactFields = array_values(array_filter($schema, static fn($f) => $f->role === 'contact'));
        $this->enricher->evidenceFrom($schema);   // a website that is no contact column, counted from the pages it reads (meta_website_evidence)
        $this->identityFields = array_values(array_filter($schema, static fn($f) => $f->role === 'identity'));
        $this->fieldNames = array_map(static fn($f) => $f->name, $schema);
        $types = [];
        foreach ($schema as $f) { $types[$f->name] = strtolower($f->type); }
        $this->types = $types;
        $this->contactTypes = Attribution::contactTypes($schema);
        $this->identityField = Normalizer::identityFieldName($schema);
        $this->entityLink = EntityLink::field($schema);
        $this->passFates = new RowFates();
    }

    /**
     * One page's candidates through the pipeline.
     *
     * @param list<array{data:array<string,mixed>,provenance:array<string,mixed>}> $candidates
     * @param array<string,mixed> $meta the page (source, url, page)
     * @return array{new:int, merged:int, touched:list<string>, leads:list<array{name:string,link:string,origin:string}>} rows inserted, rows the sink's owner
     *         merged the page's listings into, and the detail links of the rows inserted or merged into
     */
    public function process(array $candidates, array $meta = []): array
    {
        $replay = $this->checkRules($candidates, $meta);
        $done = $this->pageRows($candidates, $meta);
        // A rule switched off on this page gives back the values it took on the pass's earlier pages:
        // their entries are read again without it (a row left out is stored, a stored row gains the value).
        foreach ($replay as [$again, $againMeta]) {
            $more = $this->pageRows($again, $againMeta);
            $done['new'] += $more['new'];
            $done['merged'] += $more['merged'];
            $done['touched'] = [...$done['touched'], ...$more['touched']];
            $done['leads'] = [...$done['leads'], ...$more['leads']];
        }
        return $done;
    }

    /** At most this many earlier pages' entries are held for a rule that may be switched off. */
    private const HELD_PAGES = 40;

    /** @var array<int, array{meta: array<string,mixed>, entries: list<array{cand: array, fields: list<string>}>}> the pass's pages with entries a rule rejected a value of */
    private array $held = [];

    /**
     * The field rules' circuit breaker (Validators\RuleBreaker) on one page's entries: each value a
     * rule checks is counted, an entry whose value a rule alone rejected is held, and a rule that
     * now rejects almost every value is switched off, said in a notice, and the held entries of
     * the earlier pages it rejected a value of are handed back to be read again.
     *
     * @return list<array{0: list<array>, 1: array<string,mixed>}> earlier pages' entries to read again, with their page
     */
    private function checkRules(array $candidates, array $meta): array
    {
        $breaker = $this->normalizer->breaker();
        $entries = [];
        foreach ($candidates as $cand) {
            $fields = $this->normalizer->ruleRejections((array) ($cand['data'] ?? []), (array) ($cand['provenance'] ?? []));
            if ($fields !== []) { $entries[] = ['cand' => $cand, 'fields' => $fields]; }
        }
        $tripped = $breaker->tripped();
        foreach ($tripped as $field) { $this->events->notice($breaker->notice($field)); }
        $replay = [];
        if ($tripped !== []) {
            foreach ($this->held as $k => $page) {
                $again = array_values(array_filter($page['entries'], static fn(array $e): bool => array_intersect($e['fields'], $tripped) !== []));
                if ($again !== []) { $replay[] = [array_column($again, 'cand'), $page['meta']]; }
                $page['entries'] = array_values(array_filter($page['entries'], static fn(array $e): bool => array_intersect($e['fields'], $tripped) === []));
                if ($page['entries'] === []) { unset($this->held[$k]); } else { $this->held[$k] = $page; }
            }
        }
        // This page's entries are read after the switch: held only for a rule still on.
        $entries = array_values(array_filter(array_map(static function (array $e) use ($breaker): array {
            $e['fields'] = array_values(array_filter($e['fields'], static fn(string $f): bool => !$breaker->isOff($f)));
            return $e;
        }, $entries), static fn(array $e): bool => $e['fields'] !== []));
        if ($entries !== []) {
            $this->held[] = ['meta' => $meta, 'entries' => $entries];
            if (count($this->held) > self::HELD_PAGES) { array_shift($this->held); }
        }
        return $replay;
    }

    /**
     * @param list<array{data:array<string,mixed>,provenance:array<string,mixed>}> $candidates
     * @param array<string,mixed> $meta
     * @return array{new:int, merged:int, touched:list<string>, leads:list<array{name:string,link:string,origin:string}>}
     */
    private function pageRows(array $candidates, array $meta): array
    {
        $this->ownHosts = $this->ownLinkHosts($candidates, $meta);
        $this->pageRowsRead = 0;
        $this->pageRowsMasked = 0;
        ['gated' => $gated, 'merged' => $merged, 'touched' => $touched] = $this->gated($candidates, $meta);
        if ($gated === null) {
            return ['new' => 0, 'merged' => 0, 'touched' => $touched, 'leads' => []];   // the run was halted
        }

        if ($candidates !== []) {
            $this->events->emit('scoring: ' . count($gated) . ' of ' . count($candidates) . ' rows passed the gate');
        }
        // What becomes of each row past the gate, said for the page and counted for the pass (RowFates): stored, or why not.
        $fates = new RowFates();
        $passed = count($gated);
        // A row whose identity the page masks is stored cut, never judged nor counted (PassRowWriter: "the page hides this value").
        $hidden = $this->storeMasked($gated, $fates);
        if ($hidden === null) {   // halted
            $this->settleFates($fates, $passed, RowFates::HALTED);
            return ['new' => 0, 'merged' => $merged, 'touched' => $touched, 'leads' => []];
        }
        $gated = array_values(array_filter($gated, static fn(array $g): bool => empty($g['row']->provenance['masked_identity']) && empty($g['row']->provenance['masked_name_only'])));
        $this->noteMasked($meta, $hidden);
        $judging = count($gated);
        $gated = $this->judged($gated);
        $fates->note(RowFates::ROW_CHECK, $judging - count($gated));
        // The candidate bound on this step too: a page that lists more entries than the room left
        // under it gives its most complete ones first (those that count, then the most wanted
        // columns filled, in the page's order); the ones past the bound are held, not stored.
        $bound = $this->scheduler->candidateBound();
        if ($bound > 0 && count($gated) > max(0, $bound - $this->tally->uncounted())) {
            $gated = $this->bestFirst($gated);
        }
        $over = ['held' => 0, 'outside' => 0, 'dropped' => 0];
        $this->readAhead($gated);

        $new = 0;
        $this->timeNoted = false;
        /** @var array<string,int> required field => rows left out without it */
        $leftOut = [];
        $incomplete = 0;
        // Parked keep_accepted_rows: the rest of a page read and paid for, once the row target is met on it, is stored too.
        $keepPast = \App\Lib\Harvester\Parked::on('keep_accepted_rows');
        foreach ($gated as $g) {
            if ($this->scheduler->haltSeen()) { break; }   // the run halted: no more rows
            // The row target is reached: no more enrichment spend, and (keep_accepted_rows off) no more rows.
            $past = $this->scheduler->targetMet();
            if ($past && !$keepPast) { break; }
            $row = $g['row'];
            if ($g['escalate'] && !$past) {
                $row = $this->escalated($row);
            }
            $empty = $this->missingRequired($row);
            // Its name unknown but its own page linked (a cited paper's DOI): a lead, completed from that page.
            if ($empty !== [] && ($link = $this->namelessLink($row, $empty, $meta)) !== '') {
                $this->lead($row, $meta, $link);
                $fates->note(RowFates::NAMELESS);
                continue;
            }
            if ($empty !== []) {
                $incomplete++;
                foreach ($empty as $f) { $leftOut[$f] = ($leftOut[$f] ?? 0) + 1; }
                $fates->note(RowFates::REQUIRED_EMPTY);
                continue;
            }

            // An entry the page only names (no value of its own, no link to its own page) is a lead,
            // not a row: followed to its own page, or corroborated by a second source (LeadBook).
            if ($this->isLead($row, $meta) && ($known = $this->rowKeys[LeadBook::key($this->nameOf($row))] ?? null) !== null) {
                $row->dedupKey = $known;   // a row of this pass names it already: the mention is its sighting
            } elseif ($this->isLead($row, $meta)) {
                $earlier = $this->lead($row, $meta);
                if ($earlier === null) { $fates->note(RowFates::NAMED_ONLY); continue; }
                [$row, $g['dups']] = [$earlier, [...($g['dups'] ?? []), $row]];   // two sources name it: a row, the second a sighting
            } elseif ($this->leads !== null && ($confirmed = $this->leads->confirmedBy($this->nameOf($row), (string) ($meta['url'] ?? ''))) !== null) {
                $g['dups'] = [...($g['dups'] ?? []), $confirmed];   // its own page was read: the mention stays as the row's sighting
            }

            // Past the row target only a row that fails none of the request's checks is stored (one before it is stored and cut at the pass end).
            if ($past && $this->normalizer->failsChecks($row)) {
                $fates->note(RowFates::FAILS_REQUEST);
                continue;
            }

            // Past the candidate bound a row that would not count is not stored: held as a lead
            // (its entry kept for a later pass), or, when its value is outside a requested range, left.
            if ($bound > 0 && $this->tally->uncounted() >= $bound && !$this->normalizer->countsTowardLimit($row)) {
                $over[$this->holdOverBound($row, $meta)]++;
                $fates->note(RowFates::OVER_BOUND);
                continue;
            }

            // Always upsert the row already discovered: saving is free (no credits), so a met
            // budget never discards rows in hand. The budget gates only further spending.
            // A row stored past the target says so in its source (later passes fill it; the pass end's row limit ranks it).
            if ($past) { $row->provenance[RowFates::PAST_TARGET] = true; }
            $upserted = $this->sink->upsert($row, $this->runId);
            $fates->note(RowFates::ofUpsert($upserted, $past));
            if ($upserted === 'halted') { $this->scheduler->halt(); break; }
            if ($upserted === 'merged') { $merged++; }
            // Its detail page is read by a later pass, never by this one's step (no spend once the target is met).
            if (in_array($upserted, ['inserted', 'merged'], true) && !empty($row->provenance['detail_url']) && !$past) {
                $touched[] = (string) $row->provenance['detail_url'];
            }
            if ($upserted !== 'excluded') {
                foreach ($g['dups'] ?? [] as $dup) {
                    $dup->dedupKey = $row->dedupKey;   // the sink sees it as the candidate's duplicate
                    $dupResult = $this->sink->upsert($dup, $this->runId);
                    if ($dupResult === 'halted') { $this->scheduler->halt(); break 2; }
                    if ($dupResult === 'merged' && !in_array($upserted, ['inserted', 'merged'], true)) { $merged++; }
                }
            }
            if ($this->leads !== null && in_array($upserted, ['inserted', 'merged'], true) && ($k = LeadBook::key($this->nameOf($row))) !== '') {
                $this->rowKeys[$k] = $row->dedupKey;
            }
            if ($upserted === 'inserted') {
                $new++;
                $this->tally->inserted($row, $this->normalizer->countsTowardLimit($row), \App\Lib\Harvester\Service\KeptRows::thin($row->data, $this->config->schema()));
                if ($past) { $this->tally->storedPastTarget($row); }
            }
        }

        $this->enricher->settlePrefetched();   // pages read ahead no row took: saved, never paid again
        // The rows the loop never came to: the run halted, or the row target was met on this page.
        $this->settleFates($fates, $passed, $this->scheduler->haltSeen() ? RowFates::HALTED : RowFates::TARGET_MET);
        if ($incomplete > 0) {
            // Said, never silent: a search whose rows all lack a required column must show why it saved none.
            arsort($leftOut);
            $this->events->notice($incomplete . ' of ' . count($candidates) . ' rows left out: a required column is empty ('
                . implode(', ', array_map(static fn(string $f, int $n): string => "$f $n", array_keys($leftOut), $leftOut)) . ')');
        }
        if (array_sum($over) > 0) {
            // Said, never silent: the bound kept entries of this page out of the rows.
            $this->events->notice(array_sum($over) . ' of ' . count($candidates) . ' entries of this page not stored: the pass holds ' . $bound
                . ' rows that do not count yet at most (a multiple of its row target)'
                . ($over['held'] > 0 ? '; ' . $over['held'] . ' held as leads' : '')
                . ($over['outside'] > 0 ? '; ' . $over['outside'] . ' outside the requested range left out' : '')
                . ($over['dropped'] > 0 ? '; ' . $over['dropped'] . ' left out (no leads on this search)' : ''));
        }
        if ($candidates !== [] && isset($meta['page'])) {
            $host = (string) (parse_url((string) ($meta['url'] ?? ''), PHP_URL_HOST) ?: 'unknown');
            $this->events->emit('page ' . (int) $meta['page'] . ' of ' . $host . ': ' . $new . ' new'
                . ($merged > 0 ? ', ' . $merged . ' merged' : ''));
        }
        $follow = $this->leadFollows;
        $this->leadFollows = [];
        return ['new' => $new, 'merged' => $merged, 'touched' => $touched, 'leads' => $follow];
    }

    private ?LeadBook $leads = null;
    /** Where entries past the candidate bound are held as leads: the search's leads (also when it follows none), or null for none. */
    private ?LeadBook $heldLeads = null;

    /** The book entries past the candidate bound are held in (Campaign\LeadBook: kept on the dataset, not followed by this pass). */
    public function holdOverBoundIn(?LeadBook $book): void
    {
        $this->heldLeads = $book;
    }

    /**
     * An entry past the candidate bound: 'outside' (its value is outside a requested range: the
     * pass end would cut it, so it is left), 'held' (kept in the leads, not followed by this
     * pass), or 'dropped' (the search keeps no leads).
     */
    private function holdOverBound(Row $row, array $meta): string
    {
        $types = [];
        foreach ($this->config->schema() as $f) { $types[$f->name] = $f->type; }
        $this->ranges ??= \App\Lib\Harvester\Validators\RequestRanges::of($this->config->objective(), $this->config->schema(), (array) ($this->config->sources()['constraints'] ?? []));
        if (\App\Lib\Harvester\Validators\RequestRanges::outside($row->data, $this->ranges, $types) !== null) { return 'outside'; }
        $name = $this->nameOf($row);
        if ($this->heldLeads === null || $name === '') { return 'dropped'; }
        $url = (string) ($meta['url'] ?? '');
        $own = $this->entityLink !== null && is_string($row->data[$this->entityLink] ?? null) ? trim($row->data[$this->entityLink]) : '';
        $this->heldLeads->add($row, $name, (string) (parse_url($url, PHP_URL_HOST) ?: ''), $url, preg_match('#^https?://#i', $own) === 1 ? $own : '', false);
        return 'held';
    }

    /**
     * A page's entries, the most complete first: those that count toward the row target, then
     * the most wanted columns filled (Service\KeptRows::wanted), then the page's order.
     *
     * @param list<array{row: Row}> $gated
     * @return list<array{row: Row}>
     */
    private function bestFirst(array $gated): array
    {
        $wanted = \App\Lib\Harvester\Service\KeptRows::wanted($this->config->schema());
        $keyed = [];
        foreach ($gated as $i => $g) {
            $filled = 0;
            foreach ($wanted as $f) { $v = $g['row']->data[$f] ?? null; if ($v !== null && $v !== '' && $v !== []) { $filled++; } }
            $keyed[] = [$this->normalizer->countsTowardLimit($g['row']) ? 0 : 1, -$filled, $i, $g];
        }
        usort($keyed, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        return array_column($keyed, 3);
    }

    /** @var array<string,string> folded name => dedup key of the rows this pass stored (a later mention of one is its sighting) */
    private array $rowKeys = [];
    /** @var list<array{name: string, link: string, origin: string, own_hosts?: list<string>}> the leads of the page to follow (their link and where it came from, else a search for their own page; where the page shows such entries' own pages) */
    private array $leadFollows = [];

    /** @var list<string> the hosts this page shows its entries' own pages on, apart from their card links (ownLinkHosts) */
    private array $ownHosts = [];

    /** The page's evidence of where its entries' own pages live, for a lead it hands on: none when it shows none. */
    private function ownHostsOf(): array
    {
        return $this->ownHosts !== [] ? ['own_hosts' => $this->ownHosts] : [];
    }

    /**
     * Where a listing shows its entries' own pages live: the hosts of the own-page values
     * (Read\EntityLink) of entries that also have a card link (their detail link) on another
     * host. A listing that gives an entry its own channel on the video site next to a card on
     * its own profile pages says, by its layout, that its profile pages are no entry's own page.
     * None when no entry shows both, or on a page read for one entry.
     *
     * @param list<array{data:array<string,mixed>,provenance:array<string,mixed>}> $candidates
     * @return list<string> bare hosts (no www.)
     */
    private function ownLinkHosts(array $candidates, array $meta): array
    {
        if ($this->entityLink === null || ($meta['source'] ?? '') === 'followed') { return []; }
        $hosts = [];
        foreach ($candidates as $c) {
            $own = is_string($c['data'][$this->entityLink] ?? null) ? trim($c['data'][$this->entityLink]) : '';
            $card = trim((string) ($c['provenance']['detail_url'] ?? ''));
            if (preg_match('#^https?://#i', $own) !== 1 || preg_match('#^https?://#i', $card) !== 1) { continue; }
            $ownHost = self::bareHost($own);
            if ($ownHost !== '' && $ownHost !== self::bareHost($card)) { $hosts[$ownHost] = true; }
        }
        ksort($hosts);
        return array_keys($hosts);
    }

    private static function bareHost(string $url): string
    {
        return preg_replace('/^www\./', '', strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''))) ?? '';
    }

    /**
     * The search's leads (LeadBook): told only when a lead can be confirmed on its own page (the
     * search says what one row is and the schema has a link to an entry's own page); otherwise
     * every entry stays a row as before.
     */
    /** Least rows of a host showing masked values before it can be one that hides its values. */
    public const MASKED_MIN_ROWS = 5;
    /** Share of a host's rows showing masked values from which it hides its values. */
    public const MASKED_SHARE = 0.5;

    /** @var array<string, array{rows: int, masked: int}> host => its rows read this pass and those showing masked values */
    private array $maskedTally = [];
    /** @var array<string, true> the hosts said to hide their values this pass */
    private array $maskedHosts = [];
    /** @var ?\Closure(string $host, int $masked, int $rows): void what to do with a host that hides its values */
    private ?\Closure $onMaskedHost = null;
    /** Rows of the page being read, and those showing masked values (gated()). */
    private int $pageRowsRead = 0;
    private int $pageRowsMasked = 0;

    /**
     * $fn learns, once a pass, of each host most of whose rows show masked values (MASKED_MIN_ROWS rows or more, more than
     * MASKED_SHARE of them: Validators\MaskedValue): the orchestrator reads it last for the rest of the pass and notes it.
     */
    public function onMaskedHost(?\Closure $fn): void
    {
        $this->onMaskedHost = $fn;
    }

    public function useLeads(?LeadBook $leads): bool
    {
        $this->leads = $this->entityType !== '' && $this->entityLink !== null ? $leads : null;
        return $this->leads !== null;
    }

    /**
     * The page's rows whose identity it masks, stored cut (PassRowWriter), never judged nor counted toward the target.
     * @param list<array{row: Row}> $gated
     * @return ?int how many were cut; null when the pass was halted
     */
    private function storeMasked(array $gated, RowFates $fates): ?int
    {
        $cut = 0;
        foreach ($gated as $g) {
            if (empty($g['row']->provenance['masked_identity']) && empty($g['row']->provenance['masked_name_only'])) { continue; }
            $out = $this->sink->upsert($g['row'], $this->runId);
            $fates->note($out === 'inserted' ? RowFates::MASKED : RowFates::ofUpsert($out));
            if ($out === 'halted') { $this->scheduler->halt(); return null; }
            if ($out === 'inserted') { $cut++; }
        }
        return $cut;
    }

    /** What became of the pass's rows past the gate (RowFates): every page's, summed. */
    private RowFates $passFates;

    /** What became of this pass's rows past the gate, so far (the pass's summary keeps it: retrospective.row_fates). */
    public function fates(): RowFates
    {
        return $this->passFates;
    }

    /**
     * A page's fates settled: the rows past the gate not yet given one are given $rest (the loop never came to them), the page's
     * line said when not every row was stored new (RowFates::line), and the page's counts added to the pass's.
     */
    private function settleFates(RowFates $fates, int $passed, string $rest): void
    {
        $fates->note($rest, $passed - $fates->total());
        if ($passed === 0) { return; }
        if (!$fates->allNew()) { $this->events->emit($fates->line()); }
        $this->passFates->add($fates);
    }

    /**
     * What the page masked, said and tallied for its host: the rows cut for a masked identity (a notice), and, once most of
     * a host's rows show masked values (MASKED_MIN_ROWS, MASKED_SHARE), the host handed to onMaskedHost once.
     * @param array<string, mixed> $meta
     */
    private function noteMasked(array $meta, int $cut): void
    {
        $host = Cursor::hostOf((string) ($meta['url'] ?? ''));
        if ($cut > 0) {
            $this->events->notice($cut . ' ' . ($cut === 1 ? 'row' : 'rows') . ($host !== '' ? ' of ' . $host : '') . ' cut: the page hides '
                . ($cut === 1 ? 'its name' : 'their names') . ' behind placeholders ("…", "xxxx")');
        }
        if ($host === '' || $this->pageRowsRead === 0) { return; }
        $t = $this->maskedTally[$host] ?? ['rows' => 0, 'masked' => 0];
        $t = ['rows' => $t['rows'] + $this->pageRowsRead, 'masked' => $t['masked'] + $this->pageRowsMasked];
        $this->maskedTally[$host] = $t;
        if (isset($this->maskedHosts[$host]) || $t['masked'] < self::MASKED_MIN_ROWS || $t['masked'] / $t['rows'] <= self::MASKED_SHARE) { return; }
        $this->maskedHosts[$host] = true;
        if ($this->onMaskedHost !== null) { ($this->onMaskedHost)($host, $t['masked'], $t['rows']); }
    }

    /** Doubting flags: a value carrying one is not shown as the entry's own. */
    private const DOUBTED = [Traceability::FLAG, Attribution::SHARED, Attribution::PRACTICE];

    /**
     * True for an entry its page only names: no value of its own confirmed in its block (every
     * value besides its name is missing or flagged), and no link to its own page. An entry read
     * on its own page (followed, a place record) is never one.
     */
    private function isLead(Row $row, array $meta): bool
    {
        if ($this->leads === null || in_array((string) ($meta['source'] ?? ''), ['followed', 'maps'], true)) { return false; }
        if (!empty($row->provenance['citation'])) { return true; }   // a work another document cites (Read\Citations)
        if ($this->rangeUnknown($row) !== []) { return true; }
        foreach ($row->data as $f => $v) {
            if ($f === $this->identityField || $v === null || $v === '' || $v === []) { continue; }
            if ($f === $this->entityLink) { return false; }
            if (array_intersect((array) ($row->provenance['flags'][$f] ?? []), self::DOUBTED) === []) { return false; }
        }
        return true;
    }

    /** @var array<string, array<string,mixed>>|null the ranges the request names (Validators\RequestRanges), per field */
    private ?array $ranges = null;

    /** @var array<string, array{condition: string, expected: bool}>|null the conditions the request requires of every row (Validators\RequestConditions) */
    private ?array $conditions = null;

    /**
     * The fields of a range the request names whose value the entry does not give as its own
     * (empty, or flagged), and the condition columns it leaves unanswered (parked: condition_columns,
     * Validators\RequestConditions::unknown): such an entry is no confirmed row until its own page settles it.
     *
     * @return list<string>
     */
    private function rangeUnknown(Row $row): array
    {
        $this->ranges ??= \App\Lib\Harvester\Validators\RequestRanges::of($this->config->objective(), $this->config->schema(), (array) ($this->config->sources()['constraints'] ?? []));
        $out = [];
        foreach (array_keys($this->ranges) as $f) {
            $v = $row->data[$f] ?? null;
            if ($v === null || $v === '' || array_intersect((array) ($row->provenance['flags'][$f] ?? []), self::DOUBTED) !== []) { $out[] = (string) $f; }
        }
        $this->conditions ??= \App\Lib\Harvester\Validators\RequestConditions::of($this->config->schema());
        foreach (\App\Lib\Harvester\Validators\RequestConditions::unknown($row->data, (array) ($row->provenance['flags'] ?? []), $this->conditions) as $f) {
            if (!in_array($f, $out, true)) { $out[] = $f; }
        }
        return $out;
    }

    private function nameOf(Row $row): string
    {
        return $this->identityField !== null && is_scalar($row->data[$this->identityField] ?? null) ? trim((string) $row->data[$this->identityField]) : '';
    }

    /**
     * The link to its own page of an entry whose only empty required column is its name, when
     * leads are on and the entry was not read on its own page: '' otherwise.
     *
     * @param list<string> $empty the required columns the row lacks
     */
    private function namelessLink(Row $row, array $empty, array $meta): string
    {
        if ($this->leads === null || $empty !== [$this->identityField] || in_array((string) ($meta['source'] ?? ''), ['followed', 'maps'], true)) { return ''; }
        $own = $this->entityLink !== null && is_string($row->data[$this->entityLink] ?? null) ? trim($row->data[$this->entityLink]) : '';
        $detail = trim((string) ($row->provenance['detail_url'] ?? ''));
        foreach ([$own, $detail] as $u) {
            if (preg_match('#^https?://#i', $u) === 1 && rtrim($u, '/') !== rtrim((string) ($meta['url'] ?? ''), '/')) { return $u; }
        }
        return '';
    }

    /**
     * Where a lead's follow-up link came from (Discoverer::followStep reads it with the page):
     * FOLLOW_OWN, the entry's own-page column; FOLLOW_CARD, its card's detail link on the listing.
     */
    private static function linkOrigin(string $link, string $own): string
    {
        return $link !== '' && rtrim($link, '/') === rtrim($own, '/') ? self::FOLLOW_OWN : self::FOLLOW_CARD;
    }

    /** A follow-up by the entry's own-page column: the page read is the entry's own page. */
    public const FOLLOW_OWN = 'own';
    /** A follow-up by a listing card's detail link (or, FOLLOW_SEARCH, a search result naming it): the page may be another kind's. */
    public const FOLLOW_CARD = 'card';
    public const FOLLOW_SEARCH = 'search';

    /** A lead kept (and queued to be followed), or the earlier lead of another source it corroborates. */
    private function lead(Row $row, array $meta, string $nameless = ''): ?Row
    {
        $own = $this->entityLink !== null && is_string($row->data[$this->entityLink] ?? null) ? trim($row->data[$this->entityLink]) : '';
        if ($nameless !== '') {
            // No name: known by its own link, settled only by its own page.
            $this->leads->add($row, $nameless, (string) (parse_url((string) ($meta['url'] ?? ''), PHP_URL_HOST) ?: ''), (string) ($meta['url'] ?? ''), $nameless, false);
            $this->leadFollows[] = ['name' => $nameless, 'link' => $nameless, 'origin' => self::linkOrigin($nameless, $own)] + $this->ownHostsOf();
            return null;
        }
        $url = (string) ($meta['url'] ?? '');
        $detail = trim((string) ($row->provenance['detail_url'] ?? ''));
        $link = $detail !== '' && rtrim($detail, '/') !== rtrim($url, '/') && preg_match('#^https?://#i', $detail) === 1 ? $detail : '';
        $link = $link !== '' ? $link : (preg_match('#^https?://#i', $own) === 1 ? $own : '');
        // An entry whose requested range is unknown is settled by its own page only, never by a second mention.
        $earlier = $this->leads->add($row, $this->nameOf($row), (string) (parse_url($url, PHP_URL_HOST) ?: ''), $url, $link, $this->rangeUnknown($row) === []);
        if ($earlier === null) {
            $this->leadFollows[] = ['name' => $this->nameOf($row), 'link' => $link, 'origin' => self::linkOrigin($link, $own)] + $this->ownHostsOf()
                + \App\Lib\Harvester\Discovery\BuyerSources::leadEvidence($row->provenance, $url);
        } else {
            $earlier->dedupKey = $earlier->dedupKey !== '' ? $earlier->dedupKey : $row->dedupKey;
        }
        return $earlier;
    }

    /**
     * The deterministic gate and dedup before any LLM: validated rows, steering hard rules,
     * the escalation decision. The page's own duplicates (by the entity resolver's keys, the
     * user's dedup key among them) fold into one candidate. A row the sink already holds is
     * handed over as a sighting only (no judge, no enrichment): the sink's owner merges it.
     *
     * @return array{gated: ?list<array{row:Row, escalate:bool, dups?:list<Row>}>, merged:int, touched:list<string>}
     *         the candidates (null when the sink answered 'halted'), the sightings merged and their detail links
     */
    private function gated(array $candidates, array $meta): array
    {
        $gated = [];
        $merged = 0;
        $touched = [];
        $batchSeen = [];
        /** @var array<int, list<string>> gated index => its card links (EntityIndex::cardLinks) */
        $pageCards = [];
        $pageHost = ($meta['source'] ?? '') === 'extract' ? (string) (parse_url((string) ($meta['url'] ?? ''), PHP_URL_HOST) ?: '') : '';
        $pageEntities = new EntityResolver($this->config->schema(),
            Normalizer::forLocation($this->config->sources()['serp_location'] ?? null, $pageHost !== '' ? [$pageHost] : []),
            EntityResolver::dedupSpecFor($this->config->dedupKey(), $this->config->dedupKeyUserSet(), $this->config->schema()),
            $this->config->dedupKeyUserSet());
        // What the page itself shows: the countries it places itself in (a phone never takes the
        // search's country against them), and its text, which every value read from it must be found in.
        $pageText = is_string($meta['page_text'] ?? null) ? $meta['page_text'] : '';
        $pageCountries = $pageText !== '' ? PageLocation::countriesOf($pageText) : [];
        [$notOwn, $notEntities, $practice] = $this->attributed($candidates, $meta, $pageText);
        $own = $this->ownPage($candidates, $meta);
        // List values the page shows cut short (et al., +3 more, every entry's list at one small length): incomplete.
        $cut = $own === null && ($meta['source'] ?? '') !== 'followed'
            ? ListCompleteness::truncated(array_map(static fn(array $c): array => (array) ($c['data'] ?? []), array_values($candidates)), $this->types, $this->identityField,
                Normalizer::localityFieldNames($this->config->schema()))
            : [];
        $candIndex = array_flip(array_keys($candidates));
        // How many of the page's entries carry each name: a name copying another value needs two writings per entry.
        $names = [];
        foreach ($candidates as $c) {
            $n = $this->identityField !== null && is_scalar($c['data'][$this->identityField] ?? null) ? IdentityTokens::fold((string) $c['data'][$this->identityField]) : '';
            if ($n !== '') { $names[$n] = ($names[$n] ?? 0) + 1; }
        }
        $invented = 0;
        // The rows are users or buyers of the request's subject (buyer_sources): a quote naming one that the page does not
        // hold is no evidence, and on a seller's customer page the seller itself is never a row.
        [$quotesGone, $sellerOwn] = [0, 0];
        $vendor = is_string($meta['vendor'] ?? null) ? $meta['vendor'] : '';
        // What the page says of each entry (kind_qualifier, parked): a short snippet where it names it, for the row-kind check to
        // judge a row whose values show only an acronym. From the page in hand: no extra read.
        $entryPage = $pageText !== '' && $this->identityField !== null && \App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Judge\KindCheck::QUALIFIER_SWITCH)
            ? \App\Lib\Harvester\Read\EntryText::plain($pageText) : '';
        foreach ($candidates as $i => $cand) {
            if (isset($notEntities[$i])) { continue; }
            if ($vendor !== '' && \App\Lib\Harvester\Discovery\BuyerSources::isVendor((array) ($cand['data'] ?? []), $vendor, $this->identityField)) {
                $sellerOwn++;
                continue;
            }
            if ($pageText !== '' && is_string($cand['provenance']['relation_quote'] ?? null)
                && !\App\Lib\Harvester\Discovery\BuyerSources::onPage($cand['provenance']['relation_quote'], $pageText)) {
                unset($cand['provenance']['relation_quote']);
                $quotesGone++;
            }
            if ($entryPage !== '' && is_scalar($cand['data'][$this->identityField] ?? null)
                && ($snippet = \App\Lib\Harvester\Read\EntryText::of((string) $cand['data'][$this->identityField], $entryPage)) !== '') {
                $cand['provenance']['entry_text'] = $snippet;
            }
            // A lead followed to its own page keeps the words of the listing that named it a user, with that listing.
            if (!isset($cand['provenance']['relation_quote']) && is_string($meta['evidence']['quote'] ?? null) && trim($meta['evidence']['quote']) !== '') {
                $cand['provenance']['relation_quote'] = trim($meta['evidence']['quote']);
                $cand['provenance']['relation_quote_url'] = (string) ($meta['evidence']['url'] ?? '');
            }
            foreach (array_keys($notOwn[$i] ?? []) as $f) { unset($cand['data'][$f]); }
            // A link the reader gave that is not on the page it read (Read\LinkEvidence) is never followed nor kept.
            if ($pageText !== '' && \App\Lib\Harvester\Strictness::on('page_links') && self::readerWrote($cand['provenance'])) {
                [$cand, $gone] = $this->linksOnPage($cand, $pageText, (string) ($meta['url'] ?? ''));
                $invented += $gone;
            }
            // A region that only restates the request's scope, or a year copied from the one date the page shows: no fact.
            foreach (array_keys(\App\Lib\Harvester\Read\DerivedValues::of((array) $cand['data'], $this->types, $pageText, $this->config->objective())) as $f) { unset($cand['data'][$f]); }
            // A name that only copies another of its values (a journal given as a paper's title) is unknown, not that value.
            $folded = $this->identityField !== null && is_scalar($cand['data'][$this->identityField] ?? null) ? IdentityTokens::fold((string) $cand['data'][$this->identityField]) : '';
            if (($echo = \App\Lib\Harvester\Read\IdentityEcho::of((array) $cand['data'], $this->identityField, $pageText, $names[$folded] ?? 1)) !== null) {
                $cand['provenance']['identity_echo'] = ['field' => $echo, 'value' => (string) $cand['data'][$this->identityField]];
                unset($cand['data'][$this->identityField]);
            }
            // An entry of another document's reference list is a citation: a lead to its own page, never a row of this page.
            if (\App\Lib\Harvester\Strictness::on('leads') && \App\Lib\Harvester\Read\Citations::cited((array) $cand['data'], $this->identityField, $pageText)) {
                $cand['provenance']['citation'] = true;
            }
            $read = $cand['data'];
            $cand['data'] = $this->withPageBasis($this->withEntityLink($cand, $pageText, $own), $pageText);
            if ($pageCountries !== [] && !isset($cand['provenance']['page_countries'])) { $cand['provenance']['page_countries'] = $pageCountries; }
            $row = $this->normalizer->normalize($cand['data'], $cand['provenance']);
            // A phone or email the page shows with a mask glued to it ("+21252220" of "+21252220xxxx": the reader took its visible
            // part) is no value either (Validators\MaskedValue::maskedOnPage).
            if ($pageText !== '' && \App\Lib\Harvester\Strictness::on('masked_value')) {
                foreach ($row->data as $f => $v) {
                    if (!in_array($this->types[$f] ?? '', ['phone', 'email'], true) || !is_scalar($read[$f] ?? null)) { continue; }
                    if (MaskedValue::maskedOnPage((string) $read[$f], $pageText)) {
                        $row->provenance['masked'][$f] = ['value' => (string) $read[$f], 'why' => MaskedValue::MASK_RUN];
                        unset($row->data[$f]);
                    }
                }
            }
            // What the page masks (Validators\MaskedValue): counted for its host. A row the masks leave with nothing but its
            // name is no row and no lead: stored cut like one whose name is masked.
            $this->pageRowsRead++;
            if (!empty($row->provenance['masked'])) {
                $this->pageRowsMasked++;
                if (empty($row->provenance['masked_identity']) && $this->onlyIdentity($row)) { $row->provenance['masked_name_only'] = true; }
            }
            // A practice's own contact on its own page: kept on each practitioner, flagged (no merge key).
            foreach (array_intersect(array_keys($practice[$i] ?? []), array_keys($row->data)) as $f) {
                $row->provenance['flags'][$f] = array_values(array_unique([...(array) ($row->provenance['flags'][$f] ?? []), Attribution::PRACTICE]));
            }
            $untraced = Traceability::untraced($read, $this->types, $this->identityField, $pageText) ?? [];
            // A date is its entry's only when the page shows it as a date next to the entry's name.
            $named = $this->identityField !== null && is_scalar($cand['data'][$this->identityField] ?? null) ? (string) $cand['data'][$this->identityField] : '';
            // On the entry's own page, read for it alone (the entry is the page), its published date is its publication date.
            $pageDated = $own !== null ? \App\Lib\Harvester\Validators\PublicationDates::columns($this->types, $this->config->objective()) : [];
            $untraced = array_values(array_unique([...$untraced, ...RangeEvidence::untracedDates($cand['data'], $this->types, $named, $pageText !== '' ? $pageText : null, false, $pageDated),
                ...$this->uncountedCounts($row->data, $named, $pageText, $own !== null)]));
            foreach (array_intersect($cut[$candIndex[$i]] ?? [], array_keys($row->data)) as $f) {
                $row->provenance['flags'][$f] = array_values(array_unique([...(array) ($row->provenance['flags'][$f] ?? []), ListCompleteness::FLAG]));
            }
            foreach (array_intersect($untraced, array_keys($row->data)) as $f) {
                $row->provenance['flags'][$f] = array_values(array_unique([...(array) ($row->provenance['flags'][$f] ?? []), Traceability::FLAG]));
            }
            $exact = md5((string) json_encode($row->data));
            if ($row->dedupKey === '' || isset($batchSeen[$exact]) || $this->sink->isExcluded($row->dedupKey)) {
                continue;
            }
            $decision = $this->gate->assess($row);
            if (!$decision->keep) {
                // No name left at all, its own page linked: a lead that page completes.
                if (isset($row->provenance['identity_echo']) && ($link = $this->namelessLink($row, [$this->identityField], $meta)) !== '') {
                    $this->lead($row, $meta, $link);
                }
                continue;
            }
            $batchSeen[$exact] = true;
            // The page's own duplicates are found on the values its text shows only, and on the
            // link its card gives to the entry's own page (one name read twice from one page).
            $cards = EntityIndex::cardLinks([['url' => (string) ($meta['url'] ?? ''), 'detail_url' => (string) ($row->provenance['detail_url'] ?? '')]]);
            $m = $pageEntities->match(self::verified($row), null, [], [], [], [], $cards);
            // A search for one item's offers: a seller's offer in another condition is another item, never the same entry (PassRowWriter too).
            if ($m->kind === MatchResult::MERGE && is_array($this->config->sources()['item'] ?? null)
                && \App\Lib\Harvester\Entity\ItemQualifiers::conditionsOf($row->data, $this->config->objective(), $this->identityField)
                    !== \App\Lib\Harvester\Entity\ItemQualifiers::conditionsOf($gated[(int) $m->rowId]['row']->data, $this->config->objective(), $this->identityField)) {
                $m = MatchResult::new();
            }
            if ($m->kind === MatchResult::MERGE) {
                $into = $gated[(int) $m->rowId]['row'];
                self::fold($into, $row);
                $pageCards[(int) $m->rowId] = array_values(array_unique([...($pageCards[(int) $m->rowId] ?? []), ...$cards]));
                $pageEntities->add((string) $m->rowId, self::verified($into), [], [], [], [], $pageCards[(int) $m->rowId]);
                // Handed over after the candidate as a sighting, so a value that conflicts with
                // the candidate's is still recorded in the row's field sources.
                $gated[(int) $m->rowId]['dups'][] = $row;
                continue;
            }
            if ($this->sink->exists($row->dedupKey)) {
                $sighted = $this->sink->upsert($row, $this->runId);
                if ($sighted === 'halted') {
                    $this->scheduler->halt();
                    return ['gated' => null, 'merged' => $merged, 'touched' => $touched];
                }
                if ($sighted === 'merged') {
                    $merged++;
                    if (!empty($row->provenance['detail_url'])) { $touched[] = (string) $row->provenance['detail_url']; }
                }
                continue;
            }
            $pageCards[count($gated)] = $cards;
            $pageEntities->add((string) count($gated), self::verified($row), [], [], [], [], $cards);
            $gated[] = ['row' => $row, 'escalate' => $decision->escalate];
        }
        if ($sellerOwn > 0) {
            $this->events->notice('The seller ' . $vendor . ' is a source of its customers here, never a row: its own entry on its page ' . Cursor::hostOf((string) ($meta['url'] ?? '')) . ' left out');
        }
        if ($quotesGone > 0) {
            $this->events->notice($quotesGone . ' ' . ($quotesGone === 1 ? 'quote' : 'quotes') . ' the reader gave as evidence of a user on ' . Cursor::hostOf((string) ($meta['url'] ?? ''))
                . ($quotesGone === 1 ? ' is' : ' are') . ' not on the page it read: no evidence');
        }
        if ($invented > 0) {
            // Said, never silent: the reader gave links the page does not hold.
            $this->events->notice($invented . ' ' . ($invented === 1 ? 'link' : 'links') . ' the reader gave for entries of ' . Cursor::hostOf((string) ($meta['url'] ?? ''))
                . ($invented === 1 ? ' is' : ' are') . ' not on the page it read: left out, never followed');
        }
        return ['gated' => $gated, 'merged' => $merged, 'touched' => $touched];
    }

    /**
     * $cand with the links the page does not hold left out (Read\LinkEvidence): its own page's link (provenance.detail_url)
     * and its link columns' values (a website compared by host). Each noted in provenance.invented_links.
     * @param array{data: array<string, mixed>, provenance: array<string, mixed>} $cand
     * @return array{0: array{data: array<string, mixed>, provenance: array<string, mixed>}, 1: int} the candidate, the links left out
     */
    private function linksOnPage(array $cand, string $pageText, string $pageUrl): array
    {
        $gone = 0;
        $detail = trim((string) ($cand['provenance']['detail_url'] ?? ''));
        if ($detail !== '' && !\App\Lib\Harvester\Read\LinkEvidence::onPage($detail, $pageText, $pageUrl)) {
            $cand['provenance']['invented_links'][] = $detail;
            unset($cand['provenance']['detail_url']);
            $gone++;
        }
        $websites = Normalizer::websiteFieldNames($this->config->schema());
        foreach ($this->types as $f => $type) {
            if ($type !== 'url' || !is_scalar($cand['data'][$f] ?? null) || trim((string) $cand['data'][$f]) === '') { continue; }
            $v = trim((string) $cand['data'][$f]);
            if (!\App\Lib\Harvester\Read\LinkEvidence::onPage($v, $pageText, $pageUrl, in_array($f, $websites, true))) {
                $cand['provenance']['invented_links'][] = $v;
                unset($cand['data'][$f]);
                $gone++;
            }
        }
        return [$cand, $gone];
    }

    /**
     * The entry's values are a reader's writing (an LLM read of the page: "markdown-llm", "html-llm"...), not taken from the
     * page's structure by a recipe or its structured data, which give the links the page carries by construction.
     * @param array<string, mixed> $provenance
     */
    private static function readerWrote(array $provenance): bool
    {
        $via = strtolower((string) ($provenance['via'] ?? ''));
        return str_contains($via, 'llm') && !str_contains($via, 'recipe');
    }

    /** The row holds a value in its identity column alone. */
    private function onlyIdentity(Row $row): bool
    {
        foreach ($row->data as $f => $v) {
            if ($f === $this->identityField) { continue; }
            if ($v !== null && $v !== '' && $v !== []) { return false; }
        }
        return $this->identityField !== null && isset($row->data[$this->identityField]);
    }

    /**
     * A price read as its amount alone that the page writes only with a recurrence or an instalment
     * next to it ("30.55" of "Starts at $30.55/mo for 36 months"): the page's own writing of it is
     * given to the row normaliser, which keeps such a price out of a plain price column
     * (Validators\PriceBasis::onPage). A price the page also writes plainly, or one the request or
     * the column asks on that basis (a rent, a monthly price), is left as read.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function withPageBasis(array $data, string $pageText): array
    {
        if ($pageText === '') { return $data; }
        foreach ($this->types as $f => $type) {
            $v = $data[$f] ?? null;
            if (strtolower((string) $type) !== 'price' || !is_scalar($v) || trim((string) $v) === '' || PriceBasis::recurring((string) $v) !== null
                || PriceBasis::asks($this->config->objective(), (string) $f)) { continue; }
            $shown = PriceBasis::onPage((string) $v, $pageText);
            if ($shown !== null) { $data[$f] = $shown['written']; }
        }
        return $data;
    }

    /**
     * The count columns (subscriber_count: Validators\RangeEvidence::countedWords) whose value the
     * page does not show with the word for what it counts next to the entry (a video card's views
     * beside its channel's name): kept, flagged unverified, and never a range's confirmation.
     *
     * @param array<string,mixed> $values
     * @return list<string>
     */
    private function uncountedCounts(array $values, string $named, string $pageText, bool $ownPage): array
    {
        if ($pageText === '' || ($named === '' && !$ownPage)) { return []; }
        $out = [];
        foreach ($this->types as $f => $type) {
            $v = $values[$f] ?? null;
            if (!is_scalar($v) || trim((string) $v) === '' || !RangeEvidence::isCount($type) || RangeEvidence::countedWords($f) === []) { continue; }
            if (!RangeEvidence::shown($type, (string) $v, $named, $pageText, $ownPage, $f)) { $out[] = $f; }
        }
        return $out;
    }

    /**
     * The page itself as the entry's own page: the one entry a page gives, when the search says
     * what one row is (as the discoverer reads such a page), and the entry names no other page.
     * A followed page is the entry's own only when it was followed by the entry's own-page column,
     * or its address names the entry (EntityLink::addressed): a lead's card link or a search
     * result may be a page of another kind (a video, for a channel), as is a page a list of
     * another kind handed on. The name in the address is no proof on a host the listing that
     * handed the lead on shows is not where such entries' own pages live (own_hosts: ownLinkHosts).
     */
    private function ownPage(array $candidates, array $meta): ?string
    {
        $url = (string) ($meta['url'] ?? '');
        if ($this->entityLink === null || $this->entityType === '' || count($candidates) !== 1 || preg_match('#^https?://#i', $url) !== 1) { return null; }
        $cand = $candidates[array_key_first($candidates)];
        $detail = trim((string) ($cand['provenance']['detail_url'] ?? ''));
        if ($detail !== '' && rtrim($detail, '/') !== rtrim($url, '/')) { return null; }
        if (!$this->followedElsewhere($meta) || !\App\Lib\Harvester\Strictness::on('entity_kind')) { return $url; }
        $data = (array) ($cand['data'] ?? []);
        $names = array_values(array_filter([$this->identityField !== null && is_scalar($data[$this->identityField] ?? null) ? (string) $data[$this->identityField] : '',
            is_string($meta['lead'] ?? null) ? $meta['lead'] : ''], static fn(string $n): bool => trim($n) !== ''));
        // The listing that handed the lead on shows its other entries' own pages on other hosts than
        // this one: an address spelling the entry's name here is a third party's page about it (a
        // profile on a statistics site), no proof. An identifier it holds (a DOI) still is.
        $ownHosts = array_values(array_filter((array) ($meta['own_hosts'] ?? []), 'is_string'));
        if ($ownHosts !== [] && !in_array(self::bareHost($url), $ownHosts, true)) { $names = []; }
        return EntityLink::addressed($url, $names, $data, $this->types) ? $url : null;
    }

    /** A followed page that was not reached by the entry's own-page column (Discoverer::followStep's follow_origin). */
    private function followedElsewhere(array $meta): bool
    {
        return ($meta['source'] ?? '') === 'followed' && ($meta['follow_origin'] ?? '') !== self::FOLLOW_OWN;
    }

    /**
     * The entry's link to its own page (Read\EntityLink) when the reader left it empty: the page
     * itself when it is the entry's own, or the entry's detail link when the page's link list
     * labels it with the entry's name.
     */
    private function withEntityLink(array $cand, string $pageText, ?string $own): array
    {
        $data = (array) ($cand['data'] ?? []);
        $f = $this->entityLink;
        if ($f === null || trim((string) (is_scalar($data[$f] ?? null) ? $data[$f] : '')) !== '') { return $data; }
        if ($own !== null) {
            $data[$f] = $own;
            return $data;
        }
        $detail = trim((string) ($cand['provenance']['detail_url'] ?? ''));
        $name = $this->identityField !== null && is_scalar($data[$this->identityField] ?? null) ? (string) $data[$this->identityField] : '';
        if ($detail !== '' && EntityLink::labelled($detail, $name, $pageText)) { $data[$f] = $detail; }
        return $data;
    }

    /**
     * Whose a listing page's values are (Attribution\Attribution). On a page of several
     * entries: an entry named as the page's own label, or only with words of one of its labels,
     * is no entity unless the page shows it in its body or its block shows its values; a contact value the site shows as its own (on a page that is not the
     * entry's own site), or one outside the entry's own block, is not the entry's. On any listing
     * page of a host, a value the host showed as its own earlier is no entry's either. What was
     * not kept is noted per host (SiteContacts).
     *
     * @return array{0: array<int, array<string,string>>, 1: array<int,string>, 2: array<int, array<string,true>>} candidate index =>
     *         field => reason, candidate index => why it is no entity, and candidate index => the fields kept as its practice's contact
     */
    private function attributed(array $candidates, array $meta, string $pageText): array
    {
        $url = (string) ($meta['url'] ?? '');
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');
        $id = $this->identityField;
        $types = $this->contactTypes;
        if ($candidates !== [] && $id !== null && $pageText !== '' && $this->followedElsewhere($meta) && \App\Lib\Harvester\Strictness::on('attribution')) {
            return [$this->confirmedOnPage($candidates, $meta, $pageText), [], []];
        }
        if ($candidates === [] || ($meta['source'] ?? '') !== 'extract' || $host === '' || $id === null || !\App\Lib\Harvester\Strictness::on('attribution')) {
            return [[], [], []];
        }
        $entities = [];
        $names = [];
        foreach ($candidates as $i => $c) {
            $entities[$i] = is_array($c['data'] ?? null) ? $c['data'] : [];
            $names[$i] = is_scalar($entities[$i][$id] ?? null) ? trim((string) $entities[$i][$id]) : '';
        }
        $verdicts = [];
        $notEntities = [];
        $page = $pageText !== '' ? PageLayout::of($pageText, $url) : null;
        if ($page !== null && count($entities) >= 2) {
            $verdicts = Attribution::listingVerdicts($page, $entities, $types, $id, $host);
            $nameList = array_values(array_filter($names, static fn(string $n): bool => $n !== ''));
            foreach ($names as $i => $n) {
                $why = $n !== '' ? Attribution::notAnEntity($n, $page, in_array(Attribution::OWN, $verdicts[$i] ?? [], true), $nameList) : null;
                if ($why !== null) { $notEntities[$i] = $why; }
            }
        } elseif ($page !== null) {
            $practiceSite = Attribution::practicePage($page, $host, array_values(array_filter($names)), Attribution::websitesOf($entities, $types))
                || ($this->siteContacts?->isPracticeHost($page->host()) ?? false);
            foreach ($entities as $i => $e) { $verdicts[$i] = Attribution::singleVerdicts($page, $e, $types, $names[$i] !== '' ? [$names[$i]] : [], $host, $practiceSite); }
        }
        if ($page !== null && count($entities) >= 2 && Attribution::practicePage($page, $host, array_values(array_filter($names)), Attribution::websitesOf($entities, $types))) {
            $this->siteContacts?->notePracticeHost($page->host());
        }
        // A value the host showed as its own elsewhere is no entry's, unless this page shows it in
        // the entry's own block (then the host's memory of it is wrong: forgotten).
        $notOwn = [];
        $practice = [];
        foreach ($entities as $i => $e) {
            if (isset($notEntities[$i])) { continue; }
            foreach ($e as $f => $v) {
                $type = $types[$f] ?? '';
                if ((string) $f === $id || $type === '' || !is_scalar($v) || trim((string) $v) === '') { continue; }
                $verdict = $verdicts[$i][$f] ?? Attribution::UNKNOWN;
                if ($verdict === Attribution::PRACTICE) { $practice[$i][(string) $f] = true; continue; }
                $known = $this->siteContacts?->isSiteContact($host, $type, (string) $v) ?? false;
                if ($verdict === Attribution::OWN && $known) {
                    $this->siteContacts->forget($host, $type, (string) $v);
                } elseif ($verdict === Attribution::SITE_CONTACT) {
                    $this->siteContacts?->noteSiteContact($host, $type, (string) $v, $url, $page?->inSiteData($type, (string) $v) ?? false);
                } elseif ($verdict === Attribution::UNKNOWN && $known && !Attribution::ownSiteOf($e, $types, $host, $names[$i])) {
                    $verdict = Attribution::SITE_CONTACT;
                }
                if (in_array($verdict, [Attribution::SITE_CONTACT, Attribution::OUTSIDE_BLOCK], true)) {
                    $notOwn[$i][(string) $f] = $verdict;
                    $this->siteContacts?->noteDropped($host, $verdict);
                }
            }
        }
        foreach ($notEntities as $reason) { $this->siteContacts?->noteDropped($host, $reason); }
        return [$notOwn, $notEntities, $practice];
    }

    /**
     * A page followed by a lead's card link, a search result or a list of another kind gives its
     * entry only the values it shows as the entry's: none when the page names the entry nowhere
     * (Attribution\EntityOnPage, as a detail read's page).
     *
     * @return array<int, array<string,string>> candidate index => field => why the value is not the entry's
     */
    private function confirmedOnPage(array $candidates, array $meta, string $pageText): array
    {
        $page = PageLayout::of($pageText, (string) ($meta['url'] ?? ''));
        $out = [];
        foreach ($candidates as $i => $c) {
            $data = is_array($c['data'] ?? null) ? $c['data'] : [];
            $name = is_scalar($data[$this->identityField] ?? null) ? trim((string) $data[$this->identityField]) : '';
            $values = array_filter(array_diff_key($data, [$this->identityField => true]), static fn($v): bool => is_scalar($v) && trim((string) $v) !== '');
            if ($name === '' || $values === []) { continue; }
            $why = \App\Lib\Harvester\Attribution\EntityOnPage::check($page, $name, $values, $this->contactTypes);
            if ($why !== []) { $out[$i] = $why; }
        }
        return $out;
    }

    /**
     * The LLM judge only applies learned preferences (steering), an explicitly ambiguous source
     * (semantic_filter) or what one row is (the plan's entity type); otherwise the gate's decision stands. Out of time, or a judge
     * failure: the gate's decision stands.
     */
    private function judged(array $gated): array
    {
        if (!$this->useJudge || $gated === [] || $this->scheduler->discoveryOver()) {
            return $gated;
        }
        $rows = array_map(static fn($g) => $g['row'], $gated);
        try {
            $verdicts = $this->judge->judgeBatch($rows, $this->config->objective(), $this->fieldNames, $this->steering->judgeContext(), 20, $this->judgeType);
        } catch (\Throwable $e) {
            $verdicts = [];   // judge failure -> keep the gated rows (degrade to gate-only)
        }
        $kept = [];
        $out = [];
        foreach ($gated as $i => $g) {
            $v = $verdicts[$i] ?? null;
            if ($v !== null && (!$v->onTarget || !$v->plausible)) {
                $out[] = [$g['row'], $v];
                continue; // dropped per learned taste
            }
            if ($v !== null) {
                $g['row']->score = $v->completeness;
                $g['escalate'] = $v->escalate;
            }
            $kept[] = $g;
        }
        $this->events->flushNotices();
        // Said, never silent: rows the gate passed that the row check left out, never stored (the operator's search
        // 52a7da2e03f4deb1 read three rows, stored none and said nothing of why).
        if ($out !== []) { $this->events->notice($this->judgedOutNotice($out, count($gated))); }
        return $kept;
    }

    /** Rows a notice of the row check's names, at most. */
    private const JUDGED_OUT_NAMED = 3;

    /**
     * The rows the row check left out, said: how many of the rows the gate passed, and the first few by name and site, each
     * with what the check found (another kind or another of the request's conditions, or values that look made up) and, when
     * its own values show one, the range of the request it falls outside (a deadline before the day asked).
     *
     * @param list<array{0: Row, 1: \App\Lib\Harvester\Judge\Verdict}> $out
     */
    private function judgedOutNotice(array $out, int $passed): string
    {
        $this->ranges ??= \App\Lib\Harvester\Validators\RequestRanges::of($this->config->objective(), $this->config->schema(), (array) ($this->config->sources()['constraints'] ?? []));
        $types = [];
        foreach ($this->config->schema() as $f) { $types[$f->name] = $f->type; }
        $named = [];
        foreach (array_slice($out, 0, self::JUDGED_OUT_NAMED) as [$row, $v]) {
            $name = $this->nameOf($row);
            $host = (string) (parse_url((string) ($row->provenance['url'] ?? $row->provenance['detail_url'] ?? ''), PHP_URL_HOST) ?: '');
            $why = !$v->plausible ? 'its values look made up' : 'not what the request asks for (another kind, or another of its conditions)';
            $range = \App\Lib\Harvester\Validators\RequestRanges::outside($row->data, $this->ranges, $types);
            if ($range !== null) {
                $why .= ': its ' . $range['field'] . ' "' . mb_substr($range['value'], 0, 40) . '" is outside the range the request names ('
                    . \App\Lib\Harvester\Validators\RequestRanges::describe($this->ranges[$range['field']] ?? []) . ')';
            }
            $named[] = ($name !== '' ? '"' . mb_substr($name, 0, 60) . '"' : 'a row') . ($host !== '' ? ' (' . $host . ')' : '') . ': ' . $why;
        }
        $n = count($out);
        $more = $n - count($named);
        return $n . ' of ' . $passed . ' rows the gate passed were left out by the row check, not stored: ' . implode('; ', $named)
            . ($more > 0 ? '; and ' . $more . ' more' : '') . '.';
    }

    /** A detail page's worst price when the catalog names none (readAhead()). */
    private const READ_AHEAD_WORST = 10;

    /**
     * The parked change parallel_reads: the detail pages the page's escalated rows will be enriched from, read side by
     * side first (RowEnricher::prefetch), at most as many rows as the pass still needs to reach its row target, and not
     * once the credit cap, the discovery deadline or a halt stops the enrichment (escalated() says why, as before). The
     * rows are then enriched one by one, in their order, from those pages: the Log, the stops and the values are as
     * one at a time; only the waiting is shared.
     *
     * @param list<array{row: Row, escalate: bool}> $gated
     */
    private function readAhead(array $gated): void
    {
        if (!\App\Lib\Harvester\Parked::on('parallel_reads') || $this->scheduler->creditsSpent() || $this->scheduler->discoveryOver()
            || $this->scheduler->haltSeen()) {
            return;
        }
        $rows = array_values(array_map(static fn(array $g): Row => $g['row'], array_filter($gated, static fn(array $g): bool => !empty($g['escalate']))));
        $left = $this->scheduler->rowsLeft();
        if ($left !== null) { $rows = array_slice($rows, 0, $left); }
        // No more pages read ahead than the credits left under the cap cover at a page's worst price: a row one at a time
        // would have stopped at the cap reads nothing ahead either (an allowance's guard refuses each read that does not fit).
        $credits = $this->scheduler->creditsLeft();
        if ($credits !== null) {
            $worst = \App\Lib\Harvester\Money\WorstCost::installed()->page('/scrape', ['js' => 1, 'auto_proxy' => 1]) ?? self::READ_AHEAD_WORST;
            $rows = array_slice($rows, 0, (int) floor($credits / max(1, $worst)));
        }
        $this->enricher->prefetch($rows, $this->contactFields, fn(): bool => $this->scheduler->stopNow());
    }

    /**
     * Enrichment for an escalated row, unless the credit cap is met or discovery is over (a note
     * says so). The row is still upserted with its listing fields: enrichment is best-effort.
     */
    private function escalated(Row $row): Row
    {
        if ($this->scheduler->creditsSpent()) {
            $this->events->emit('enrichment paused (budget)');
            return $row;
        }
        if ($this->scheduler->discoveryOver()) {
            if (!$this->timeNoted) { $this->events->emit('enrichment paused (deadline): saving rows as found'); $this->timeNoted = true; }
            return $row;
        }
        $identityVal = '';
        foreach ($this->identityFields as $idf) {
            if (!empty($row->data[$idf->name])) { $identityVal = (string) $row->data[$idf->name]; break; }
        }
        if ($identityVal === '') { $identityVal = (string) ($row->data['name'] ?? ''); }
        $this->events->emit('enriching: ' . $identityVal);
        $row = $this->enricher->enrich($row, $this->contactFields);
        $this->events->flushNotices();
        return $this->normalizer->normalize($row->data, $row->provenance); // deterministic re-validate (no LLM)
    }

    /** @return array<string,mixed> the row's values less those that tell no entity apart: unverified (its page did not show them) or its practice's contact */
    private static function verified(Row $row): array
    {
        $out = $row->data;
        foreach ((array) ($row->provenance['flags'] ?? []) as $field => $flags) {
            if (array_intersect([Traceability::FLAG, Attribution::PRACTICE], (array) $flags) !== []) { unset($out[$field]); }
        }
        return $out;
    }

    /** @return list<string> the required fields the row still misses (post-escalation): it is left out when any */
    private function missingRequired(Row $row): array
    {
        return array_values(array_filter($this->required, static fn(string $rf): bool => empty($row->data[$rf])));
    }

    /**
     * Fold a page's duplicate listing into the candidate it duplicates: its values fill the
     * candidate's empty fields (a stored value always stays) with the flags they were read with
     * (an unverified value stays unverified, and its field missing), and its detail link is kept
     * when the candidate has none.
     */
    private static function fold(Row $into, Row $dup): void
    {
        foreach ($dup->data as $k => $v) {
            $cur = $into->data[$k] ?? null;
            if (($cur === null || $cur === '' || $cur === []) && $v !== null && $v !== '' && $v !== []) {
                $into->data[$k] = $v;
                // The value comes with the flags it was read with (an unverified one stays so).
                if (!empty($dup->provenance['flags'][$k])) { $into->provenance['flags'][$k] = $dup->provenance['flags'][$k]; }
                if (isset($dup->provenance['raw'][$k])) { $into->provenance['raw'][$k] = $dup->provenance['raw'][$k]; }
            }
        }
        $unverified = array_keys(array_filter((array) ($into->provenance['flags'] ?? []), static fn($f): bool => in_array(Traceability::FLAG, (array) $f, true)));
        if (empty($into->provenance['detail_url']) && !empty($dup->provenance['detail_url'])) {
            $into->provenance['detail_url'] = $dup->provenance['detail_url'];
        }
        // A field holding only an unverified value is still missing.
        $into->missingFields = array_values(array_filter($into->missingFields,
            static fn($f) => ($into->data[$f] ?? null) === null || ($into->data[$f] ?? '') === '' || in_array($f, $unverified, true)));
    }
}
