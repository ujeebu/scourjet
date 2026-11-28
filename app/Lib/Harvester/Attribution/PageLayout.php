<?php
namespace App\Lib\Harvester\Attribution;

use App\Lib\Harvester\Entity\IdentityTokens;

/**
 * A page read for whose its values are: its text in reading order (HTML: the body's text with
 * the attribute values of each element at its place, so a tel: link or an href stands where its
 * card is; markdown or text as it is), where its chrome stands (the site's own frame: header,
 * footer, navigation, app/Config/attribution.json), what the site says of itself in its
 * structured data (an Organization or WebSite node on its own host), and the labels the page
 * gives itself (its title, its H1s, its breadcrumb trail).
 *
 * Values are looked up by type the way Read\Traceability traces them: a phone by the last
 * MATCH_DIGITS digits of its number among the page's digit runs, an email by its address, a
 * url by its host and path, a name by its words of 3 letters or more that are no title.
 * Offsets are byte offsets into text().
 */
final class PageLayout
{
    private const MATCH_DIGITS = 8;
    /** A word on the page this many times or more is the page's own, not one entity's (as Traceability). */
    private const PAGE_GENERIC = 5;
    /** Elements whose content is never read. */
    private const SKIP = ['script', 'style', 'noscript', 'template', 'svg', 'head', 'iframe', 'select'];
    /** Elements that join their neighbours' text (a number split over two tags reads whole). */
    private const INLINE = ['b', 'i', 'u', 'em', 'strong', 'span', 'small', 'sup', 'sub', 'mark', 'font', 'abbr', 'bdi', 'bdo'];
    /** Attributes that never hold a value of the page's data. */
    private const SKIP_ATTRS = ['class', 'id', 'style', 'src', 'srcset', 'sizes', 'width', 'height', 'loading', 'rel', 'target', 'type',
        'role', 'd', 'viewbox', 'xmlns', 'fill', 'stroke', 'decoding', 'fetchpriority', 'tabindex', 'lang', 'dir', 'name', 'itemprop', 'itemscope', 'itemtype'];

    /** The properties of the site's own structured-data node that hold its contact details. */
    private const SITE_CONTACT_KEYS = ['telephone', 'email', 'faxNumber', 'contactPoint', 'url', 'sameAs'];

    private string $text = '';
    /** @var list<array{0:int,1:int}> chrome ranges in text() */
    private array $chromeRanges = [];
    /** @var list<array{0:int,1:int}> the page's parts in text(): its block elements (HTML), its heading sections (markdown) */
    private array $parts = [];
    /** @var list<array{0:int,1:int,2:int}> repeated sibling elements in text(), with their kind (items()) */
    private array $items = [];
    /** @var list<string> each kind of items' signature */
    private array $kinds = [];
    /** @var list<array{0:int,1:int}> where the page's own labels stand in text(): its H1s and breadcrumb trails (markdown: its first-level headings) */
    private array $labelRanges = [];
    /** @var list<array{0:int,1:int}> the page's main content in text(): main, article, role=main */
    private array $mainRanges = [];
    /** The values of the site's own structured-data nodes. */
    private string $site = '';
    /** @var list<string> */
    private array $labels = [];
    /**
     * The name words in order, as three lists (a list of small arrays would take several times
     * the memory on a long page): each word, where it starts and where it ends in text(); null
     * until first asked for.
     * @var ?array{0: list<string>, 1: list<int>, 2: list<int>}
     */
    private ?array $words = null;
    /** @var array<string,int> name word => times on the page */
    private array $wordCounts = [];
    /** @var ?list<array{0:string,1:int}> digit runs with their offsets */
    private ?array $runs = null;
    private ?string $lower = null;
    private bool $html = false;
    private string $url = '';

    /** A page's text is read to this many bytes (its scripts and styles are never read). */
    public const MAX_TEXT_BYTES = 1_000_000;

