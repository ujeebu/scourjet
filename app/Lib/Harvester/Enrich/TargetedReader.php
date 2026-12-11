<?php
namespace App\Lib\Harvester\Enrich;

use App\Lib\Clock;
use App\Lib\Harvester\Attribution\{Attribution, EntityOnPage, OwnWebsite, PageLayout, SiteContacts};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Read\{InlineKeys, PageInProgress, PageReader, Traceability};
use App\Lib\Harvester\Validators\{RangeEvidence, RuleValidator, ValueCleaner};

/**
 * Targeted reads of stored rows' own pages, the one path the gap fill and the detail phase share.
 * For each row the provider wants something for, in turn:
 *
 *  1. its candidate pages (CandidateProvider), each read once per row (canonical URL);
 *  2. read as a record through the page reader (saved copies included), never on an off-limits
 *     host, and never once the stop check (credit cap, deadline, halt) or the round's read limit
 *     says so;
 *  3. the page's values for the candidate's fields, each fitting its field's type as inline data's
 *     must (InlineKeys::fits; phones and emails must also parse) and within the field's own rules
 *     (Validators\RuleValidator, as on a listing), and url fields only from the
 *     entity's own link (the one external link that carries
 *     its name or a website label) — the check that a value belongs to this entity; on a page of
 *     a listing host the row was seen on (never its own site), no contact value the site shows
 *     as its own (its chrome, its own structured data, or found so earlier: SiteContacts);
 *     and on any page that is not the entity's own site, nothing unless the page names the
 *     entity, and no contact value standing in another entry's block (an entry of the search
 *     seen on that host) rather than the entity's (Attribution\EntityOnPage); a website only
 *     when it is the entity's own site (Attribution\OwnWebsite);
 *  4. the row re-read under its lock, its attempt record updated (AttemptRecord, under the
 *     provider's via) and the values merged through MergePolicy with their page and via (and
 *     `read_via` learned-recipe when a layout's learned recipe read the page, no LLM call);
 *  5. the spend reported: pages fetched (saved copies and failed reads are free), rows read,
 *     fields filled, and per field the pages read for it and those that filled it.
 */
final class TargetedReader
{
    /** The page reader's `via` for a read by a layout's learned recipe (Read\PageReader). */
    public const LEARNED_RECIPE = 'learned-recipe';

    /** @var ?callable():bool true once the credit cap, the deadline or a halt is reached */
    private $stop = null;

    /** Pages the current round may still fetch (null: no limit). */
    private ?int $readsLeft = null;

    /** @var array<string,string> hosted: the hosts Ujeebu's checks cannot reach (UnreachableHosts), not read */
    private array $unreachable = [];

    /**
     * Hosted: skip the hosts of Ujeebu's private unreachable feed, as discovery and enrichment do
     * (at fetch time only: nothing about them goes into a prompt or a plan). @param array<string,string> $hosts
     */
    public function skipUnreachable(array $hosts): void
    {
        $this->unreachable = $hosts;
    }

    public function __construct(
        private readonly PageReader $reader,
        private readonly ?UjeebuKnowledge $knowledge = null,
    ) {}

    private ?SiteContacts $siteContacts = null;
    /** @var array<string, array<string,string>> bare host => row id => the name of an entry of the search seen there (this round) */
    private array $entries = [];
    /** @var array{0: string, 1: ?PageLayout} the last page read (its url and body's hash) and its layout */
    private array $layout = ['', null];
    /** @var list<string> the fields owned() last kept as the entity's practice contact */
    private array $practice = [];
    /** @var list<array{field:string, value:string, why:string, url:string}> the phones values() last refused as no valid number */
    private array $notAPhone = [];

    /** Where the pass keeps the sites' own contact details (given to no entity) and what was not kept. */
    public function useSiteContacts(?SiteContacts $contacts): void
    {
        $this->siteContacts = $contacts;
    }

    private ?\App\Lib\Harvester\Validators\RuleBreaker $breaker = null;

    /** The pass's field-rule breaker: a rule it switched off on the listings checks no value read here. */
    public function useRuleBreaker(?\App\Lib\Harvester\Validators\RuleBreaker $breaker): void
    {
        $this->breaker = $breaker;
    }

    /** The pass's stop check (credit cap, deadline, halt): no read starts once it is true. */
    /** @var ?callable(string $url): void told each page a read for wanted fields could not read */
    private $onUnread = null;

    /** @param ?callable(string $url): void $cb */
    public function onUnread(?callable $cb): void
    {
        $this->onUnread = $cb;
    }

    /** The candidate kinds that are a row's own page on a listing host it was seen on (its detail link): the gap fill's, the detail phase's and a reveal's. */
    public const DETAIL_PAGES = ['detail', 'reveal'];

    /** @var ?callable(string $url): void told each row's detail page a read read (fresh or from its saved copy) */
    private $onDetailPage = null;

    /**
     * Told each page read as a row's own page on a listing host (DETAIL_PAGES), whichever provider
     * read it (the gap fill, the detail phase): a pass's tools that key on the detail pages the
     * pass read on a host hear of them all (Campaign\CrawlTool's sitemap trigger). A page that
     * could not be read is not one. @param ?callable(string $url): void $cb
     */
    public function onDetailPage(?callable $cb): void
    {
        $this->onDetailPage = $cb;
    }

