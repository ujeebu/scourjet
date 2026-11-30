<?php
namespace App\Lib\Harvester;

use App\Lib\Harvester\Enrich\PageLinks;
use App\Lib\Harvester\Entity\Normalizer;
use App\Lib\Harvester\Extract\PageFields;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;

/**
 * Escalation: fetch a row's detail page cheaply (no-JS scrape, ~1 credit) and pull
 * contact fields that aren't on the listing — phone from tel:/itemprop="telephone"
 * links (often CSS-hidden behind a "show number" button) and email from mailto:.
 * Deterministic field extraction is delegated to PageFields (shared with SingleRecordExtractor).
 *
 * The second parameter is now a list<Field> (contact-role Field objects from the schema).
 * Extraction is dispatched by type/role — not by English field names — so the enricher
 * works for any locale's schema.
 *
 * Enrichment is an OPTIONAL phase, controlled per dataset via the `enrich` mode:
 *   - 'auto' (default): fetch a row's detail page ONLY when a contact field is still empty.
 *     A complete listing (or a schema with no contact fields) needs no detail-page hit, so
 *     no credits are spent. Since the enricher never overwrites a populated field, this is a
 *     strict cost win over always fetching.
 *   - 'off': never fetch. Listing-only collection — the cheapest mode, for objectives whose
 *     listing already carries every needed field.
 */
final class RowEnricher
{
    /** Site guides: hosts they mark blocked or login-walled are never fetched; partial ones go via auto proxy. */
    private ?UjeebuKnowledge $knowledge = null;
    /** @var callable|null fn(array{stage:string,message:string,url:string}): void */
    private $onNotice = null;
    /** @var array<string,true> hosts skipped as blocked for scraping */
    private array $skipped = [];

    public function __construct(private readonly \App\Lib\Harvester\Provider\ScrapeProvider $scraper, private readonly string $mode = 'auto') {}

    /** The search's saved pages: a detail page read is saved there, and one saved is read from it (never paid twice). */
    private ?\App\Lib\Harvester\Read\PageCache $cache = null;

    /** Mode the enrichment's reads are saved under (a fetch with JS, kept apart from the reader's modes). */
    public const CACHE_MODE = 'enrich';

    public function useCache(?\App\Lib\Harvester\Read\PageCache $cache): void
    {
        $this->cache = $cache;
    }

    /** The country each detail page is read from (Read\PageCountry), sent with its read and kept in its saved copy's mode (null: none). */
    private ?\App\Lib\Harvester\Read\PageCountry $country = null;

    public function useCountry(?\App\Lib\Harvester\Read\PageCountry $country): void
    {
        $this->country = $country;
    }

    /** The mode $url's read is saved under: CACHE_MODE, with the country it is read from (a page that needs none: CACHE_MODE as it was). */
    private function cacheMode(string $url): string
    {
        return self::CACHE_MODE . \App\Lib\Harvester\Read\PageCountry::modeSuffix($this->country?->of($url));
    }

    /**
     * The options $url is read with: its site's access settings, rendered (read as served first when the page role starts on
     * a provider that renders only a page that needs it: Settings\Routing::pagesStartPlain), from the country it needs.
     * @return array<string, mixed>
     */
    private function readOpts(string $url, ?\App\Lib\Harvester\Knowledge\SiteGuide $site): array
    {
        $opts = array_merge($site?->accessSettings() ?? [], ['js' => \App\Lib\Settings\Routing::current()?->pagesStartPlain() ? 0 : 1]);
        return $this->country?->apply($url, $opts) ?? $opts;
    }

    public function useKnowledge(?UjeebuKnowledge $knowledge): void
    {
        $this->knowledge = $knowledge;
    }

    /** @var array<string,string> hosts never fetched this pass, beyond the site guides (hosted: host => blocked | login_wall) */
    private array $unreachable = [];

    /** More hosts never fetched this pass, like the ones the site guides mark blocked. @param array<string,string> $hosts */
    public function skipUnreachable(array $hosts): void
    {
        $this->unreachable = $hosts;
    }

    /** Hook for "skipped <host>: blocked for scraping" (once per host). */
    public function onNotice(?callable $cb): void
    {
        $this->onNotice = $cb;
    }

    /** @return list<string> hosts never fetched because the site guides say they block scraping */
    public function skippedHosts(): array
    {
        return array_keys($this->skipped);
    }

    /** @param list<Field> $contactFields Contact-role Field objects from the job schema. */
    /** @var array<string, true> the pages whose site answered a 4xx this pass: not read again */
    private array $refused = [];