    /** Recent pages' layouts, kept by the memory they take (lookup indexes built later included). */
    private static ?\App\Lib\Harvester\Read\PageMemo $memo = null;
    /** This layout's key in the memo. */
    private string $key = '';
    /** The bytes text() is read to. */
    private int $cap = self::MAX_TEXT_BYTES;

    private function __construct() {}

    /** The page ($body: its HTML, or its markdown or text) as read from $url. */
    public static function of(string $body, string $url = ''): self
    {
        $cap = \App\Lib\Harvester\Read\PageInProgress::textCap(self::MAX_TEXT_BYTES);
        $key = md5($url . "\0" . $body) . ':' . $cap;
        self::$memo ??= new \App\Lib\Harvester\Read\PageMemo();
        return self::$memo->get($key, static function () use ($key, $cap, $body, $url): self {
            $l = new self();
            $l->key = $key;
            $l->cap = $cap;
            $l->url = self::unwrap($url);
            if (preg_match('/<(?:html|body|div|p|a|span|table|li|section|article)\b/i', $body) === 1) {
                $l->html = true;
                $l->readHtml(mb_scrub($body, 'UTF-8'));
            } else {
                $l->text = self::asciiDigits(mb_scrub(substr($body, 0, $cap), 'UTF-8'));
                $l->readMarkdown();
            }
            return $l;
        });
    }

    /** The memory the kept layouts take (at most PageMemo::BUDGET_BYTES). */
    public static function keptBytes(): int
    {
        return self::$memo?->bytes() ?? 0;
    }

    /** Forget the kept layouts (a page step is over). */
    public static function forget(): void
    {
        self::$memo?->clear();
    }

    /** What $build adds to this layout (a lookup index built on first use) counts toward its memo's budget. */
    private function grown(callable $build): mixed
    {
        $before = memory_get_usage();
        $v = $build();
        self::$memo?->charge($this->key, memory_get_usage() - $before);
        return $v;
    }

    public function isHtml(): bool { return $this->html; }

    /**
     * The page's own address: the address it was read from, or, when that was a redirect link
     * (app/Config/attribution.json redirect_hosts: a search engine's or a social network's
     * outgoing link), the address it carries in its query (redirect_params) or the page's
     * canonical address.
     */
    public function url(): string { return $this->url; }

    /** The bare host of url(). */
    public function host(): string { return self::bareHost($this->url); }

    /** True for a redirect link: on a redirect host (redirect_hosts), with a path or a query. */
    public static function isRedirect(string $url): bool
    {
        $host = self::bareHost($url);
        if ($host === '') { return false; }
        foreach (self::vocabulary()['redirect_hosts'] as $h) {
            $match = str_ends_with($h, '.') ? (str_starts_with($host, $h) || str_contains($host, '.' . $h)) : ($host === $h || str_ends_with($host, '.' . $h));
            if ($match && (trim((string) parse_url($url, PHP_URL_PATH), '/') !== '' || (string) parse_url($url, PHP_URL_QUERY) !== '')) { return true; }
        }
        return false;
    }

    /** A redirect link's target when its query carries it as a plain address; else the url as it is. */
    public static function unwrap(string $url): string
    {
        if (!self::isRedirect($url)) { return $url; }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        foreach (self::vocabulary()['redirect_params'] as $p) {
            $v = is_string($q[$p] ?? null) ? trim($q[$p]) : '';
            if (preg_match('#^https?://#i', $v) === 1 && !self::isRedirect($v)) { return $v; }
        }
        return $url;
    }

    /** True when the page is its site's home page: no path, or only a language segment or an index file. */
    public function isHomePage(): bool
    {
        $path = trim((string) parse_url($this->url, PHP_URL_PATH), '/');
        return $this->url !== '' && preg_match('#^(?:[a-z]{2}(?:[-_][a-z]{2})?)?(?:/?index\.[a-z]+)?$#i', $path) === 1 && (string) parse_url($this->url, PHP_URL_QUERY) === '';
    }