    public function stopWhen(?callable $stop): void
    {
        $this->stop = $stop;
    }

    /**
     * One round of reads over the provider's rows.
     *
     * @param int|null $maxReads most pages the round may fetch (saved copies are free); null: no limit
     * @return array{rows:int, filled:int, filled_rows:int, pages:int, stopped:bool, by_field: array<string, array{0:int, 1:int, 2:int}>}
     *         rows counted as read, fields filled (on how many rows), pages fetched, whether the
     *         round stopped early, and per field the pages read for it, how many filled it, and how
     *         many of the others gave a value the checks did not keep
     */
    public function run(FillStore $store, CandidateProvider $provider, ?int $maxReads = null): array
    {
        $this->readsLeft = $maxReads;
        $this->entries = self::entriesByHost($store);
        try {
            return $this->round($store, $provider);
        } finally {
            $this->readsLeft = null;
            $this->entries = [];
            $this->layout = ['', null];
        }
    }

    /** The host whose pages this reader last said it reads (StepStarted). */
    private string $saidHost = "\0";

    /**
     * A page of a row is read (StepStarted): "Reading detail pages on <host>", said when the host changes, so a run of pages
     * on one site is one live line whose time counts from its first page.
     */
    private function sayReading(string $url): void
    {
        $host = \App\Lib\Harvester\Campaign\StepStarted::host($url);
        if ($this->saidHost === $host) { return; }
        $this->saidHost = $host;
        \App\Lib\Harvester\Campaign\StepStarted::say('Reading detail pages' . ($host !== '' ? ' on ' . $host : ''));
    }

    /** @return array{rows:int, filled:int, filled_rows:int, pages:int, stopped:bool, by_field: array<string, array{0:int, 1:int}>} */
    private function round(FillStore $store, CandidateProvider $provider): array
    {
        $out = ['rows' => 0, 'filled' => 0, 'filled_rows' => 0, 'pages' => 0, 'stopped' => false, 'by_field' => []];
        $ctx = ReadContext::of($store, $this->breaker);
        $via = $provider->via();
        foreach ($provider->rows($store) as $row) {
            if ($row->reviewState === 'cut' && (!\App\Lib\Harvester\Service\RelevanceCuts::waitsForFill($row) || \App\Lib\Harvester\Service\RelevanceCuts::waitsUnfilled($row))) {
                continue;   // a cut row, unless it waits for a fill (a row stored past the row target waits unfilled: RelevanceCuts::waitsUnfilled)
            }
            $want = $provider->wanted($row, $ctx);
            if ($want === []) {
                continue;
            }
            if ($this->stopped()) {
                $out['stopped'] = true;
                break;
            }
            $t = new ReadTarget($row, $want, $ctx);
            $refusedPhones = [];
            while (($c = $provider->next($t)) !== null && !$this->stopped()) {
                $page = $this->page($t, $c);
                if (array_key_exists('ai_owed', $page)) {
                    // The AI provider failed the page's read: no attempt now; an outage is owed until the pass ends (settleAiFailures).
                    if ($page['ai_owed']) { $this->owed[] = [$store, $row->id, $via, $ctx->key, $c->fields]; }
                    if ($page['stopped']) {
                        $t->stopped = true;
                        break;
                    }
                    continue;
                }
                foreach ($page['not_a_phone'] ?? [] as $n) { $refusedPhones[$n['field'] . "\0" . $n['value'] . "\0" . $n['url']] = $n; }
                if ($page['stopped']) {
                    $t->stopped = true;
                    break;
                }
                $out['pages'] += $page['fresh'] ? 1 : 0;
                $before = count($t->reads);
                $provider->onPage($t, $c, $page);
                // A value the page's text does not show is kept flagged unverified (Read\Traceability).
                for ($i = $before, $n = count($t->reads); $i < $n; $i++) {
                    // A value a layout's learned recipe read (no LLM call) is traced to it.
                    if (($page['read_via'] ?? '') === self::LEARNED_RECIPE) { $t->reads[$i]['read_via'] = self::LEARNED_RECIPE; }
                    foreach (['untraced' => Traceability::FLAG, 'practice' => Attribution::PRACTICE] as $key => $flag) {
                        foreach ($page[$key] ?? [] as $f) {
                            if (array_key_exists($f, $t->reads[$i]['fields'] ?? [])) {
                                $t->reads[$i]['flags'][$f] = array_values(array_unique([...(array) ($t->reads[$i]['flags'][$f] ?? []), $flag]));
                            }
                        }
                    }
                }
            }
            $o = $provider->outcome($t);
            if ($o !== null) {
                $filled = [];
                $replaced = 0;
                $saved = $store->update($row->id, static function (DatasetRow $fresh) use ($o, $t, $via, $ctx, $refusedPhones, &$filled, &$replaced): DatasetRow {
                    $after = self::apply($fresh, $o, $t->reads, $via, $ctx, $filled);
                    $after = self::notedRefused($after, array_values($refusedPhones));
                    // Values the entity's own site gave otherwise than the listings (primary_sources, parked: Entity\MergePolicy).
                    $replaced = count(array_diff_key((array) ($after->notes['own_site'] ?? []), (array) ($fresh->notes['own_site'] ?? [])));
                    return $after;
                });
                if ($saved !== null && $replaced > 0) { $out['replaced'] = ($out['replaced'] ?? 0) + $replaced; }
                if ($saved !== null && $o['counted']) {
                    $out['rows']++;
                    $out['filled'] += count($filled);
                    $out['filled_rows'] += $filled !== [] ? 1 : 0;
                    foreach ($o['for'] as $f) {
                        $refused = !in_array($f, $filled, true) && isset($t->refused[$f]) && RowPages::isEmpty($saved->fields[$f] ?? null);
                        $out['by_field'][$f] = [($out['by_field'][$f][0] ?? 0) + 1, ($out['by_field'][$f][1] ?? 0) + (in_array($f, $filled, true) ? 1 : 0),
                            ($out['by_field'][$f][2] ?? 0) + ($refused ? 1 : 0)];
                    }
                }
            }
            if ($t->stopped) {
                $out['stopped'] = true;
                break;
            }
        }
        return $out;
    }

