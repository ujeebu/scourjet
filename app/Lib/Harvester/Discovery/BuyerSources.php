<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\IdentityTokens;
use App\Lib\Harvester\Judge\KindCheck;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Understanding\Assignment;

/**
 * Where the users or buyers of a product or category are named (the parked change buyer_sources, with
 * relation_direction on). A request whose rows are on the user or buyer side of a relation with something
 * (KindCheck::relationOf: "users that need X", "companies using X", "customers of X") finds few of them where
 * X is sold: its rows are named on the sellers' customer, case-study and testimonial pages, in job ads that name
 * the tool, in technology-usage directories and integration listings, and where a company says it uses it.
 *
 * - The planner is told to plan those places (RULE) and to write the searches that find X's sellers
 *   (vendor_queries), which the engine runs first: each seller found is a source, never a row. Its customer
 *   pages are found by a search of its own site (customerQuery) and read for the rows (Discoverer).
 * - Each row carries the evidence: the words of the page that name it as a user, quoted (the reader's
 *   _relation_quote, found on the page or dropped; a job ad's sentence naming the tool), kept in the row's
 *   notes (`evidence`), given to the row-kind net with its values; a row with none is kept, its identity
 *   flagged NO_EVIDENCE (RelevanceCuts).
 *
 * Generic: driven by the request's reading (the relation and its subject) and the words of
 * app/Config/buyer_sources.json; no product, site or use case is named in code.
 */
final class BuyerSources
{
    /** The parked change (app/Config/parked.json). */
    public const SWITCH = 'buyer_sources';

    /** The flag a row's identity carries when no page it was read from names it as a user (the workbook explains it). */
    public const NO_EVIDENCE = 'no_relation_evidence';

    /** Longest quote kept, in characters. */
    public const QUOTE_MAX = 300;

    /** A vendor search's cursor params: a web search whose results are sellers, never pages to read. */
    public const VENDORS = ['vendors' => true, 'search_type' => 'search'];

    /** The cursor params that are the engine's own, never sent to the search API (a lead's evidence rides along to its own page). */
    public const OWN_PARAMS = ['vendors' => true, 'vendor' => true, 'evidence' => true];

    /** What the planner is told when the rows are on the user or buyer side of a relation. */
    public const RULE = 'BUYER SOURCES — the rows are the users, buyers or customers of the subject (SOURCES.relation): they are named '
        . 'where users of it are named, seldom where it is sold. Plan those places: '
        . '(1) vendor_queries: 2 to 5 web searches that find the subject\'s sellers (the makers and vendors of it, or of its category '
        . 'when it is one: their own sites). The engine reads each seller\'s customer, case-study and testimonial pages for the rows; '
        . 'the sellers are sources, never rows. '
        . '(2) serp_inputs with search_type "jobs": job ads that name the subject or a tool of its category by name: the hiring company uses it. '
        . '(3) seed_queries for technology-usage directories and integration or marketplace listings that name the companies using a tool '
        . '("companies using <tool>", "<tool> integrations", "built with <tool>"). '
        . '(4) seed_queries for public mentions where a company says it uses it: engineering blogs, case studies, conference talks '
        . '("how we use <tool>", "<tool> case study"). '
        . 'Name the tools by name: resolve the subject to its main products from what you know of it, never a name you do not know.' . "\n";

    /** @var array<string, mixed>|null app/Config/buyer_sources.json */
    private static ?array $config = null;

    /** True when the search's rows are on the user or buyer side of a relation and the change is on (relation_direction on too). */
    public static function applies(array $sources): bool
    {
        return self::relation($sources) !== null;
    }

    /**
     * The relation the rows are the users or buyers by (KindCheck::relationOf: the request's reading, else the drafter's
     * sources.relation), null when the change is off or the rows are not on another side than the subject.
     *
     * @param array<string, mixed> $sources
     * @return ?array{word: string, subject: string}
     */
    public static function relation(array $sources): ?array
    {
        if (!Parked::on(self::SWITCH)) { return null; }
        $r = KindCheck::relationOf($sources, Assignment::fromArray($sources['understanding'] ?? null))['relation'] ?? null;
        return is_array($r) && trim((string) ($r['subject'] ?? '')) !== '' ? $r : null;
    }