    public function text(): string { return $this->text; }

    /** @return list<string> the page's labels: its title and each of its parts, its H1s, its breadcrumb's items */
    public function labels(): array { return $this->labels; }

    /** @return list<array{0:int,1:int}> */
    public function chromeRanges(): array { return $this->chromeRanges; }

    /** @return list<array{0:int,1:int}> the page's parts (block elements, or markdown heading sections), as ranges of text() */
    public function parts(): array { return $this->parts; }

    /** @return list<array{0:int,1:int}> where the page's own labels stand in text() (H1s, breadcrumb trails; markdown first-level headings) */
    public function labelRanges(): array { return $this->labelRanges; }

    /** @return list<array{0:int,1:int}> the page's main content (main, article, role=main) in text(); empty when it marks none */
    public function mainRanges(): array { return $this->mainRanges; }

    /** True when the site's own structured data (an Organization or WebSite node on its host) gives the value as its contact. */
    public function inSiteData(string $type, string $value): bool
    {
        return in_array($type, ['phone', 'email', 'url'], true) && trim($value) !== '' && $this->site !== '' && $this->onText($type, $value, $this->site);
    }

    /**
     * The page's items: block elements repeated as siblings of one kind (HTML list items, a
     * listing's cards, table rows), as ranges of text() with a number shared by the siblings of
     * one kind under one parent. Empty for markdown or text.
     *
     * @return list<array{0:int,1:int,2:int}>
     */
    public function items(): array { return $this->items; }

    /**
     * Where a value of $type stands in text().
     *
     * @return list<int>
     */
    public function positions(string $type, string $value): array
    {
        $value = trim($value);
        if ($value === '') { return []; }
        return match ($type) {
            'phone' => $this->phonePositions($value, $this->digitRuns()),
            'email' => self::substrPositions($this->lower(), mb_strtolower($value)),
            'url' => self::urlPositions($this->lower(), $value),
            default => [],
        };
    }

    /**
     * True when the site shows a value of $type as its own: in its chrome (a chrome range that
     * holds none of $names, the names of the entities the page is about) or in its own
     * structured data.
     *
     * @param list<string> $names
     */
    public function inChrome(string $type, string $value, array $names = []): bool
    {
        if (!in_array($type, ['phone', 'email', 'url'], true) || trim($value) === '') { return false; }
        if ($this->site !== '' && $this->onText($type, $value, $this->site)) { return true; }
        $ranges = $this->chromeRanges;
        if ($ranges === []) { return false; }
        $anchors = [];
        foreach ($names as $n) { foreach ($this->nameAnchors((string) $n) as $a) { $anchors[] = $a; } }
        foreach ($this->positions($type, $value) as $p) {
            foreach ($ranges as [$s, $e]) {
                if ($p < $s || $p >= $e) { continue; }
                foreach ($anchors as $a) {
                    if ($a >= $s && $a < $e) { continue 2; }   // the element holds an entity's name: content
                }
                return true;
            }
        }
        return false;
    }

    /**
     * Where an entity's name stands: its words of 3 letters or more that are no title, as
     * written; else two of them side by side (either order, at most one word between), neither
     * repeated all over the page. A one-word name the page repeats all over stands nowhere.
     *
     * @return list<int>
     */
    public function nameAnchors(string $name): array
    {
        return array_column($this->nameSpans($name), 0);
    }