    /**
     * The row with the phones the reads refused as no valid number noted (notes.not_a_phone, each once): what the page
     * showed and why it is no value, still evidence of where the row is (Entity\LocationRelevance).
     *
     * @param list<array{field:string, value:string, why:string, url:string}> $refused
     */
    private static function notedRefused(DatasetRow $row, array $refused): DatasetRow
    {
        if ($refused === []) { return $row; }
        $notes = $row->notes;
        $have = [];
        foreach ((array) ($notes['not_a_phone'] ?? []) as $n) {
            if (is_array($n)) { $have[($n['field'] ?? '') . "\0" . ($n['value'] ?? '') . "\0" . ($n['url'] ?? '')] = true; }
        }
        foreach ($refused as $n) {
            if (!isset($have[$n['field'] . "\0" . $n['value'] . "\0" . $n['url']])) { $notes['not_a_phone'][] = $n; }
        }
        return $row->with(['notes' => $notes]);
    }

    /**
     * The row with the attempt recorded and each read page's values merged.
     *
     * @param array{read: list<string>, failed: list<string>} $o
     * @param list<array{url: string, fields: array<string,mixed>, flags?: array<string, list<string>>}> $reads (flags: field => the flags its value is stored with)
     * @param list<string> $filled set to the fields that were empty and are now filled
     */
    private static function apply(DatasetRow $row, array $o, array $reads, string $via, ReadContext $ctx, array &$filled): DatasetRow
    {
        $notes = AttemptRecord::record($row->notes, $via, $ctx->key, $o['read'], $o['failed']);
        foreach ($o['also'] ?? [] as $other => $fields) {
            $notes = AttemptRecord::record($notes, (string) $other, $ctx->key, $fields, []);
        }
        $row = $row->with(['notes' => $notes]);
        $at = gmdate('Y-m-d\TH:i:s\Z', Clock::now());
        foreach ($reads as $r) {
            if ($r['fields'] === []) {
                continue;
            }
            $f = [];
            $seen = ['url' => $r['url'], 'at' => $at, 'via' => $via] + (!empty($r['flags']) ? ['flags' => $r['flags']] : [])
                + (isset($r['read_via']) ? ['read_via' => $r['read_via']] : []);
            $row = $ctx->policy->merge($row, $r['fields'], $seen, $f);
            $filled = array_values(array_unique(array_merge($filled, $f)));
        }
        return $row;
    }