    /** @return array<string, mixed> */
    private static function config(): array
    {
        return self::$config ??= (array) json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/buyer_sources.json'), true);
    }

    /** The planner's vendor searches kept at most. */
    public static function vendorQueries(): int { return max(1, (int) (self::config()['vendor_queries'] ?? 5)); }

    /** The sellers one vendor search gives at most. */
    public static function vendorsPerQuery(): int { return max(1, (int) (self::config()['vendors_per_query'] ?? 5)); }

    /** The sellers one pass reads the customer pages of at most. */
    public static function vendorsMax(): int { return max(1, (int) (self::config()['vendors_max'] ?? 12)); }

    /**
     * The search of a seller's own site for the pages that name its customers: site:<host> with the words such pages
     * are titled with, in English and in each of the search's languages (buyer_sources.json customer_pages).
     *
     * @param list<string> $languages the search's languages (primary codes)
     */
    public static function customerQuery(string $host, array $languages = []): string
    {
        $words = (array) (self::config()['customer_pages'] ?? []);
        $per = max(1, (int) (self::config()['words_per_language'] ?? 3));
        $terms = array_slice(array_values((array) ($words['en'] ?? ['customers'])), 0, $per);
        foreach ($languages as $l) {
            $l = strtolower(substr(trim((string) $l), 0, 2));
            if ($l === 'en' || !isset($words[$l])) { continue; }
            $terms = [...$terms, ...array_slice(array_values((array) $words[$l]), 0, $per)];
        }
        $terms = array_values(array_unique(array_filter(array_map(static fn($t): string => trim((string) $t), $terms), 'strlen')));
        $quoted = array_map(static fn(string $t): string => preg_match('/\s/u', $t) === 1 ? '"' . $t . '"' : $t, $terms);
        return 'site:' . self::bareHost($host) . ' (' . implode(' OR ', $quoted) . ')';
    }

    /** True when the host is a platform that reviews, compares, lists or discusses products (buyer_sources.json platforms): never a seller. */
    public static function isPlatform(string $hostOrUrl): bool
    {
        $h = self::bareHost($hostOrUrl);
        foreach ((array) (self::config()['platforms'] ?? []) as $p) {
            $p = self::bareHost((string) $p);
            if ($p !== '' && ($h === $p || str_ends_with($h, '.' . $p))) { return true; }
        }
        return false;
    }

