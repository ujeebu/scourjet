<?php
namespace App\Lib\Harvester\Enrich;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{FillStore, Normalizer, SchemaFields};
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Knowledge\HostKnowledge;

/**
 * Which detail pages a search reads, the one answer the search's passes and its estimates share.
 *
 * - **Candidates:** every non-identity field of the schema a page read can give (a url field
 *   only when website-like: no page gives another url field).
 * - **Host fields:** a host's detail-held fields are the candidates its listings leave to its
 *   detail pages, learned by this search's frontier (learn) or known from earlier searches
 *   (HostKnowledge, by field kind), or the fields a host qualified for relinking with once its
 *   rows gained their links; less those its detail pages filled on fewer than MIN_FILL_RATE of
 *   learn_after or more reads (noteYield drops them for this search and the later ones over its
 *   frontier; the host knowledge's yield drops them in any search; the gap fill honours the
 *   drops).
 * - **Backlog:** each round starts with the rows of the hosts this search learned or holds, and
 *   of the known hosts among its frontier's, not read on their detail pages yet.
 * - **Relink:** rows on hosts that need detail reads but lack links to their own pages get them
 *   from saved listing pages (attach, DetailLinker; free), and the listing cursors those rows
 *   came from may read their pages again (relink, read so that entry links are kept).
 *
 * A pass and an estimate go the same way: start() (learning from the stored rows, and the free
 * relink of a new search), then
 * attachBacklog() (the free links of the backlog hosts), then the reads (or their counts).
 *
 * The frontier is this search's (Frontier::fromArray with the search id; a rolled-over one for a
 * search not started yet). HostKnowledge takes its own leaf lock; nothing here takes another.
 */
final class DetailPhase
{
    /** @var list<string> */
    private readonly array $candidates;
    /** @var array<string, list<string>> bare host => field kinds the host knowledge holds for it */
    private array $knownKeys = [];
    /** @var array<string,string> field name => its kind (HostKnowledge::fieldKey) */
    private array $keyOf = [];
    /** @var array<string,true> hosts whose rows were given links from saved copies this pass */
    private array $linked = [];
    /** @var ?callable(string $url): list<string> */
    private $copies;
    /** @var array<string, list<string>> bare host => candidates its detail pages are known not to give */
    private array $barren = [];
    /** @var array<string, list<string>> bare host => fields an estimate's learnFromStored would hold (kept out of the frontier) */
    private array $looked = [];

    /** Fill rate under which a field read on learn_after pages of a host or more is dropped there. */
    public const MIN_FILL_RATE = 0.1;

    /** @param ?callable(string $url): list<string> $copies a listing page's saved copies (null: none) */
    public function __construct(
        private readonly array $schema,
        private readonly Frontier $frontier,
        private readonly ?HostKnowledge $knowledge,
        private readonly int $learnAfter,
        private readonly float $missingShare,
        ?callable $copies = null,
    ) {
        $this->copies = $copies;
        $this->candidates = self::candidateFields($schema);
        foreach ($schema as $f) {
            [$name] = Normalizer::describe($f);
            if ($name !== '') {
                $this->keyOf[$name] = HostKnowledge::fieldKey($f, $schema);
            }
        }
    }

    /**
     * The fields a detail page may be read for: every field but the primary identity (the name
     * the row was stored under), url fields only when website-like. Another identity column (a
     * DOI, an author list) is wanted like any other: the row was stored without it.
     *
     * @return list<string>
     */
    public static function candidateFields(array $schema): array
    {
        return array_values(array_diff(SchemaFields::pageReadable($schema), [Normalizer::identityFieldName($schema)]));
    }

    /** @return list<string> */
    public function candidates(): array
    {
        return $this->candidates;
    }

    /** The host's detail-held fields this search reads there. @return list<string> */
    public function fieldsFor(string $host): array
    {
        $fields = array_merge($this->frontier->detailFields($host), $this->looked[PageLinks::bare($host)] ?? []);
        if ($this->knowledge !== null) {
            $keys = $this->knownKeys[PageLinks::bare($host)] ??= $this->knowledge->detailKeys($host);
            foreach ($this->keyOf as $name => $key) {
                if (in_array($key, $keys, true)) { $fields[] = $name; }
            }
        }
        return array_values(array_diff(array_intersect($this->candidates, $fields), $this->dropped($host)));
    }