    /**
     * A candidate page for the target: read once per row (a page asked for again answers what
     * it gave, at no cost), and its values for the candidate's fields.
     *
     * @return array{attempted: bool, read: bool, fresh: bool, stopped: bool, entry: array<string,mixed>, links: list<array{0:string,1:string}>, url: string, values: array<string,mixed>}
     */
    private function page(ReadTarget $t, Candidate $c): array
    {
        $canonical = PageLinks::canonical($c->url);
        if (isset($t->pages[$canonical])) {
            $page = ['fresh' => false] + $t->pages[$canonical];
        } else {
            $this->sayReading($c->url);
            $page = $this->read($c->url, $t->ctx, $c->hint ? $c->fields : [], self::missingRanges($t, $c), $c->only ? $c->fields : null, $c->links);
            if (!$page['stopped'] && !array_key_exists('ai_owed', $page)) {   // a read the AI provider failed is asked again, never kept
                $t->pages[$canonical] = $page;
            }
            if ($page['read'] && $this->onDetailPage !== null && in_array($c->kind, self::DETAIL_PAGES, true)) { ($this->onDetailPage)($c->url); }
        }
        $this->practice = [];
        $this->notAPhone = [];
        PageInProgress::enter($c->url);   // a worker that dies on this page can say which it was
        try {
            $page['values'] = $page['read'] ? $this->confirmed($page, $c, $t, $this->owned($page, $c, $t, $this->values($page, $c->fields, $t))) : [];
            $page['practice'] = $this->practice;
            $page['not_a_phone'] = $this->notAPhone;
            $page['untraced'] = $page['values'] !== [] ? (Traceability::untraced($page['values'], $t->ctx->types, $t->ctx->identityField, $page['body'] ?? null) ?? []) : [];
            // A date its own page (confirmed for it) does not show in any form was computed, not read
            // (a start date plus "4 days"): left out. So is a value that only restates the request's
            // scope, or a year copied from the one date the page shows (Read\DerivedValues).
            if ($page['values'] !== []) {
                // A date the reader took from the entity's own node in the page's structured data is traced there.
                $own = array_flip(array_map('strval', (array) ($page['own_data'] ?? [])));
                // Read on its own page for this one entity (a detail page: an article, a job post), the entity is
                // the page: the date the page gives as published is its publication date (Validators\PublicationDates).
                $pageDated = $c->kind === 'detail' ? \App\Lib\Harvester\Validators\PublicationDates::columns($t->ctx->types, $t->ctx->objective) : [];
                foreach (RangeEvidence::untracedDates(array_diff_key($page['values'], $own), $t->ctx->types, $t->identity, $page['body'] ?? null, true, $pageDated) as $f) {
                    unset($page['values'][$f]);
                }
                foreach (array_keys(\App\Lib\Harvester\Read\DerivedValues::of($page['values'], $t->ctx->types, (string) ($page['body'] ?? ''), $t->ctx->objective)) as $f) {
                    unset($page['values'][$f]);
                }
            }
        } finally {
            PageInProgress::leave();
        }
        // A value of the field's kind the page's read gave that the checks above did not keep (no
        // link of its own, not written on the page, another entry's), noted per row for its yield.
        if ($page['read']) {
            foreach ($c->fields as $f) {
                $v = $page['entry'][$f] ?? null;
                if (is_scalar($v) && !is_bool($v) && trim((string) $v) !== '' && !array_key_exists($f, $page['values'])
                    && self::ofItsKind((string) ($t->ctx->types[$f] ?? 'string'), trim((string) $v), $page['entry'])) {
                    $t->refused[$f] = true;
                }
            }
        }
        return $page;
    }

    /**
     * The columns under a requested range the candidate is read for and the row has no value for
     * yet: only the entity's own pages (its detail page, its own site) are read past their copy.
     *
     * @return list<string>
     */
    private static function missingRanges(ReadTarget $t, Candidate $c): array
    {
        if ($t->ctx->rangeFields === [] || !in_array($c->kind, ['detail', 'site'], true)) {
            return [];
        }
        return array_values(array_filter(array_intersect($c->fields, $t->ctx->rangeFields),
            static fn(string $f): bool => trim((string) ($t->row->fields[$f] ?? '')) === ''));
    }

    /**
     * Read one page as a record. Off-limits hosts are not read. `attempted`: a read was made
     * (it may have cost credits); `read`: the page was read, so the fields it could give count as
     * tried. A read that failed gives nothing and is tried again in a later round. A read the AI
     * provider could not serve (Llm\AiProviderFailure) is no attempt now (`ai_owed`): it stops the
     * round unless the provider answered a call since its last failure (`stopped`: every read would
     * fail the same way), and records nothing on the row; an outage is owed, and recorded as the
     * failed attempt it was once the pass ends served by the provider (settleAiFailures). A refusal
     * is noted (Account\AiRefusal), so a hosted pass halts.
     *
     * @param list<string> $want the fields the read is for (empty: none named)
     * @param ?list<string> $only the fields the page is read for alone, with the row's name (null: every field of the search)
     * @param bool $links the page is read with its own links (the reader's hint site_links: the full markdown and its link list)
     * @return array{attempted: bool, read: bool, fresh: bool, stopped: bool, entry: array<string,mixed>, links: list<array{0:string,1:string}>, url: string, reveal?: ?array}
     *         `reveal`: what a page reveal did to the page (RevealResult::summary), when the reader revealed it
     */
    private function read(string $url, ReadContext $ctx, array $want, array $ranges = [], ?array $only = null, bool $links = false): array
    {
        $fields = $only === null ? $ctx->fields : array_values(array_filter($ctx->fields,
            static fn(\App\Lib\Harvester\Field $f): bool => $f->name === $ctx->identityField || in_array($f->name, $only, true)));
        $none = ['attempted' => false, 'read' => false, 'fresh' => false, 'stopped' => false, 'entry' => [], 'links' => [], 'url' => $url];
        $site = $this->knowledge?->site($url);
        if ($site !== null && $site->isOffLimits()) {
            return $none;
        }
        if (\App\Lib\Harvester\Discovery\ListedHosts::match($this->unreachable, $url) !== null) {
            return $none;   // a host Ujeebu cannot reach: not paid for again
        }
        $hints = ['stop' => $this->stop] + ($links ? ['site_links' => true] : []);
        if ($want !== []) {
            $hints['want'] = $want;
        }
        if ($ranges !== []) {
            // The requested ranges' values the row lacks: the reader looks for them past the copy it reads.
            $hints['ranges'] = $ranges;
            $hints['range_fields'] = $ctx->rangeFields;
            if ($ctx->yearFields !== []) { $hints['range_years'] = $ctx->yearFields; }
        }
        $settings = $site?->accessSettings() ?? [];
        if ($settings !== []) {
            $hints['settings'] = $settings;
        }
        try {
            $r = $this->reader->read($url, $fields, 'record', $hints);
        } catch (\Throwable $e) {
            if (($cause = \App\Lib\Harvester\Llm\AiProviderFailure::of($e)) !== null) {
                \App\Lib\Account\AiRefusal::note($cause);
                // No attempt now. A refusal or a rate limit is the provider's for everyone: never one. An outage may be the
                // page's own (a page that always times out): owed, an attempt that failed once the pass ends served by the
                // provider (settleAiFailures). The round stops unless the provider answered a call since its last failure.
                $down = \App\Lib\Harvester\Llm\AiProviderFailure::excused($cause) || !\App\Lib\Harvester\Llm\AiProviderFailure::servedSinceLastFailure();
                $owed = !\App\Lib\Harvester\Llm\AiProviderFailure::excused($cause);
                \App\Lib\Harvester\Llm\AiProviderFailure::note($cause);
                return ['stopped' => $down, 'ai_owed' => $owed] + $none;
            }
            $this->countRead();
            if ($this->onUnread !== null) { ($this->onUnread)($url); }
            return ['attempted' => true] + $none;   // a page that can't be read must never stop the pass
        }
        if (empty($r['stopped']) && ($r['fetched'] ?? true) !== false) {
            $this->countRead();
        }
        if (!empty($r['stopped'])) {
            return ['stopped' => true] + $none;   // the LLM budget is spent: nothing was read
        }
        $entry = is_array($r['entries'][0] ?? null) ? $r['entries'][0] : [];
        $body = is_string($r['html'] ?? null) && $r['html'] !== '' ? $r['html'] : (is_string($r['text'] ?? null) ? $r['text'] : null);
        return ['attempted' => true, 'read' => true, 'fresh' => ($r['fetched'] ?? true) !== false, 'stopped' => false, 'entry' => $entry, 'url' => $url, 'body' => $body,
            'text' => is_string($r['text'] ?? null) ? $r['text'] : '', 'html' => is_string($r['html'] ?? null) ? $r['html'] : '',
            'read_via' => is_string($r['via'] ?? null) ? $r['via'] : '',
            'own_data' => array_values(array_map('strval', (array) ($r['own_data'] ?? []))),
            'links' => PageLinks::links(is_string($r['text'] ?? null) ? $r['text'] : '', is_string($r['html'] ?? null) ? $r['html'] : '', $url),
            'reveal' => is_array($r['reveal'] ?? null) ? $r['reveal'] : null];
    }