    /** A host or URL's host, lower-cased, without "www.". */
    public static function bareHost(string $hostOrUrl): string
    {
        $h = str_contains($hostOrUrl, '/') ? (string) (parse_url($hostOrUrl, PHP_URL_HOST) ?: '') : $hostOrUrl;
        $h = strtolower(trim($h, ". \t"));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    /** True when the URL is on the host or one of its subdomains. */
    public static function onHost(string $url, string $host): bool
    {
        $u = self::bareHost($url);
        $h = self::bareHost($host);
        return $u !== '' && $h !== '' && ($u === $h || str_ends_with($u, '.' . $h));
    }

    /**
     * True when an entry read on a seller's customer page is that seller itself (its own site's link, or its name the
     * site's name): a seller is a source here, never a row.
     *
     * @param array<string, mixed> $data the entry's values
     */
    public static function isVendor(array $data, string $vendorHost, ?string $identityField): bool
    {
        $vendor = self::bareHost($vendorHost);
        if ($vendor === '') { return false; }
        foreach ($data as $v) {
            if (!is_string($v) || trim($v) === '') { continue; }
            $v = trim($v);
            $url = preg_match('#^https?://#i', $v) === 1 ? $v : (preg_match('/^(?:www\.)?[a-z0-9-]+(?:\.[a-z0-9-]+)+(?:\/\S*)?$/i', $v) === 1 ? 'https://' . $v : null);
            if ($url !== null && self::onHost($url, $vendor)) { return true; }
        }
        $name = $identityField !== null && is_scalar($data[$identityField] ?? null) ? str_replace(' ', '', IdentityTokens::fold((string) $data[$identityField])) : '';
        return $name !== '' && $name === self::siteName($vendor);
    }

    /** A site's name as its address writes it: the label before its suffix ("vendor" of "app.vendor.test"), a country's second-level suffix ("co", "com") skipped. */
    public static function siteName(string $host): string
    {
        $labels = array_values(array_filter(explode('.', self::bareHost($host)), 'strlen'));
        if (count($labels) < 2) { return $labels[0] ?? ''; }
        array_pop($labels);
        // A second-level suffix ("co", "com" before a country code) is the suffix's, not the site's.
        if (count($labels) >= 2 && in_array(end($labels), ['co', 'com', 'org', 'net', 'ac', 'gov', 'edu', 'or', 'ne', 'go'], true)) { array_pop($labels); }
        return str_replace('-', '', (string) end($labels));
    }

    /** The evidence words compared folded: lower case, every run of other characters one space. */
    private static function fold(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
    }

    /** True when the quote is on the page (folded: case, spacing, punctuation and markup aside). */
    public static function onPage(string $quote, string $pageText): bool
    {
        $q = self::fold($quote);
        return $q !== '' && str_contains(' ' . self::fold($pageText) . ' ', ' ' . $q . ' ');
    }

    /** A quote cut to QUOTE_MAX characters, its spacing folded. */
    public static function clip(string $quote): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $quote)), 0, self::QUOTE_MAX);
    }

    /**
     * The sentence of a job ad that names what its query searched for (every word of the query, else its longest),
     * as the ad writes it: the evidence that the hiring company uses it. '' when none does.
     */
    public static function jobQuote(string $title, string $description, string $query): string
    {
        $words = array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}+#.]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            static fn(string $w): bool => mb_strlen(trim($w, '.')) >= 3)));
        if ($words === []) { return ''; }
        usort($words, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $sentences = array_values(array_filter(array_map('trim', preg_split('/(?<=[.!?])\s+|\n+/u', trim($title) . "\n" . trim($description)) ?: []), 'strlen'));
        $has = static fn(string $s, string $w): bool => str_contains(' ' . self::fold($s) . ' ', ' ' . self::fold($w) . ' ');
        foreach ($sentences as $s) {
            if (array_filter($words, static fn(string $w): bool => !$has($s, $w)) === []) { return self::clip($s); }
        }
        foreach ($sentences as $s) {
            if ($has($s, $words[0])) { return self::clip($s); }
        }
        return '';
    }

    /**
     * What the reader is told when the rows are the users or buyers of a subject: quote the page's words that name each
     * entry as one (`_relation_quote`), never infer it.
     *
     * @param array{word: string, subject: string} $relation
     */
    public static function readerLine(array $relation, string $whose = 'entry'): string
    {
        $subject = trim((string) ($relation['subject'] ?? ''));
        $word = trim((string) ($relation['word'] ?? ''));
        return "\nRELATION: the rows are " . ($word !== '' ? $word : 'users') . " of {$subject}. In _relation_quote, copy exactly the words of the page "
            . "(one sentence at most) that show this {$whose} itself uses, buys or needs {$subject} (or a product of it by name), and leave it empty "
            . "when the page does not show it. Never infer it from what the {$whose} is or does, and never quote words about another entry or about "
            . 'the site presenting it.';
    }

    /**
     * A lead's evidence (an entry its listing only names, followed to its own page): the listing's words naming it a user and
     * the listing, carried to the follow-up ([] when it has none). @return array{evidence?: array{quote: string, url: string}}
     */
    public static function leadEvidence(array $provenance, string $listingUrl): array
    {
        $q = is_string($provenance['relation_quote'] ?? null) ? trim($provenance['relation_quote']) : '';
        return $q !== '' ? ['evidence' => ['quote' => $q, 'url' => (string) ($provenance['relation_quote_url'] ?? $listingUrl)]] : [];
    }

    /** The evidence a row carries: the page's words naming it a user, and the page (notes.evidence), null when it has none. @return ?array{quote: string, url: string} */
    public static function evidence(DatasetRow $row): ?array
    {
        $e = $row->notes['evidence'] ?? null;
        return is_array($e) && is_string($e['quote'] ?? null) && trim($e['quote']) !== '' ? ['quote' => (string) $e['quote'], 'url' => (string) ($e['url'] ?? '')] : null;
    }

    /** The values the row-kind net judges a row by: its own, and the quote naming it a user when it has one. @return array<string, mixed> */
    public static function checkValues(DatasetRow $row): array
    {
        $e = self::evidence($row);
        return $row->fields + ($e !== null ? ['relation_evidence' => $e['quote']] : []);
    }
}