    public function enrich(Row $row, array $contactFields): Row
    {
        if ($this->mode === 'off') {
            return $row; // enrichment disabled for this dataset — listing-only, no fetch
        }
        $url = $row->detailUrl();   // url data field, else engine-captured provenance detail link
        if ($url === null) {
            return $row;
        }

        // Only the contact fields still empty on this row are worth a detail-page fetch. If
        // none are missing (complete listing, or no contact fields in the schema), skip the
        // fetch entirely — the enricher never overwrites populated values, so a fetch would be
        // pure cost. This is what makes 'auto' cost-aware.
        $missing = [];
        foreach ($contactFields as $field) {
            if ($field instanceof Field && empty($row->data[$field->name])) {
                $missing[] = $field;
            }
        }
        if ($missing === []) {
            return $row;
        }

        $site = $this->knowledge?->site((string) $url);
        $offLimits = $site !== null && $site->isOffLimits() ? $site->domain : \App\Lib\Harvester\Discovery\ListedHosts::match($this->unreachable, (string) $url);
        if ($offLimits !== null) {
            if (!isset($this->skipped[$offLimits])) {
                $this->skipped[$offLimits] = true;
                if ($this->onNotice !== null) {
                    ($this->onNotice)(['stage' => 'skipped', 'url' => (string) $url, 'message' => "skipped {$offLimits}: blocked for scraping"]);
                }
            }
            return $row;
        }

        // A page whose site answered a 4xx earlier in this pass (missing, or refusing us) is not asked again.
        if (isset($this->refused[(string) $url])) {
            return $row;
        }
        // Its own saved fetch, else the same page HTML another read of this search saved rendered (one fetch per page per search),
        // read from the same country (Read\PageCountry: none for most pages).
        $saveAs = $this->cacheMode((string) $url);
        $country = $this->country?->of((string) $url);
        $saved = $this->cache?->get((string) $url, $saveAs)
            ?? $this->cache?->getAccepted((string) $url, static fn(string $m): bool => $m !== $saveAs
                && \App\Lib\Harvester\Read\UjeebuPageReader::servesHtmlRead($m, true, $country));
        /** A page read now that the stub test set aside (not saved yet): saved below if it gives a value after all. */
        $setAside = null;
        if (is_string($saved['body'] ?? null) && $saved['body'] !== '') {
            $html = $saved['body'];
        } else {
            try {
                $html = $this->scraper->fetch((string) $url, $this->readOpts((string) $url, $site));
            } catch (\Throwable $e) {
                // The site's own 4xx answer is final for this pass (Provider\EscalatingScrapeProvider::siteAnswer).
                if (\App\Lib\Harvester\Provider\EscalatingScrapeProvider::siteAnswer($e->getMessage()) !== null) { $this->refused[(string) $url] = true; }
                return $row; // a slow/failed detail page must never abort the run (spec §13)
            }
            // Saved like every other read (within the cache's caps), so what it gave stays checkable;
            // a blocked page, a consent wall or an empty shell is not (PageCache, Read\Traceability).
            if (!\App\Lib\Harvester\Read\Traceability::isStub($html)) {
                $this->cache?->put((string) $url, $saveAs, $html, 0, 'enrich');
            } else {
                $setAside = $html;
            }
        }
        $row = $this->fill($row, $missing, $html, (string) $url);
        $this->tally((string) $url, $missing, $row);
        // The page read anyway is evidence for the fields the enrichment does not fill (a website that is no contact
        // column, enrichment_evidence with meta_website_evidence): looked for on it, counted, never written, so the detail
        // phase learns whether the host's pages hold them before its LLM reads them again for them.
        if ($this->evidenceOnly !== [] && \App\Lib\Harvester\Parked::on('enrichment_evidence') && \App\Lib\Harvester\Parked::on('meta_website_evidence')) {
            $more = array_values(array_filter($this->evidenceOnly, static fn(Field $f): bool => empty($row->data[$f->name])));
            if ($more !== []) { $this->tally((string) $url, $more, $this->fill(clone $row, $more, $html, (string) $url)); }
        }
        // A short page the stub test set aside that still gave a value (a directory's detail page of a few hundred
        // characters: its phone) is no empty shell: it is the value's page, saved so the value stays checkable, and a
        // replay of the run reads it as the run did (unsaved and unrecorded, the replay refused it and lost the value).
        if ($setAside !== null && array_filter($missing, static fn(Field $f): bool => !empty($row->data[$f->name])) !== []) {
            $this->cache?->put((string) $url, $saveAs, $setAside, 0, 'enrich');
        }
        return $row;
    }

    /**
     * @var array<string, array<string, array{0: int, 1: int}>> bare host => field => [its rows' own pages read for the
     *      field this pass, those that gave it]: only the fields this read takes from a page whatever its markup (yieldTypes())
     */
    private array $yield = [];

    /** @var list<Field> the schema's fields this read is evidence for though it does not fill them (evidenceFrom()) */
    private array $evidenceOnly = [];

