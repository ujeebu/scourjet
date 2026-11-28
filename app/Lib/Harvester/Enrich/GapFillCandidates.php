<?php
namespace App\Lib\Harvester\Enrich;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Entity\{Normalizer, SchemaFields};

/**
 * The gap fill's pages for a row with empty fields not tried in this search:
 *  1. its detail page on a listing it was seen on, read as a record — unless every wanted field
 *     was read there by a detail read, or dropped on that host by the detail phase (its detail
 *     pages seldom or never gave them this search); the reader is told the fields it is read for,
 *     as the detail phase's reads are (a text view that hides them is read from the page HTML, a
 *     recipe's answer that leaves them out past the recipe: Read\UjeebuPageReader);
 *  2. for url, email and phone fields, and (parked: condition_columns) the conditions the request
 *     requires of every row, its own website (a website-like url field, never a listing host):
 *     the home page,
 *  3. then the first contact-like link found on it (app/Config/contact_links.json).
 *
 * A field counts as tried once a page that could give it was read: every wanted field for the
 * detail page (recorded as a detail read too: the detail phase never reads that page for them
 * again); the own site's fields only once the site itself was read (a stop between the two
 * reads leaves them for a later round). A field whose page was paid for but could not be read is
 * retried once in the search.
 */
final class GapFillCandidates implements CandidateProvider
{
    /** Field types the entity's own website is read for. */
    public const SITE_TYPES = ['url', 'email', 'phone'];

    private const DETAIL = 'detail';
    private const SITE = 'site';
    private const CONTACT = 'contact';

    /** @var ?callable(string $host): list<string> */
    private $dropped;

    /**
     * @param list<string>|null $only fill only these fields (a fill-only pass for a new column)
     * @param ?callable(string $host): list<string> $dropped the fields the detail phase dropped on a host
     */
    public function __construct(private readonly ?array $only = null, ?callable $dropped = null, private readonly bool $ownSiteFirst = false)
    {
        $this->dropped = $dropped;
    }

    public function via(): string
    {
        return AttemptRecord::FILL;
    }

    public function rows(FillStore $store): array
    {
        return $store->rows();
    }

    public function wanted(DatasetRow $row, ReadContext $ctx): array
    {
        return self::wantedFields($row, $ctx->schema, $ctx->key, $this->only);
    }