    /** A value of its field's kind: an address for a url field, else what InlineKeys::fits takes for the type. */
    private static function ofItsKind(string $type, string $v, array $entry): bool
    {
        if ($type === 'url') {
            return str_contains($v, '.') && (new \App\Lib\Harvester\Validators\UrlValidator())->validate($v)->valid;
        }
        return InlineKeys::fits($type, $v, self::scalars($entry));
    }

    /**
     * The entity's own site a page shows other than as an external link, when it has none: the
     * address the reader read for the website as the page's text writes it (a directory's company
     * block: "Founded: 2019 · France · www.x.test"), else the website of the entity's own record
     * in the page's inline data (Read\InlineRecord: a product page that carries its "Visit
     * website" address only there). Either is kept only as the entity's own site
     * (ownSiteShown()). A value the text does not write (a site guessed from the name) is not.
     */
    private function shownSite(array $page, string $field, ReadTarget $t): ?string
    {
        $read = $page['entry'][$field] ?? null;
        if (is_string($read) && trim($read) !== '' && self::writes((string) ($page['text'] ?? ''), trim($read), $t->identity)
            && ($site = $this->ownSiteShown(trim($read), $page, $t)) !== null) {
            return $site;
        }
        $html = (string) ($page['html'] ?? '');
        $inline = $html !== '' && $t->identity !== '' ? \App\Lib\Harvester\Read\InlineRecord::website($html, $t->identity) : null;
        return $inline !== null ? $this->ownSiteShown($inline, $page, $t) : null;
    }

    /**
     * The address, as a website value, when it is the entity's own site: off the page's host
     * and the listing hosts the row was seen on (a directory's own address, its profile pages),
     * judged the entity's own site (Attribution\OwnWebsite: no platform profile, social, maps or
     * share link, placeholder or redirect nobody can resolve), and on a host named after the
     * entity (an affiliate or tracking domain, another product's site, is not).
     */
    private function ownSiteShown(string $address, array $page, ReadTarget $t): ?string
    {
        $v = (new \App\Lib\Harvester\Validators\UrlValidator())->validate($address);
        if (!$v->valid) {
            return null;
        }
        $url = (string) $v->normalized;
        $host = PageLinks::bare((string) parse_url($url, PHP_URL_HOST));
        $pageHost = PageLinks::bare((string) parse_url((string) ($page['url'] ?? ''), PHP_URL_HOST));
        if ($host === '' || $host === $pageHost || str_ends_with($host, '.' . $pageHost) || str_ends_with($pageHost, '.' . $host)) {
            return null;
        }
        foreach ($t->rowHosts as $h) {
            $h = PageLinks::bare((string) $h);
            if ($h !== '' && ($host === $h || str_ends_with($host, '.' . $h))) {
                return null;
            }
        }
        $ctx = $t->ctx;
        if (OwnWebsite::verdict($url, $t->identity, $ctx->websiteDirectories, $ctx->websiteHomes) !== OwnWebsite::OWN
            || !OwnWebsite::namedAfterEntity($url, $t->identity)) {
            return null;
        }
        return ValueCleaner::url($url);
    }