    /**
     * Where an entity's name stands (nameAnchors()), each from its first word's start to its
     * last word's end; $asWritten: only where its words stand as written (no pair of them).
     *
     * @return list<array{0:int, 1:int}>
     */
    public function nameSpans(string $name, bool $asWritten = false): array
    {
        $seq = self::nameWords($name);
        if ($seq === []) { return []; }
        [$words, $starts, $ends] = $this->words();
        // A one-word name the page repeats all over ("Make" in an article) tells no place apart.
        if (count($seq) === 1 && ($this->wordCounts[$seq[0]] ?? 0) >= self::PAGE_GENERIC) { return []; }
        $n = count($words);
        $k = count($seq);
        $out = [];
        for ($i = 0; $i + $k <= $n; $i++) {
            for ($j = 0; $j < $k; $j++) {
                if ($words[$i + $j] !== $seq[$j]) { continue 2; }
            }
            $out[] = [$starts[$i], $ends[$i + $k - 1]];
        }
        if ($out !== [] || $k === 1 || $asWritten) { return $out; }
        $seen = [];
        for ($x = 0; $x + 1 < $k; $x++) {
            [$a, $b] = [$seq[$x], $seq[$x + 1]];
            if ($a === $b || ($this->wordCounts[$a] ?? 0) >= self::PAGE_GENERIC || ($this->wordCounts[$b] ?? 0) >= self::PAGE_GENERIC) { continue; }
            for ($i = 0; $i + 1 < $n; $i++) {
                foreach ([1, 2] as $gap) {
                    if ($i + $gap >= $n) { continue; }
                    $p = $words[$i];
                    $q = $words[$i + $gap];
                    if ((($p === $a && $q === $b) || ($p === $b && $q === $a)) && !isset($seen[$starts[$i]])) {
                        $seen[$starts[$i]] = true;
                        $out[] = [$starts[$i], $ends[$i + $gap]];
                        continue 2;
                    }
                }
            }
        }
        usort($out, static fn(array $x, array $y): int => $x[0] <=> $y[0]);
        return $out;
    }

    /** @return list<string> a text's words of 3 letters or more that are no title, folded, in order */
    public static function nameWords(string $text): array
    {
        static $titles = null;
        $titles ??= array_fill_keys(array_map(static fn(string $h): string => IdentityTokens::fold($h), IdentityTokens::honorifics()), true);
        return array_values(array_filter(IdentityTokens::sequence($text), static fn(string $t): bool => mb_strlen($t) >= 3 && !isset($titles[$t])));
    }

    /** A url's comparable form: its host without www and its path without a trailing slash, lowercased ('' when it has no host). */
    public static function urlKey(string $value): string
    {
        $v = trim($value);
        if ($v === '') { return ''; }
        $u = preg_match('#^[a-z][a-z0-9+.-]*://#i', $v) === 1 ? $v : 'http://' . ltrim($v, '/');
        $host = strtolower((string) (parse_url($u, PHP_URL_HOST) ?: ''));
        if ($host === '') { return ''; }
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        $path = rtrim(strtolower((string) (parse_url($u, PHP_URL_PATH) ?? '')), '/');
        return $host . $path;
    }

    /** A value's comparable form by type ('' when it has none): a phone's last digits, an email lowercased, a url's key. */
    public static function valueKey(string $type, string $value): string
    {
        return match ($type) {
            'phone' => strlen($d = preg_replace('/\D+/', '', $value) ?? '') >= 6 ? 'phone:' . substr($d, -self::MATCH_DIGITS) : '',
            'email' => trim($value) !== '' ? 'email:' . mb_strtolower(trim($value)) : '',
            'url' => ($k = self::urlKey($value)) !== '' ? 'url:' . $k : '',
            default => '',
        };
    }

    // ── reading ──────────────────────────────────────────────────────────────────