    /**
     * @return list<string> the fields dropped for the host: its detail pages seldom or never gave
     *         them this search or an earlier one over this frontier, or in the host knowledge
     */
    public function dropped(string $host): array
    {
        return array_values(array_unique(array_merge($this->frontier->droppedFields($host), $this->barren($host))));
    }

    /**
     * The candidates the host's detail pages are known (from earlier searches, in the host
     * knowledge) to seldom or never give: read for the field's kind on learn_after pages or more,
     * filled on fewer than MIN_FILL_RATE of them.
     *
     * @return list<string>
     */
    private function barren(string $host): array
    {
        $host = PageLinks::bare($host);
        if ($this->knowledge === null || $host === '') {
            return [];
        }
        if (!isset($this->barren[$host])) {
            $keys = $this->knowledge->barrenKeys($host, $this->learnAfter, self::MIN_FILL_RATE, Frontier::DROP_TTL);
            $this->barren[$host] = array_values(array_filter($this->candidates, fn(string $f): bool => in_array($this->keyOf[$f] ?? $f, $keys, true)));
        }
        return $this->barren[$host];
    }

    /**
     * Which entries link their own page: a detail link counts only when it is not the page the
     * entry was listed on and no other entry of the host shares it (a link to the listing
     * itself, or one page every entry links, is no entry's own page).
     *
     * @param list<array{0:string, 1:?string}> $pairs per entry: the page it was listed on, its detail link
     * @return list<bool>
     */
    public static function ownPageLinks(array $pairs): array
    {
        $seen = [];
        foreach ($pairs as [, $detail]) {
            if ($detail !== null && $detail !== '') {
                $k = PageLinks::canonical($detail);
                $seen[$k] = ($seen[$k] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($pairs as [$source, $detail]) {
            $k = $detail !== null && $detail !== '' ? PageLinks::canonical($detail) : null;
            $out[] = $k !== null && $k !== PageLinks::canonical($source) && $seen[$k] === 1;
        }
        return $out;
    }

    /** @return callable(string):list<string> dropped(), for the gap fill */
    public function drops(): callable
    {
        return fn(string $host): array => $this->dropped($host);
    }

    /** @return list<string> the bare hosts a round's backlog reads: learned this search, and known ones among the frontier's */
    public function backlogHosts(): array
    {
        $hosts = array_merge($this->frontier->detailHosts(), array_map('strval', array_keys(array_filter($this->looked))));
        if ($this->knowledge !== null) {
            $known = array_flip($this->knowledge->detailHosts());
            foreach ($this->frontier->all() as $c) {
                if ($c->host !== '' && isset($known[PageLinks::bare($c->host)])) { $hosts[] = PageLinks::bare($c->host); }
            }
        }
        return array_values(array_unique($hosts));
    }

    /**
     * A listing page's rows teach the frontier which candidates the host leaves to its detail
     * pages; a field learned anew is kept for later searches too (by kind). An entry counts as
     * linking its own page only with a link of its own (ownPageLinks); a candidate the host's
     * detail pages are known not to give is not learned again. A page whose entries link their
     * own pages also makes a host that qualified for relinking hold its fields.
     *
     * @param list<array{data?: array, provenance?: array}> $candidates the page's listing entries
     * @return list<string> the fields learned or held anew
     */
    public function learn(string $host, array $candidates): array
    {
        $before = $this->frontier->detailFields($host);
        $own = self::ownPageLinks(array_map(static fn(array $c): array => [(string) ($c['provenance']['url'] ?? ''),
            isset($c['provenance']['detail_url']) ? (string) $c['provenance']['detail_url'] : null], array_values($candidates)));
        $rows = [];
        foreach (array_values($candidates) as $i => $c) {
            $rows[] = ['fields' => (array) ($c['data'] ?? []), 'detail' => $own[$i]];
        }
        $now = $this->frontier->learnFields($host, $rows, $this->candidates, $this->learnAfter, $this->missingShare);
        $new = array_values(array_diff($now, $before, $this->barren($host)));
        if ($new !== []) {
            $this->knowledge?->noteDetailFields($host, array_values(array_map(fn(string $f): string => $this->keyOf[$f] ?? $f, $new)));
            $this->frontier->noteNoted($host, $new);
        }
        // A page whose entries link their own pages: a host that qualified for relinking holds
        // its fields (for this search only; the knowledge learns what the pages then give).
        $held = array_filter($rows, static fn(array $r): bool => $r['detail']) !== [] ? $this->gainedLinks($host) : [];
        return array_values(array_unique(array_merge($new, $held)));
    }

    /**
     * True once the host's detail pages gave one of its held fields this search: until then a
     * batch of its detail pages is at most learn_after pages, so a field they never give is
     * dropped before more are fetched.
     */
    public function yielded(string $host): bool
    {
        return $this->frontier->detailYielded($host, $this->fieldsFor($host));
    }

    /** The pages a host's detail pages are probed on before they gave anything (learn_after). */
    public function probe(): int
    {
        return max(1, $this->learnAfter);
    }

    /**
     * What the host's detail pages gave per field ($byField: field => [pages read for it, pages
     * that filled it, pages of the others whose read gave a value the checks did not keep]). A
     * field read on learn_after pages or more that filled it on fewer than MIN_FILL_RATE of them
     * is dropped for the host for the rest of the search, and the host knowledge forgets a count
     * of it (two when this search had added it).
     *
     * A page whose read gave a value our checks did not keep (no link of its own, not written on
     * the page) is no proof the host's pages lack the field: the host knowledge is not told about
     * it, and a field dropped while such pages were read this search is not forgotten there, so a
     * later search (or a later engine that takes the value) reads those pages again.
     *
     * @param array<string, array{0:int, 1:int, 2?:int}> $byField
     * @return list<string> the fields dropped now
     */
    public function noteYield(string $host, array $byField): array
    {
        $byKey = [];
        $h = PageLinks::bare($host);
        foreach ($byField as $f => $counts) {
            [$reads, $filled] = $counts;
            $refused = min((int) $reads, (int) ($counts[2] ?? 0));
            $this->refusedOn[$h][$f] = ($this->refusedOn[$h][$f] ?? 0) + $refused;
            $k = $this->keyOf[$f] ?? $f;
            $byKey[$k] = [($byKey[$k][0] ?? 0) + $reads - $refused, ($byKey[$k][1] ?? 0) + $filled];
        }
        $byKey = array_filter($byKey, static fn(array $c): bool => $c[0] > 0 || $c[1] > 0);
        if ($byKey !== []) { $this->knowledge?->noteDetailYield($host, $byKey); }
        $dropped = $this->frontier->noteDetailYield($host, $byField, $this->learnAfter, self::MIN_FILL_RATE);
        if ($dropped !== []) {
            $forget = [];
            foreach ($dropped as $f) {
                if (($this->refusedOn[$h][$f] ?? 0) > 0) { continue; }   // our own reading, not the host
                $k = $this->keyOf[$f] ?? $f;
                $forget[$k] = max($forget[$k] ?? 0, in_array($f, $this->frontier->notedFields($host), true) ? 2 : 1);
            }
            if ($forget !== []) { $this->knowledge?->forgetCounts($host, $forget); }
        }
        return $dropped;
    }

    /**
     * The rows' own pages on $host the enrichment read this search, as evidence of what the host's detail pages hold
     * (the parked change enrichment_evidence; $byField: field => [pages read for it, pages that gave it]): counted
     * toward the host's yield like the detail reads' own, so a field those pages never gave is dropped without reading
     * them again with the LLM. This search's only: the host knowledge keeps what the detail reads learn, not this.
     *
     * @param array<string, array{0:int, 1:int}> $byField
     * @return list<string> the fields dropped now
     */
    public function noteEnrichment(string $host, array $byField): array
    {
        $byField = array_intersect_key($byField, array_flip($this->fieldsFor($host)));
        return $byField === [] ? [] : $this->frontier->noteDetailYield($host, $byField, $this->learnAfter, self::MIN_FILL_RATE);
    }

    /** @var array<string, array<string,int>> bare host => field => pages this search whose read gave a value the checks did not keep */
    private array $refusedOn = [];

    /**
     * The listing hosts whose rows need links to their own pages for detail reads (see
     * needingLinks), with what is known: hosts this search learned, hosts read again for links
     * before, and hosts the knowledge holds. Each host is noted with the fields it qualified
     * with, which it holds on its detail pages once its rows gain their links (gainedLinks).
     *
     * @param list<DatasetRow> $rows
     * @return array<string, array{rows:int, unlinked:int, share:float}>
     */
    public function hostsNeedingLinks(array $rows): array
    {
        $known = array_fill_keys(array_merge($this->frontier->detailHosts(), array_map('strval', array_keys(array_filter($this->looked))),
            $this->frontier->relinkedHosts(), $this->knowledge?->detailHosts() ?? []), true);
        $out = [];
        foreach ($this->needingLinks($rows, $known) as $host => $need) {
            $this->frontier->noteRelinkFields($host, array_values(array_unique(array_merge($need['fields'], isset($known[$host]) ? $this->fieldsFor($host) : []))));
            $out[$host] = ['rows' => $need['rows'], 'unlinked' => $need['unlinked'], 'share' => $need['share']];
        }
        return $out;
    }

    /**
     * The host's rows gained links to their own pages (from saved copies, or a listing page read
     * with them): a host that qualified for relinking holds the fields it qualified with.
     *
     * @return list<string> the fields held anew
     */
    public function gainedLinks(string $host): array
    {
        return array_values(array_intersect($this->frontier->holdRelinkFields($host), $this->candidates));
    }

    /**
     * A pass's free start: the stored rows teach which hosts hold which fields on their detail
     * pages (learnFromStored); for a new search (Find more) the rows on the hosts that need links
     * then get them from the listing pages' saved copies, written through $store when given (a pass), else only in
     * the returned rows (an estimate).
     *
     * @param list<DatasetRow> $rows
     * @return array{rows: list<DatasetRow>, attached: array<string,int>, learned: array<string, list<string>>}
     */
    public function start(array $rows, ?FillStore $store = null): array
    {
        $learned = $this->learnFromStored($rows, $store !== null);
        $attached = [];
        if ($this->frontier->rolledOver && $this->candidates !== []) {
            foreach (array_keys($this->hostsNeedingLinks($rows)) as $h) {
                [$rows, $attached[(string) $h]] = $this->attach($rows, (string) $h, $store);
            }
        }
        return ['rows' => $rows, 'attached' => array_filter($attached), 'learned' => $learned];
    }

    /**
     * The listing learning rule applied to the dataset's stored rows: a host with at least
     * learn_after stored rows, at least missing_share of them linking their own page there (a
     * link of its own: ownPageLinks) and at least missing_share lacking a candidate holds that
     * candidate on its detail pages for the search (the host knowledge counts it, as for a
     * listing's rows), so its rows enter the backlog. A candidate the host's detail pages are
     * known not to give (dropped, here or in the host knowledge) is not held again, and a row
     * whose detail page was already read for it (by the detail phase or the gap fill) does not
     * count as lacking it.
     *
     * @param list<DatasetRow> $rows
     * @param bool $note tell the host knowledge (a pass; an estimate only looks)
     * @return array<string, list<string>> host => the fields held anew
     */
    public function learnFromStored(array $rows, bool $note = true): array
    {
        $t = [];
        foreach ($rows as $row) {
            $host = RowPages::listingHostOf($row);
            if ($host === null || $row->reviewState === 'cut') {
                continue;
            }
            $t[$host] ??= ['rows' => 0, 'pairs' => [], 'missing' => []];
            $t[$host]['rows']++;
            $link = RowPages::detailLinkOn($row, $this->schema, $host);
            $t[$host]['pairs'][] = [(string) ($row->source['url'] ?? ''), $link];
            $tried = AttemptRecord::of($row);
            foreach ($this->candidates as $f) {
                // A row whose detail page was read for the field already says nothing new about
                // it: a detail read, or a gap fill read of a linked row (the gap fill reads the
                // row's detail page first; earlier builds recorded that only as a fill read).
                $read = isset($tried[$f][AttemptRecord::DETAIL][AttemptRecord::READ])
                    || ($link !== null && isset($tried[$f][AttemptRecord::FILL][AttemptRecord::READ]));
                $t[$host]['missing'][$f] = ($t[$host]['missing'][$f] ?? 0) + (RowPages::isEmpty($row->fields[$f] ?? null) && !$read ? 1 : 0);
            }
        }
        $out = [];
        foreach ($t as $host => $h) {
            $linked = count(array_filter(self::ownPageLinks($h['pairs'])));
            if ($h['rows'] < max(1, $this->learnAfter) || $linked / $h['rows'] < $this->missingShare) {
                continue;
            }
            $fields = array_values(array_diff(array_map('strval', array_keys(array_filter($h['missing'], fn(int $n): bool => $n / $h['rows'] >= $this->missingShare))),
                $this->dropped((string) $host)));
            if (!$note) {
                // An estimate only looks: what it would hold is kept here, not in the frontier.
                $new = array_values(array_diff($fields, $this->frontier->detailFields((string) $host), $this->looked[(string) $host] ?? []));
                $this->looked[(string) $host] = array_values(array_unique(array_merge($this->looked[(string) $host] ?? [], $new)));
                if ($new !== []) {
                    $out[(string) $host] = $new;
                }
                continue;
            }
            $new = $this->frontier->holdFields((string) $host, $fields);
            if ($new !== [] && $note) {
                $this->knowledge?->noteDetailFields((string) $host, array_values(array_map(fn(string $f): string => $this->keyOf[$f] ?? $f, $new)));
                $this->frontier->noteNoted((string) $host, $new);
            }
            if ($new !== []) {
                $out[(string) $host] = $new;
            }
        }
        return $out;
    }

    /**
     * Before a round's backlog, once a pass per host: the backlog hosts' rows without a link to
     * their own page get one from their listing page's saved copies (free).
     *
     * @param list<DatasetRow> $rows
     * @return array{rows: list<DatasetRow>, attached: array<string,int>}
     */
    public function attachBacklog(array $rows, ?FillStore $store = null): array
    {
        $attached = [];
        foreach ($this->backlogHosts() as $h) {
            if (!isset($this->linked[$h]) && $this->fieldsFor($h) !== []) {
                [$rows, $attached[$h]] = $this->attach($rows, $h, $store);
            }
        }
        return ['rows' => $rows, 'attached' => array_filter($attached)];
    }

    /**
     * Links from saved copies for $host's rows (once a pass). @param list<DatasetRow> $rows
     * @return array{0: list<DatasetRow>, 1: int} the rows, and how many gained a link
     */
    private function attach(array $rows, string $host, ?FillStore $store): array
    {
        $this->linked[$host] = true;
        if ($this->copies === null) {
            return [$rows, 0];
        }
        $n = 0;
        if ($store !== null) {
            $n = DetailLinker::attach($store, $host, $this->copies);
            $rows = $n > 0 ? $store->allRows() : $rows;
        } else {
            $found = DetailLinker::find($rows, $this->schema, $host, $this->copies);
            foreach ($rows as $i => $row) {
                if (isset($found[$row->id]) && ($linked = DetailLinker::linked($row, ...$found[$row->id])) !== null) {
                    $rows[$i] = $linked;
                    $n++;
                }
            }
        }
        if ($n > 0) {
            $this->gainedLinks($host);
        }
        return [$rows, $n];
    }

    /**
     * Reopen the listing cursors of $needing's hosts to read their pages again in this search
     * (at most once a search per cursor, and in a later search only when the host's link share
     * improved since).
     *
     * @param array<string, array{rows:int, unlinked:int, share:float}> $needing
     * @return array<string,int> host => listing pages to read again
     */
    public function reopenForRelink(array $needing): array
    {
        $out = [];
        foreach ($needing as $h => $need) {
            $pages = 0;
            foreach ($this->frontier->relinkCursors([$h => $need['share']], $this->frontier->searchId) as $c) {
                $pages += $c->reopenToRelink($this->frontier->searchId, $need['share']) ? $c->relinkLeft : 0;
            }
            $out[(string) $h] = $pages;
        }
        return $out;
    }

    /** True for a search not started yet over an earlier search's frontier (Find more): its first pass relinks. */
    public function rolledOver(): bool
    {
        return $this->frontier->rolledOver;
    }

    /**
     * What a new search's relink would take (nothing is reopened): the listing pages its cursors
     * read again, and at most one detail page per row there that lacks its link and a candidate,
     * or, on a host that then holds the fields it qualified with, a linked row lacking one.
     *
     * @param list<DatasetRow> $rows
     * @return array{pages: int, details: int}
     */
    public function relinkEstimate(array $rows): array
    {
        $r = $this->relinkByHost($rows);
        return ['pages' => $r['pages'], 'details' => array_sum($r['details'])];
    }

    /**
     * relinkEstimate, its detail pages per host.
     *
     * @param list<DatasetRow> $rows
     * @return array{pages: int, details: array<string,int>}
     */
    public function relinkByHost(array $rows): array
    {
        $r = $this->relinkLinks($rows);
        return ['pages' => $r['pages'], 'details' => array_map('count', $r['details'])];
    }

    /**
     * relinkByHost, with the detail page each counted row is read on (null for a row whose link
     * the re-read listing pages are still to give).
     *
     * @param list<DatasetRow> $rows
     * @return array{pages: int, details: array<string, list<?string>>}
     */
    public function relinkLinks(array $rows): array
    {
        $needing = $this->candidates === [] ? [] : $this->hostsNeedingLinks($rows);
        if ($needing === []) {
            return ['pages' => 0, 'details' => []];
        }
        $pages = 0;
        foreach ($this->frontier->relinkCursors(array_map(static fn(array $n): float => $n['share'], $needing)) as $c) {
            $pages += $c->relinkPages();
        }
        // Once the re-read pages give the host's rows their links it holds the fields it qualified
        // with: then its rows already linked are read too (unless the backlog reads them anyway).
        $held = [];
        foreach (array_keys($needing) as $h) {
            $held[$h] = $this->fieldsFor((string) $h) === [] ? $this->frontier->relinkFields((string) $h) : [];
        }
        $details = [];
        foreach ($rows as $row) {
            $host = RowPages::listingHostOf($row);
            if ($host === null || !isset($needing[$host]) || $row->reviewState === 'cut') {
                continue;
            }
            $link = RowPages::detailLinkOn($row, $this->schema, $host);
            if ($link === null ? DetailPhaseCandidates::wantedOf($row, $this->candidates) !== [] : DetailPhaseCandidates::wantedOf($row, $held[$host]) !== []) {
                $details[$host][] = $link;
            }
        }
        return ['pages' => $pages, 'details' => $details];
    }

    /**
     * The rows the backlog would read: rows on a backlog host with a detail page there and a
     * field it holds they lack, never read there.
     *
     * @param list<DatasetRow> $rows
     */
    public function backlog(array $rows): int
    {
        return array_sum($this->backlogByHost($rows));
    }

    /**
     * backlog, per host (a row counts on the first backlog host it needs a read on).
     *
     * @param list<DatasetRow> $rows
     * @return array<string,int>
     */
    public function backlogByHost(array $rows): array
    {
        return array_map('count', $this->backlogLinks($rows));
    }

    /**
     * backlogByHost, with the detail page each counted row is read on.
     *
     * @param list<DatasetRow> $rows
     * @return array<string, list<string>>
     */
    public function backlogLinks(array $rows): array
    {
        $fieldsByHost = [];
        foreach ($this->backlogHosts() as $h) {
            $fields = $this->fieldsFor($h);
            if ($fields !== []) { $fieldsByHost[$h] = $fields; }
        }
        $out = [];
        foreach ($rows as $row) {
            if ($row->reviewState === 'cut') {
                continue;
            }
            foreach ($fieldsByHost as $host => $fields) {
                $link = DetailPhaseCandidates::wantedOf($row, $fields) !== [] ? RowPages::detailLinkOn($row, $this->schema, (string) $host) : null;
                if ($link !== null) {
                    $out[(string) $host][] = $link;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * The listing hosts whose stored rows lack links to their own pages and need them for detail
     * reads: a host in $known (its detail pages hold wanted fields) with such rows, or a host with
     * at least learn_after rows of which missing_share lack the link and, the same rows, one
     * candidate (whether its detail pages hold it can't be told without the links); with the
     * candidates that share of its unlinked rows lacks.
     *
     * @param list<DatasetRow> $rows
     * @param array<string, mixed> $known bare host => anything
     * @return array<string, array{rows:int, unlinked:int, share:float, fields: list<string>}> bare host => its rows, those
     *         without a detail link, the share with one, and the fields it qualified with
     */
    private function needingLinks(array $rows, array $known): array
    {
        $t = [];
        foreach ($rows as $row) {
            $host = RowPages::listingHostOf($row);
            if ($row->reviewState === 'cut' || $host === null) {
                continue;
            }
            $t[$host] ??= ['rows' => 0, 'unlinked' => 0, 'both' => []];
            $t[$host]['rows']++;
            if (RowPages::detailLinkOn($row, $this->schema, $host) !== null) {
                continue;
            }
            $t[$host]['unlinked']++;
            foreach ($this->candidates as $f) {
                $t[$host]['both'][$f] = ($t[$host]['both'][$f] ?? 0) + (RowPages::isEmpty($row->fields[$f] ?? null) ? 1 : 0);
            }
        }
        $out = [];
        foreach ($t as $host => $h) {
            if ($h['unlinked'] === 0) {
                continue;
            }
            // Per field: rows lacking it and the link.
            $fields = array_keys(array_filter($h['both'], fn(int $n): bool => $n / $h['rows'] >= $this->missingShare));
            if (isset($known[$host]) || ($h['rows'] >= max(1, $this->learnAfter) && $fields !== [])) {
                $out[(string) $host] = ['rows' => $h['rows'], 'unlinked' => $h['unlinked'], 'share' => ($h['rows'] - $h['unlinked']) / $h['rows'],
                    'fields' => array_values(array_map('strval', $fields))];
            }
        }
        return $out;
    }
}