    /**
     * The text writes the address as it was read (its scheme and a trailing slash aside), as a
     * whole: not inside another address or word, and not as the entity's own name ("Quill.test" is
     * the name, not the site).
     */
    private static function writes(string $text, string $address, string $name): bool
    {
        $a = rtrim((string) preg_replace('#^https?://#i', '', $address), '/');
        if ($text === '' || $a === '' || !str_contains($a, '.') || mb_strtolower($a) === mb_strtolower(trim($name))) {
            return false;
        }
        return preg_match('~(?<![\w.@/=-])' . preg_quote($a, '~') . '/?(?![\w.-]*[\w])~iu', $text) === 1;
    }

    /**
     * A page's values for $want: values that fit their field's type (phones and emails parse too), and
     * url fields only from the entity's own external links on the page, else from the site it shows
     * as text or in its own inline record (shownSite()).
     *
     * @param list<string> $want
     * @return array<string,mixed>
     */
    private function values(array $page, array $want, ReadTarget $t): array
    {
        $ctx = $t->ctx;
        $out = [];
        foreach ($want as $f) {
            $type = $ctx->types[$f] ?? 'string';
            if ($type === 'url') {
                if (in_array($f, $ctx->websiteFields, true)) {
                    $link = PageLinks::ownLink($page['links'], $page['url'], $t->rowHosts, $ctx->normalizer, $t->identity);
                    // A site address made of a hash (a teaser's stand-in for the hidden one) is none (Validators\MaskedValue).
                    if ($link !== null && \App\Lib\Harvester\Strictness::on('masked_value') && \App\Lib\Harvester\Validators\MaskedValue::is($link, 'url')) { $link = null; }
                    if ($link !== null && OwnWebsite::verdict($link, $t->identity, $ctx->websiteDirectories, $ctx->websiteHomes) === OwnWebsite::OWN) {
                        $out[$f] = ValueCleaner::url($link);
                    } elseif ($link === null && ($site = $this->shownSite($page, $f, $t)) !== null) {
                        $out[$f] = $site;
                    }
                }
                continue;
            }
            $v = $page['entry'][$f] ?? null;
            if (!is_scalar($v) || trim((string) $v) === '') {
                continue;
            }
            $v = trim((string) $v);
            // A phone's digits of another script ("٠٥٢٢...", "۰۵۲۲...") are read as the digits they are.
            if ($type === 'phone') { $v = \App\Lib\Harvester\Language\LocaleNumbers::ascii($v); }
            // The value fits its field's type, as inline data's must (a price with a currency, a
            // date that parses, a phone that is no date...); a text field takes what was read.
            if (!InlineKeys::fits($type, $v, self::scalars($page['entry']))) {
                continue;
            }
            // A number column holds the number the value writes (Validators\ValueCleaner), as on a listing.
            // A price is its column's full amount, as on a listing ("\$114,500" is 114500, "\$120K–\$180K a year" its end);
            // the currency its text names fills the schema's currency column.
            // A read here keeps no page text beside the value: a currency with no column of its own, or a range in a
            // column that is neither end, stays written as it is rather than lost.
            // A price written with a recurrence or in instalments, or one the page shows only so ("30.55" of "$30.55/mo"), is
            // no value of a plain price column unless the request or the column asks for that basis (Validators\PriceBasis): left out.
            if ($type === 'price' && !\App\Lib\Harvester\Validators\PriceBasis::asks($ctx->objective, (string) $f)
                && (\App\Lib\Harvester\Validators\PriceBasis::recurring($v) !== null
                    || \App\Lib\Harvester\Validators\PriceBasis::onPage($v, (string) ($page['body'] ?? '')) !== null)) {
                continue;
            }
            if ($type === 'price' && ($amount = ValueCleaner::amount($v, (string) $f)) !== null) {
                $cur = ValueCleaner::currencyColumn($ctx->schema);
                $code = ValueCleaner::currency($v);
                $range = ValueCleaner::amount($v, (string) $f . '_min') !== ValueCleaner::amount($v, (string) $f . '_max');
                if (($code === null || $cur !== null) && (!$range || ValueCleaner::end((string) $f) !== '')) {
                    if ($cur !== null && $code !== null && !isset($out[$cur]) && (string) ($t->row->fields[$cur] ?? '') === '') { $out[$cur] = $code; }
                    $v = $amount;
                }
            }
            if (ValueCleaner::isNumberType($type)) {
                $v = ValueCleaner::amount($v, (string) $f);
                if ($v === null) {
                    continue;
                }
            }
            // A value the page masks, or shows with a mask glued to it ("+21252220" of "+21252220xxxx"), is never a value.
            if (\App\Lib\Harvester\Strictness::on('masked_value') && (\App\Lib\Harvester\Validators\MaskedValue::is($v, $type)
                    || (in_array($type, ['phone', 'email'], true) && \App\Lib\Harvester\Validators\MaskedValue::maskedOnPage($v, (string) ($page['body'] ?? ''))))) {
                continue;
            }
            // A phone that is no valid number (a directory's number cut short, a fragment of a registration number) is none,
            // as on a listing (Validators\PhoneValidator: the column's country, else the search's; the page's host's country).
            if ($type === 'phone' && $ctx->normalizer->phone($v) === null) {
                continue;
            }
            if ($type === 'phone' && ($why = self::phoneRefused($v, (string) $f, (string) ($page['url'] ?? ''), $ctx, $t->row)) !== null) {
                // Noted on the row (its notes' not_a_phone): what the page showed and why it is no value, still evidence of where the row is.
                $this->notAPhone[] = ['field' => (string) $f, 'value' => $v, 'why' => $why, 'url' => (string) ($page['url'] ?? '')];
                continue;
            }
            if ($type === 'email') {
                $v = $ctx->normalizer->email($v);
                if ($v === null) {
                    continue;
                }
            }
            // The field's own rules hold as on a listing (RowNormalizer): a value outside them is left out.
            if (($ctx->rules[$f] ?? []) !== []) {
                $r = (new RuleValidator($ctx->rules[$f], $type))->validate($v);
                if (!$r->valid) {
                    continue;
                }
                $v = (string) $r->normalized;
            }
            $out[$f] = $v;
        }
        return $out;
    }