    private function readHtml(string $html): void
    {
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_COMPACT | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $vocab = self::vocabulary();
        foreach ($doc->getElementsByTagName('title') as $t) { $this->addLabel($t->textContent); break; }
        $canonical = '';
        foreach ($doc->getElementsByTagName('meta') as $m) {
            $prop = strtolower($m->getAttribute('property'));
            if ($prop === 'og:title') { $this->addLabel($m->getAttribute('content')); }
            if ($prop === 'og:url' && $canonical === '') { $canonical = trim($m->getAttribute('content')); }
        }
        foreach ($doc->getElementsByTagName('link') as $ln) {
            if (strtolower(trim($ln->getAttribute('rel'))) === 'canonical' && trim($ln->getAttribute('href')) !== '') { $canonical = trim($ln->getAttribute('href')); break; }
        }
        // A page reached through a redirect link: the page's own address is where it says it is.
        if (self::isRedirect($this->url) && preg_match('#^https?://#i', $canonical) === 1 && !self::isRedirect($canonical)) { $this->url = $canonical; }
        $host = self::bareHost($this->url);
        foreach ($doc->getElementsByTagName('script') as $s) {
            if (stripos($s->getAttribute('type'), 'ld+json') !== false) { $this->readJsonLd($s->textContent, $host, $vocab); }
        }
        $body = $doc->getElementsByTagName('body')->item(0) ?? $doc->documentElement;
        if ($body !== null) { $this->walk($body, false, false, false, $vocab); }
        $this->labels = array_values(array_unique(array_filter(array_map('trim', $this->labels), static fn(string $l): bool => $l !== '')));
    }