    /**
     * The schema's fields that are no contact column but that this read takes from a page whatever its markup (a website
     * with role meta): the pages the enrichment reads anyway count toward what the host's detail pages hold for them
     * (enrichment_evidence with meta_website_evidence), and they are never written by it. @param list<Field> $schema
     */
    public function evidenceFrom(array $schema): void
    {
        $this->evidenceOnly = array_values(array_filter($schema, static fn($f): bool => $f instanceof Field && $f->role !== 'contact' && self::yieldTypes($f)));
    }

    /**
     * Field types this read takes from a page whatever its markup, so a page that gave none of it says the page holds
     * none: a phone (a tel: link, an international number, a labelled one in the text) and the entity's own website (a
     * link labelled as its site). An email (mailto: only) and an address (markup only) are not: the reading LLM may
     * still find them in the text.
     */
    private static function yieldTypes(Field $f): bool
    {
        $type = strtolower($f->type);
        return $type === 'phone' || ($type === 'url' && in_array($f->name, Normalizer::websiteFieldNames([$f]), true));
    }

    /** Count what the page of $url gave the row's missing fields this read takes whatever the markup. @param list<Field> $missing */
    private function tally(string $url, array $missing, Row $row): void
    {
        $host = \App\Lib\Harvester\Enrich\PageLinks::bare((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') { return; }
        foreach ($missing as $f) {
            if (!self::yieldTypes($f)) { continue; }
            $c = $this->yield[$host][$f->name] ?? [0, 0];
            $this->yield[$host][$f->name] = [$c[0] + 1, $c[1] + (empty($row->data[$f->name]) ? 0 : 1)];
        }
    }

    /**
     * What the rows' own pages on $host gave each field since the last call (field => [pages read for it, pages that
     * gave it]), taken: the detail phase's evidence that a host's detail pages hold a field (the parked change
     * enrichment_evidence).
     *
     * @return array<string, array{0: int, 1: int}>
     */
    public function takeYield(string $host): array
    {
        $h = \App\Lib\Harvester\Enrich\PageLinks::bare($host);
        $out = $this->yield[$h] ?? [];
        unset($this->yield[$h]);
        return $out;
    }

    /** The missing contact fields read from the page's HTML (never one already filled). @param list<Field> $missing */
    private function fill(Row $row, array $missing, string $html, string $url): Row
    {
        // The listing's host and the row's source page are never the entity's own site.
        $listingHosts = array_values(array_filter([
            (string) parse_url((string) $url, PHP_URL_HOST),
            (string) parse_url((string) ($row->provenance['url'] ?? ''), PHP_URL_HOST),
        ]));
        foreach ($missing as $field) {
            $type = strtolower($field->type);
            if ($type === 'url') {
                // Only the entity's own external link: one labelled as its website (a lone unrelated link is none).
                if (in_array($field->name, Normalizer::websiteFieldNames([$field]), true)) {
                    $value = PageLinks::ownLink(PageLinks::links('', $html, (string) $url), (string) $url, [],
                        new Normalizer([], $listingHosts), '');
                    // A site address made of a hash (a teaser's stand-in for the hidden one) is none (Validators\MaskedValue).
                    if ($value !== null && \App\Lib\Harvester\Strictness::on('masked_value') && \App\Lib\Harvester\Validators\MaskedValue::is($value, 'url')) { $value = null; }
                    if ($value !== null) {
                        $row->data[$field->name] = $value;
                        $row->provenance['field_urls'][$field->name] = (string) $url;
                    }
                }
                continue;
            }
            if ($type === 'phone') {
                $value = PageFields::phone($html);
            } elseif ($type === 'email') {
                $value = PageFields::email($html);
            } elseif ($field->role === 'contact') {
                // generic contact-role field (e.g. address, adresse, عنوان …)
                $value = PageFields::address($html);
            } else {
                continue; // not a type or role we know how to extract
            }
            // A value the page masks, or shows with a mask glued to it ("+21252220" of "+21252220<span>xxxx</span>"), is none.
            if ($value !== null && \App\Lib\Harvester\Strictness::on('masked_value')
                && (\App\Lib\Harvester\Validators\MaskedValue::is((string) $value, $type) || \App\Lib\Harvester\Validators\MaskedValue::maskedOnPage((string) $value, $html))) {
                $row->provenance['masked'][$field->name] = ['value' => (string) $value, 'why' => \App\Lib\Harvester\Validators\MaskedValue::MASK_RUN];
                $value = null;
            }
            if ($value !== null) {
                $row->data[$field->name] = $value;
                $row->provenance['field_urls'][$field->name] = (string) $url;   // read from the entity's own page, not the listing
            }
        }
        return $row;
    }
}