    /**
     * Why a phone a page gave is no valid number, null when it is one (Validators\PhoneValidator): read in its column's country (phone:XX), else
     * the search's, with the page's host's and the row's website's country-code domains as their own signals, as
     * RowNormalizer reads a listing's.
     */
    private static function phoneRefused(string $value, string $field, string $url, ReadContext $ctx, ?DatasetRow $row = null): ?string
    {
        $regions = $ctx->normalizer->regions();
        $region = count($regions) === 1 ? $regions[0] : null;
        foreach ($ctx->schema as $fd) {
            $spec = $fd instanceof \App\Lib\Harvester\Field ? [$fd->name, $fd->validator] : [((array) $fd)['name'] ?? '', ((array) $fd)['validator'] ?? ''];
            if ($spec[0] === $field && preg_match('/^phone:([a-z]{2})$/i', trim((string) $spec[1]), $m) === 1) { $region = strtoupper($m[1]); }
        }
        $countries = \App\Lib\Harvester\Entity\Countries::standard();
        $hosts = [(string) (parse_url($url, PHP_URL_HOST) ?: '')];
        // The row's own website's country-code domain is the entity's own sign of where it is (a ".re" site in a search for France).
        foreach ($ctx->websiteFields as $wf) {
            $site = $row !== null && is_scalar($row->fields[$wf] ?? null) ? trim((string) $row->fields[$wf]) : '';
            if ($site !== '') { $hosts[] = (string) (parse_url((preg_match('#^[a-z]+://#i', $site) === 1 ? '' : 'http://') . $site, PHP_URL_HOST) ?: ''); }
        }
        $elsewhere = [];
        foreach (array_filter($hosts) as $h) { if (($c = $countries->ofHost($h)) !== null) { $elsewhere[] = $c; } }
        $r = (new \App\Lib\Harvester\Validators\PhoneValidator($region, array_values(array_unique($elsewhere)), $regions))->validate($value);
        return $r->valid ? null : (string) $r->reason;
    }