    /** Markdown: its first-level headings are labels; each heading's section (to the next heading of its level or higher) is a part. */
    private function readMarkdown(): void
    {
        preg_match_all('/^(#{1,6})[ \t]+(.+)$/mu', $this->text, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $heads = [];
        foreach ($m as $h) {
            $heads[] = [(int) $h[0][1], strlen($h[1][0])];
            if (strlen($h[1][0]) === 1) {
                $this->labels[] = trim($h[2][0]);
                $this->labelRanges[] = [(int) $h[0][1], (int) $h[0][1] + strlen($h[0][0])];
            }
        }
        $end = strlen($this->text);
        foreach ($heads as $k => [$at, $level]) {
            $to = $end;
            for ($j = $k + 1; $j < count($heads); $j++) {
                if ($heads[$j][1] <= $level) { $to = $heads[$j][0]; break; }
            }
            $this->parts[] = [$at, $to];
        }
    }

    private function walk(\DOMNode $node, bool $inChrome, bool $inMain, bool $inSection, array $vocab): void
    {
        $siblings = [];
        foreach ($node->childNodes as $child) {
            if (strlen($this->text) >= $this->cap) { break; }   // read to the cap: the rest of the page is not read
            if ($child instanceof \DOMText) {
                $this->text .= self::asciiDigits($child->nodeValue ?? '');
                continue;
            }
            if (!$child instanceof \DOMElement) { continue; }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::SKIP, true)) { continue; }
            $role = strtolower(trim($child->getAttribute('role')));
            $marks = self::marks($child);
            $chrome = !$inChrome && (
                ($tag === 'nav')
                || (in_array($tag, ['header', 'footer'], true) && in_array($tag, $vocab['chrome_tags'], true) && !$inSection)
                || in_array($role, $vocab['chrome_roles'], true)
                || (!$inMain && array_intersect($marks, $vocab['chrome_class_words']) !== [])
            );
            if ($tag === 'h1') { $this->addLabel($child->textContent); }
            $trail = array_intersect($marks, $vocab['breadcrumb_words']) !== [] || str_contains(strtolower($child->getAttribute('itemtype')), 'breadcrumblist')
                || preg_match('/breadcrumb|ariane/i', $child->getAttribute('aria-label')) === 1;
            if ($trail) { $this->breadcrumb($child); }
            $inline = in_array($tag, self::INLINE, true);
            $start = strlen($this->text);
            if (!$inline) { $this->text .= ' '; }
            foreach ($child->attributes ?? [] as $a) {
                $n = strtolower($a->nodeName);
                if (in_array($n, self::SKIP_ATTRS, true) || str_starts_with($n, 'on')) { continue; }
                $v = trim((string) $a->nodeValue);
                if ($v === '') { continue; }
                $this->text .= ' ' . self::asciiDigits($n === 'href' ? rawurldecode($v) : $v) . ' ';
            }
            $this->walk($child, $inChrome || $chrome,
                $inMain || in_array($tag, ['main', 'article'], true) || $role === 'main',
                $inSection || in_array($tag, ['article', 'aside', 'main', 'section'], true), $vocab);
            if (!$inline) {
                $this->text .= ' ';
                $this->parts[] = [$start, strlen($this->text)];
                if ($tag === 'h1' || $trail) { $this->labelRanges[] = [$start, strlen($this->text)]; }
                if (in_array($tag, ['main', 'article'], true) || $role === 'main') { $this->mainRanges[] = [$start, strlen($this->text)]; }
                $siblings[self::signature($child, $tag)][] = [$start, strlen($this->text)];
            }
            if ($chrome) { $this->chromeRanges[] = [$start, strlen($this->text)]; }
        }
        // Siblings of one kind (list items, a listing's repeated cards) are the page's items.
        foreach ($siblings as $sig => $ranges) {
            if (count($ranges) < 2) { continue; }
            $kind = count($this->kinds);
            $this->kinds[] = $sig;
            foreach ($ranges as [$a, $b]) { $this->items[] = [$a, $b, $kind]; }
        }
    }

    /** What makes siblings items of one kind: their tag, and their classes for a block that is no list item or row. */
    private static function signature(\DOMElement $e, string $tag): string
    {
        if (in_array($tag, ['li', 'tr', 'dt', 'dd'], true)) { return $tag; }
        $classes = preg_split('/\s+/', strtolower(trim($e->getAttribute('class')))) ?: [];
        sort($classes);
        return $tag . '.' . implode('.', $classes);
    }

    /** @return list<string> an element's class and id words, split on spaces, dashes and underscores, lowercased */
    private static function marks(\DOMElement $e): array
    {
        $s = strtolower($e->getAttribute('class') . ' ' . $e->getAttribute('id'));
        return trim($s) === '' ? [] : array_values(array_filter(preg_split('/[\s_\-]+/', $s) ?: []));
    }

    private function breadcrumb(\DOMElement $trail): void
    {
        $items = [];
        foreach (['li', 'a'] as $tag) {
            foreach ($trail->getElementsByTagName($tag) as $e) { $items[] = $e->textContent; }
            if ($items !== []) { break; }
        }
        if ($items === []) { $items = preg_split('/[›»>\/|]/u', $trail->textContent) ?: []; }
        foreach ($items as $i) { $this->labels[] = trim(preg_replace('/\s+/u', ' ', $i) ?? $i); }
    }

    /** A label as written, and each part of it (a title's "Category | Site - Tagline"). */
    private function addLabel(string $label): void
    {
        $label = trim(preg_replace('/\s+/u', ' ', $label) ?? $label);
        if ($label === '') { return; }
        $this->labels[] = $label;
        foreach (preg_split('/\s+[|\-–—:·•]\s+|\s*[|,·•]\s*/u', $label) ?: [] as $part) {
            if (trim($part) !== '' && trim($part) !== $label) { $this->labels[] = trim($part); }
        }
    }

    private function readJsonLd(string $json, string $host, array $vocab): void
    {
        $data = json_decode(trim($json), true);
        if (!is_array($data)) { return; }
        $this->jsonNode($data, $host, $vocab);
    }

    private function jsonNode(array $node, string $host, array $vocab): void
    {
        $types = array_map('strval', (array) ($node['@type'] ?? []));
        if (in_array('BreadcrumbList', $types, true)) {
            foreach ((array) ($node['itemListElement'] ?? []) as $item) {
                $name = is_array($item) ? ($item['name'] ?? ($item['item']['name'] ?? null)) : null;
                if (is_string($name)) { $this->labels[] = trim($name); }
            }
        }
        if ($host !== '' && array_intersect($types, $vocab['site_schema_types']) !== []) {
            foreach (['url', '@id', 'logo'] as $k) {
                $v = $node[$k] ?? null;
                $v = is_array($v) ? ($v['url'] ?? ($v['@id'] ?? null)) : $v;
                if (is_string($v) && self::bareHost($v) === $host) {
                    $this->site .= ' ' . self::flatten(array_intersect_key($node, array_flip(self::SITE_CONTACT_KEYS)));
                    break;
                }
            }
        }
        foreach ($node as $v) {
            if (is_array($v)) { $this->jsonNode($v, $host, $vocab); }
        }
    }

    private static function flatten(array $node): string
    {
        $out = [];
        array_walk_recursive($node, static function ($v) use (&$out): void { if (is_scalar($v)) { $out[] = (string) $v; } });
        return self::asciiDigits(implode(' ', $out));
    }

    // ── lookups ──────────────────────────────────────────────────────────────────

    private function onText(string $type, string $value, string $text): bool
    {
        return match ($type) {
            'phone' => $this->phonePositions($value, self::runsOf($text)) !== [],
            'email' => str_contains(mb_strtolower($text), mb_strtolower(trim($value))),
            'url' => self::urlPositions(mb_strtolower($text), $value) !== [],
            default => false,
        };
    }

    /** @param list<array{0:string,1:int}> $runs @return list<int> */
    private function phonePositions(string $value, array $runs): array
    {
        $d = preg_replace('/\D+/', '', $value) ?? '';
        if (strlen($d) < 6) { return []; }
        $tail = substr($d, -self::MATCH_DIGITS);
        $out = [];
        foreach ($runs as [$digits, $at]) {
            if (str_contains($digits, $tail)) { $out[] = $at; }
        }
        return $out;
    }

    /** @return list<array{0:string,1:int}> */
    private function digitRuns(): array
    {
        return $this->runs ??= $this->grown(fn(): array => self::runsOf($this->text));
    }

    /** @return list<array{0:string,1:int}> */
    private static function runsOf(string $text): array
    {
        preg_match_all('/(?:\+|00)?\d[\d\s.\-()\/\x{00A0}]{4,}\d/u', $text, $m, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($m[0] as [$s, $at]) {
            $d = preg_replace('/\D+/', '', $s) ?? '';
            if (strlen($d) >= 6) { $out[] = [$d, (int) $at]; }
        }
        return $out;
    }

    /** @return list<int> */
    private static function substrPositions(string $hay, string $needle): array
    {
        $out = [];
        if ($needle === '') { return $out; }
        $at = 0;
        while (($p = strpos($hay, $needle, $at)) !== false) { $out[] = $p; $at = $p + 1; }
        return $out;
    }

    /** @return list<int> where the url stands: its host (not inside a longer host), with its path when it has one */
    private static function urlPositions(string $hay, string $value): array
    {
        $key = self::urlKey($value);
        if ($key === '') { return []; }
        $slash = strpos($key, '/');
        $host = $slash === false ? $key : substr($key, 0, $slash);
        $path = $slash === false ? '' : substr($key, $slash);
        $out = [];
        foreach (self::substrPositions($hay, $host) as $p) {
            $before = $p > 0 ? $hay[$p - 1] : ' ';
            if (preg_match('/[a-z0-9\-]/', $before) === 1 || ($before === '.' && substr($hay, max(0, $p - 4), 4) !== 'www.')) { continue; }
            $end = $p + strlen($host);
            $after = $hay[$end] ?? ' ';
            if (preg_match('/[a-z0-9\-]/', $after) === 1 || ($after === '.' && preg_match('/^\.[a-z]/', substr($hay, $end, 2)) === 1)) { continue; }
            if ($path !== '') {
                preg_match('#^[^\s"\'<>?\#]*#', substr($hay, $end), $m);
                if (rtrim($m[0] ?? '', '/') !== $path) { continue; }
            }
            $out[] = $p;
        }
        return $out;
    }

    private function lower(): string
    {
        return $this->lower ??= $this->grown(fn(): string => mb_strtolower($this->text));
    }

    /** @return array{0: list<string>, 1: list<int>, 2: list<int>} the name words, their starts and their ends */
    private function words(): array
    {
        if ($this->words === null) { $this->grown(fn() => $this->readWords()); }
        return $this->words ?? [[], [], []];
    }

    private function readWords(): void
    {
        static $titles = null;
        $titles ??= array_fill_keys(array_map(static fn(string $h): string => IdentityTokens::fold($h), IdentityTokens::honorifics()), true);
        $words = $starts = $ends = [];
        $counts = [];
        // One match at a time (no list of every match on the page is built).
        preg_replace_callback('/[\p{L}\p{N}]+/u', static function (array $m) use (&$words, &$starts, &$ends, &$counts, $titles): string {
            [$w, $at] = $m[0];
            foreach (explode(' ', IdentityTokens::fold($w)) as $f) {
                if (mb_strlen($f) < 3 || isset($titles[$f])) { continue; }
                $words[] = $f;
                $starts[] = (int) $at;
                $ends[] = (int) $at + strlen($w);
                $counts[$f] = ($counts[$f] ?? 0) + 1;
            }
            return '';
        }, $this->text, -1, $n, PREG_OFFSET_CAPTURE);
        $this->words = [$words, $starts, $ends];
        $this->wordCounts = $counts;
    }

    private static function bareHost(string $url): string
    {
        $h = strtolower((string) (parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1 ? $url : 'http://' . $url, PHP_URL_HOST) ?: ''));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    /** Every decimal digit of any script as its ASCII digit. */
    private static function asciiDigits(string $text): string
    {
        if (preg_match('/[^\x00-\x7F]/', $text) !== 1) { return $text; }
        return preg_replace_callback('/[^\x00-\x7F]/u', static function (array $m): string {
            $cp = mb_ord($m[0], 'UTF-8');
            $d = class_exists(\IntlChar::class) && $cp !== false ? \IntlChar::charDigitValue($cp) : -1;
            return $d >= 0 && $d <= 9 && \IntlChar::isdigit($cp) ? (string) $d : $m[0];
        }, $text) ?? $text;
    }

    /** @return array{chrome_tags: list<string>, chrome_roles: list<string>, chrome_class_words: list<string>, site_schema_types: list<string>, breadcrumb_words: list<string>, redirect_hosts: list<string>, redirect_params: list<string>, practice_paths: list<string>, shared_min_entities: int, site_contact_days: int, site_contact_min_pages: int} */
    public static function vocabulary(): array
    {
        static $v = null;
        if ($v === null) {
            $d = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/attribution.json'), true);
            $d = is_array($d) ? $d : [];
            $list = static fn(string $k): array => array_values(array_map(static fn($w): string => strtolower((string) $w), (array) ($d[$k] ?? [])));
            $v = [
                'chrome_tags' => $list('chrome_tags'),
                'chrome_roles' => $list('chrome_roles'),
                'chrome_class_words' => $list('chrome_class_words'),
                'site_schema_types' => array_values(array_map('strval', (array) ($d['site_schema_types'] ?? []))),
                'breadcrumb_words' => $list('breadcrumb_words'),
                'shared_min_entities' => max(2, (int) ($d['shared_min_entities'] ?? 3)),
                'shared_phone_min_entities' => max(2, (int) ($d['shared_phone_min_entities'] ?? 3)),
                'redirect_hosts' => $list('redirect_hosts'),
                'redirect_params' => $list('redirect_params'),
                'practice_paths' => $list('practice_paths'),
                'site_contact_days' => max(1, (int) ($d['site_contact_days'] ?? 30)),
                'site_contact_min_pages' => max(1, (int) ($d['site_contact_min_pages'] ?? 2)),
            ];
        }
        return $v;
    }
}