    /**
     * The empty fields of a row not yet tried under $key that a fill could give (only those in
     * $only when given). A url field that is not website-like is never wanted.
     *
     * @param list<string>|null $only
     * @return list<string>
     */
    public static function wantedFields(DatasetRow $row, array $schema, string $key, ?array $only = null): array
    {
        $tried = AttemptRecord::of($row);
        // A condition the request requires of every row that the row's pages leave unsettled (parked: condition_columns): a
        // value near it, a "no" only another page gives, or none. Its own page settles it, so it is wanted like an empty one.
        $conditions = \App\Lib\Harvester\Validators\RequestConditions::of($schema);
        $unsettled = $conditions === [] ? [] : array_keys(array_filter(\App\Lib\Harvester\Validators\RequestConditions::standing($row, $conditions, $schema),
            static fn(array $st): bool => $st['state'] === \App\Lib\Harvester\Validators\RequestConditions::OPEN));
        $out = [];
        // A value read only off the entity's own site (a listing, an aggregator) is wanted from its own site too, to be confirmed
        // there (primary_sources, parked): the own site's value then stands (Entity\MergePolicy).
        $confirm = self::toConfirm($row, $schema);
        foreach (SchemaFields::pageReadable($schema) as $name) {
            if ($only !== null && !in_array($name, $only, true)) {
                continue;
            }
            if (in_array($name, $confirm, true) && ($tried[$name][AttemptRecord::FILL][AttemptRecord::READ] ?? null) !== $key) {
                $out[] = $name;
                continue;
            }
            // A list a listing showed cut short is wanted like an empty one: the entity's own page completes it.
            if ((RowPages::isEmpty($row->fields[$name] ?? null) || RowPages::isIncomplete($row, $name) || in_array($name, $unsettled, true))
                && ($tried[$name][AttemptRecord::FILL][AttemptRecord::READ] ?? null) !== $key) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * The row's values to confirm on its own site (primary_sources, parked): filled, neither its identity nor a website, none of
     * whose sources is a page of its own site; [] when the change is off or the row has no own site.
     *
     * @return list<string>
     */
    public static function toConfirm(DatasetRow $row, array $schema): array
    {
        if (!\App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Entity\MergePolicy::PRIMARY_SWITCH)) { return []; }
        $websites = Normalizer::websiteFieldNames($schema);
        $own = '';
        foreach ($websites as $w) {
            $v = is_scalar($row->fields[$w] ?? null) ? trim((string) $row->fields[$w]) : '';
            if ($v === '') { continue; }
            $own = (string) preg_replace('/^www\./', '', strtolower((string) parse_url(preg_match('#^https?://#i', $v) === 1 ? $v : 'http://' . $v, PHP_URL_HOST)));
            break;
        }
        if ($own === '') { return []; }
        $identity = Normalizer::identityFieldName($schema);
        $out = [];
        foreach (SchemaFields::pageReadable($schema) as $name) {
            if ($name === $identity || in_array($name, $websites, true) || RowPages::isEmpty($row->fields[$name] ?? null)) { continue; }
            $onOwn = false;
            foreach ((array) ($row->fieldSources[$name] ?? []) as $e) {
                $h = (string) preg_replace('/^www\./', '', strtolower((string) parse_url((string) ($e['url'] ?? ''), PHP_URL_HOST)));
                if ($h !== '' && ($h === $own || str_ends_with($h, '.' . $own))) { $onOwn = true; break; }
            }
            if (!$onOwn) { $out[] = $name; }
        }
        return $out;
    }

    /**
     * The pages one attempt is expected to read for a row: its detail page (when it has a detail
     * link), and its own site's home page and contact page (when a url, email or phone field is
     * wanted and it has an own site).
     *
     * @param list<string> $want
     * @param ?callable(string $host): list<string> $dropped the fields the detail phase dropped on a host
     * @return array{detail: ?string, site: ?string, pages: int}
     */
    public static function plan(DatasetRow $row, array $schema, array $want, Normalizer $normalizer, ?callable $dropped = null): array
    {
        $detail = RowPages::detailLinks($row, $schema)[0] ?? null;
        $detail = $detail !== null && self::detailDone($row, $want, $detail, $dropped) ? null : $detail;
        $types = SchemaFields::types($schema);
        $conditions = \App\Lib\Harvester\Validators\RequestConditions::of($schema);
        $confirm = self::toConfirm($row, $schema);
        $site = array_filter($want, static fn($f) => in_array($types[$f] ?? '', self::SITE_TYPES, true) || isset($conditions[$f]) || in_array($f, $confirm, true)) !== []
            ? RowPages::ownSite($row->fields, $schema, $normalizer) : null;
        return ['detail' => $detail, 'site' => $site, 'pages' => ($detail !== null ? 1 : 0) + ($site !== null ? 2 : 0)];
    }

    public function next(ReadTarget $t): ?Candidate
    {
        if ($this->ownSiteFirst) { return $this->siteFirst($t); }
        $ctx = $t->ctx;
        // The values to confirm on the own site (primary_sources) are no detail page's to give.
        $confirm = array_values(array_intersect($t->want, self::toConfirm($t->row, $ctx->schema)));
        $detailWant = array_values(array_diff($t->want, $confirm));
        if ($t->step === 0) {
            $t->step = 1;
            $detail = $detailWant !== [] ? (RowPages::detailLinks($t->row, $ctx->schema)[0] ?? null) : null;
            if ($detail !== null && self::detailDone($t->row, $detailWant, $detail, $this->dropped)) {
                $t->tried = $detailWant;   // a detail read gave what it had, or the host's pages hold none of them
                $detail = null;
            }
            if ($detail !== null) {
                return new Candidate($detail, $detailWant, self::DETAIL, true);
            }
        }
        if ($t->step === 1) {
            $t->step = 2;
            // The conditions the request requires of every row (parked: condition_columns) are read on its own site too: its own page settles them.
            $conditions = \App\Lib\Harvester\Validators\RequestConditions::of($ctx->schema);
            $siteWant = array_values(array_filter($t->want, static fn($f) =>
                (!array_key_exists($f, $t->found) || in_array($f, $confirm, true)) && (in_array($ctx->types[$f] ?? '', self::SITE_TYPES, true) || isset($conditions[$f]) || in_array($f, $confirm, true))));
            $site = RowPages::ownSite($t->row->fields + $t->found, $ctx->schema, $ctx->normalizer, $ctx->websiteDirectories, $ctx->websiteHomes);
            if ($site !== null && $siteWant !== []) {
                $t->tried = array_values(array_diff($t->tried, $siteWant));   // tried only once the site is read
                return new Candidate($site, $siteWant, self::SITE);
            }
            return null;
        }
        if ($t->step === 2) {
            $t->step = 3;
            return $t->state[self::CONTACT] ?? null;
        }
        return null;
    }

    /**
     * A pass filling the candidates it holds (CampaignScheduler::fillFirst): the entity's own site
     * first, for every wanted field (its home page, then its contact page), then its detail page
     * on a listing for what is still missing.
     */
    private function siteFirst(ReadTarget $t): ?Candidate
    {
        $ctx = $t->ctx;
        if ($t->step === 0) {
            $t->step = 1;
            $site = RowPages::ownSite($t->row->fields, $ctx->schema, $ctx->normalizer, $ctx->websiteDirectories, $ctx->websiteHomes);
            if ($site !== null) {
                $t->tried = array_values(array_diff($t->tried, $t->want));   // tried only once the site is read
                return new Candidate($site, $t->want, self::SITE);
            }
        }
        if ($t->step === 1) {
            $t->step = 2;
            if (isset($t->state[self::CONTACT])) { return $t->state[self::CONTACT]; }
        }
        if ($t->step === 2) {
            $t->step = 3;
            $left = array_values(array_filter($t->want, static fn($f) => !array_key_exists($f, $t->found)));
            $detail = RowPages::detailLinks($t->row, $ctx->schema)[0] ?? null;
            if ($left !== [] && $detail !== null && !self::detailDone($t->row, $left, $detail, $this->dropped)) {
                return new Candidate($detail, $left, self::DETAIL, true);
            }
        }
        return null;
    }

    public function onPage(ReadTarget $t, Candidate $c, array $page): void
    {
        if ($c->kind !== self::CONTACT && $page['attempted'] && !$page['read']) {
            $t->failed = array_merge($t->failed, $c->fields);
        }
        if (!$page['read']) {
            return;
        }
        $t->reads[] = ['fields' => $page['values'], 'url' => $c->url];
        if ($c->kind === self::DETAIL) {
            $t->tried = array_values(array_unique(array_merge($t->tried, $c->fields)));   // the detail page could fill any of them
            $t->found = $page['values'] + $t->found;
            // The row's detail page was read for them: the detail phase never reads it for them again.
            $t->state[self::DETAIL] = $t->want;
        } else {
            $t->found += $page['values'];
        }
        if ($c->kind === self::SITE) {
            $t->tried = array_values(array_unique(array_merge($t->tried, $c->fields)));
            // A contact page is read for what is left of the contact details, never for a condition (parked: condition_columns).
            $left = array_values(array_diff($c->fields, array_keys($page['values']), array_keys(\App\Lib\Harvester\Validators\RequestConditions::of($t->ctx->schema))));
            $contact = $left !== [] ? PageLinks::contactLink($page['links'], $c->url) : null;
            if ($contact !== null) {
                $t->state[self::CONTACT] = new Candidate($contact, $left, self::CONTACT);
            }
        }
    }

    public function outcome(ReadTarget $t): ?array
    {
        $failed = array_values(array_diff(array_unique($t->failed), $t->tried));
        if ($t->tried === [] && $failed === []) {
            return null;
        }
        return ['read' => $t->tried, 'failed' => $failed, 'counted' => $t->tried !== [], 'for' => [],
            'also' => isset($t->state[self::DETAIL]) ? [AttemptRecord::DETAIL => $t->state[self::DETAIL]] : []];
    }

    /**
     * True when nothing is left for the gap fill on the detail page $url: every field of $want
     * was read there by a detail read, or dropped on its host by the detail phase.
     *
     * @param list<string> $want
     */
    private static function detailDone(DatasetRow $row, array $want, string $url, ?callable $dropped): bool
    {
        $tried = AttemptRecord::of($row);
        $gone = $dropped !== null ? $dropped(PageLinks::bare((string) parse_url($url, PHP_URL_HOST))) : [];
        foreach ($want as $f) {
            if (!isset($tried[$f][AttemptRecord::DETAIL][AttemptRecord::READ]) && !in_array($f, $gone, true)) {
                return false;
            }
        }
        return $want !== [];
    }
}