    /**
     * The page's values less the contact details the site shows as its own, on a page of a listing
     * host the row was seen on: never on the entity's own site (its home or contact page, a host
     * its website is on, the page it was captured from as a single record).
     *
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private function owned(array $page, Candidate $c, ReadTarget $t, array $values): array
    {
        $host = (string) (parse_url((string) $page['url'], PHP_URL_HOST) ?: '');
        $bare = PageLinks::bare($host);
        $row = $t->row;
        $types = Attribution::contactTypes($t->ctx->schema);
        if ($values === [] || $bare === '' || in_array($c->kind, ['site', 'contact'], true) || !in_array($bare, $t->rowHosts, true)
            || Attribution::ownSiteOf($row->fields, $types, $bare, $t->identity, (string) $page['url'])
            || (($row->source['source'] ?? '') === 'single-page' && PageLinks::bare((string) ($row->source['host'] ?? parse_url((string) ($row->source['url'] ?? ''), PHP_URL_HOST))) === $bare)) {
            return $values;
        }
        $layout = $this->layoutOf($page);
        // The practice the entity works at: its own site (a team page of it, any page of a host
        // named after the entity or given as its website, or one seen listing its practitioners).
        $practiceSite = $layout !== null && (Attribution::practicePage($layout, $bare, $t->identity !== '' ? [$t->identity] : [], Attribution::websitesOf([$row->fields], $types))
            || ($this->siteContacts?->isPracticeHost($layout->host()) ?? false));
        $verdicts = $layout !== null ? Attribution::singleVerdicts($layout, $values, $types, $t->identity !== '' ? [$t->identity] : [], $bare, $practiceSite) : [];
        foreach ($values as $f => $v) {
            $type = $types[$f] ?? '';
            if ($type === '' || !is_scalar($v)) { continue; }
            $verdict = $verdicts[$f] ?? Attribution::UNKNOWN;
            $known = $this->siteContacts?->isSiteContact($bare, $type, (string) $v) ?? false;
            if ($verdict === Attribution::PRACTICE) {
                $this->practice[] = (string) $f;
                continue;
            }
            if ($verdict === Attribution::OWN) {
                if ($known) { $this->siteContacts->forget($bare, $type, (string) $v); }
                continue;
            }
            if ($verdict === Attribution::SITE_CONTACT) {
                $this->siteContacts?->noteSiteContact($bare, $type, (string) $v, (string) $page['url'], $layout?->inSiteData($type, (string) $v) ?? false);
            } elseif (!$known) {
                continue;
            }
            $this->siteContacts?->noteDropped($bare, Attribution::SITE_CONTACT);
            unset($values[$f]);
        }
        return $values;
    }

    /**
     * The page's values less those it does not show as the entity's (Attribution\EntityOnPage),
     * on any page that is not the entity's own site (its home or contact page, a host its website
     * is on or named after it, the page it was captured from as a single record): all of them
     * when the page names it nowhere, and a contact value standing in another entry's block.
     *
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private function confirmed(array $page, Candidate $c, ReadTarget $t, array $values): array
    {
        $bare = PageLinks::bare((string) (parse_url((string) $page['url'], PHP_URL_HOST) ?: ''));
        $row = $t->row;
        $types = Attribution::contactTypes($t->ctx->schema);
        if ($values === [] || $bare === '' || $t->identity === '' || in_array($c->kind, ['site', 'contact'], true)
            || Attribution::ownSiteOf($row->fields, $types, $bare, $t->identity, (string) $page['url'])
            || (($row->source['source'] ?? '') === 'single-page' && PageLinks::bare((string) ($row->source['host'] ?? parse_url((string) ($row->source['url'] ?? ''), PHP_URL_HOST))) === $bare)) {
            return $values;
        }
        $layout = $this->layoutOf($page);
        if ($layout === null) {
            return $values;   // no page text to look in
        }
        $others = array_values(array_diff_key($this->entries[$bare] ?? [], [$row->id => true]));
        foreach (EntityOnPage::check($layout, $t->identity, $values, $types, $others) as $f => $why) {
            unset($values[$f]);
            $this->siteContacts?->noteDropped($bare, $why);
        }
        return $values;
    }

    /** The page's layout (its HTML, else its text), read once per page; null without a body. */
    private function layoutOf(array $page): ?PageLayout
    {
        $url = (string) $page['url'];
        $body = is_string($page['body'] ?? null) ? $page['body'] : '';
        if ($body === '') { return null; }
        $key = $url . "\0" . md5($body);
        if ($this->layout[0] !== $key) { $this->layout = [$key, PageLayout::of($body, $url)]; }
        return $this->layout[1];
    }

    /** @return array<string, array<string,string>> bare host => row id => name: the search's entries by the hosts they were seen on */
    private static function entriesByHost(FillStore $store): array
    {
        $id = \App\Lib\Harvester\Entity\Normalizer::identityFieldName($store->schema()) ?? '';
        $out = [];
        foreach ($store->allRows() as $r) {
            $name = is_scalar($r->fields[$id] ?? null) ? trim((string) $r->fields[$id]) : '';
            if ($r->reviewState === 'cut' || $name === '') { continue; }
            foreach (RowPages::rowHosts($r) as $h) { $out[$h][$r->id] = $name; }
        }
        return $out;
    }

    /** @return array<string,string> the entry's scalar values (a price's currency may sit beside it) */
    private static function scalars(array $entry): array
    {
        $out = [];
        foreach ($entry as $k => $v) {
            if (is_scalar($v)) { $out[(string) $k] = (string) $v; }
        }
        return $out;
    }

    /** @var list<array{0: FillStore, 1: string, 2: string, 3: string, 4: list<string>}> the outages this pass's reads met: store, row, via, key, fields */
    private array $owed = [];

    /**
     * The pass is over: the outages its reads met (read()) are recorded as the failed attempts they were, once each (the
     * field is tried again once, then left: AttemptRecord), unless the AI provider was down for the pass ($providerDown:
     * CampaignOrchestrator). A page that makes the provider fail every time is so left in time; an outage for everyone
     * records nothing. @return int the attempts recorded
     */
    public function settleAiFailures(bool $providerDown): int
    {
        $owed = $this->owed;
        $this->owed = [];
        if ($providerDown) { return 0; }
        $n = 0;
        foreach ($owed as [$store, $rowId, $via, $key, $fields]) {
            if ($store->update($rowId, static fn(DatasetRow $r): DatasetRow => $r->with(['notes' => AttemptRecord::record($r->notes, $via, $key, [], $fields)])) !== null) { $n++; }
        }
        return $n;
    }

    private function stopped(): bool
    {
        return ($this->readsLeft !== null && $this->readsLeft <= 0) || ($this->stop !== null && ($this->stop)());
    }

    private function countRead(): void
    {
        if ($this->readsLeft !== null) {
            $this->readsLeft--;
        }
    }
}
