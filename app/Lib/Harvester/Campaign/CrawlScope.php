<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Reveal\PageLayout;

/**
 * The address patterns the crawl tool sends (scope.include) and the address shapes it screens a
 * sitemap's addresses by (docs/crawl-tool.md). The crawl API matches a pattern against the whole
 * path, case-sensitive (Ujeebu, 2026-11-17): one without a wildcard is that exact path (`/guides/`
 * is not `/guides` nor `/guides/intro`); `*` stays inside one path segment and may be part of one
 * (`page-*.html`: quoted live, 2026-11-17); `**` covers any depth, the section itself included; a
 * pattern without `?` ignores the query, one with `?` is matched against path and query. So every
 * pattern keeps the path's shape as the pages write it, its trailing slash and its letter case
 * included: the include once built from Reveal\PageLayout (no trailing slash, lower case) matched
 * none of a careers site's 638 job pages (`/en/jobs/<id>/<title>/`).
 *
 * - **A detail page's layout** (a sitemap listing): its own path, each segment that names one
 *   entity (PageLayout's `{id}` or `{slug}`) a `*`, every other segment as written; with no such
 *   segment in the path, the query value that names it (`/item.php?id=*`).
 * - **A listing's pages** (a walk): the number that varies between the listing's pages the pass
 *   followed, wherever it stands and whatever its form (`page-11.html`, `?page=3`, `/p/4/`,
 *   `?start=40`), a `*`; the rest as written. No rule names a site or a word of paging.
 * - **A sitemap address of the detail pages' shape**: the same host, the same segments, each
 *   literal one the same, each entity segment an entity segment (a number where the page read has
 *   a number), its trailing slash the same.
 */
final class CrawlScope
{
    /** A link's number that may be a page of a listing (the walk's own next page has no limit): 1 to 3 digits, a year is no page. */
    private const LINK_DIGITS = 3;
    /** An entity segment (PageLayout's {id} or {slug}) in an address's shape: digits only, or any other. */
    private const NUMBER = "\0number";
    private const ENTITY = "\0entity";

    /**
     * The include pattern of the detail page at $url's layout; null when its address names no entity
     * (no `{id}` or `{slug}` segment and no such query value): a sitemap listing of it lists nothing else.
     */
    public static function detail(string $url): ?string
    {
        $path = self::path($url);
        $segs = explode('/', $path);
        $entity = false;
        foreach ($segs as $i => $s) {
            if ($s !== '' && self::entity($s) !== null) { $segs[$i] = '*'; $entity = true; }
        }
        $pattern = implode('/', $segs);
        if ($entity) { return $pattern; }
        $kept = [];
        foreach (self::pairs(self::query($url)) as [$k, $v, $pair]) {
            if ($v !== '' && self::entity($v) !== null) { return $pattern . '?' . implode('&', [...$kept, $k . '=*']); }
            $kept[] = $pair;
        }
        return null;
    }

    /**
     * True when the sitemap address $listed has the address shape of the detail page $read: the same
     * host, as many path segments, each literal one the same (any case), each entity segment of $read
     * an entity segment (a number where $read has a number), the trailing slash the same; with no
     * entity in the path, the same query key naming one. What the address says does not count.
     */
    public static function sameShape(string $read, string $listed): bool
    {
        if (self::bare(Cursor::hostOf($read)) !== self::bare(Cursor::hostOf($listed))) { return false; }
        $a = self::shape($read);
        $b = self::shape($listed);
        if ($a === null || $b === null || count($a) !== count($b)) { return false; }
        foreach ($a as $i => $t) {
            $ok = match ($t) {
                self::NUMBER => $b[$i] === self::NUMBER,
                self::ENTITY => $b[$i] === self::NUMBER || $b[$i] === self::ENTITY,
                default      => $b[$i] === $t,
            };
            if (!$ok) { return false; }
        }
        return true;
    }

    /**
     * True when the detail page at $detail sits right under the listing at $listing: its path up to
     * its first entity segment is the listing's path (trailing slash aside; the site's root is no
     * such listing). The listing is then the collection those pages belong to (`/members` and
     * `/members/<id>`), so every address of that layout its site lists is one of the listing's entries.
     */
    public static function under(string $detail, string $listing): bool
    {
        if (self::bare(Cursor::hostOf($detail)) !== self::bare(Cursor::hostOf($listing))) { return false; }
        $prefix = [];
        foreach (self::segments(self::path($detail)) as $s) {
            if (self::entity($s) !== null) {
                $own = array_map([self::class, 'fold'], self::segments(self::path($listing)));
                return $prefix !== [] && $own === $prefix;
            }
            $prefix[] = self::fold($s);
        }
        return false;
    }

    /**
     * The include of a walk of the listing at $listing from its unread pages $seeds: for each seed,
     * its pages' pattern (the number that varies a `*`, pagingPattern()), or the seed itself, exactly,
     * when no number sets its pages apart. $pages are the listing's pages the pass followed.
     *
     * @param list<string> $seeds
     * @param list<string> $pages
     * @return array{0: list<string>, 1: bool} the patterns, and whether each is a pattern of the listing's pages
     */
    public static function walk(string $listing, array $seeds, array $pages): array
    {
        $out = [];
        $paging = true;
        foreach ($seeds as $s) {
            $p = self::pagingPattern($listing, $s, $pages, true);
            if ($p === null) { $paging = false; $p = self::target($s); }
            $out[$p] = true;
        }
        return [array_keys($out), $paging && $out !== []];
    }

    /**
     * True when the link $u is another page of the listing at $listing: it has the form of a page
     * the walk followed (the same address but its numbers), or it is the listing's address with one
     * number of a page (1 to 3 digits: a year is no page) set apart (a query value, a path segment
     * of its own, maybe after one short word, or a file name of the same extension).
     *
     * @param list<string> $pages the listing's pages the pass followed
     */
    public static function pageOf(string $listing, string $u, array $pages = []): bool
    {
        if (self::bare(Cursor::hostOf($u)) !== self::bare(Cursor::hostOf($listing)) || self::target($u) === self::target($listing)) { return false; }
        return self::pagingPattern($listing, $u, $pages, false) !== null;
    }

    /**
     * The pattern of the listing pages of $u's form. The pages the walk followed in $u's form (its
     * address but its numbers; page 1 too when it has that form) show which numbers are the page's:
     * those that vary between them. $u is one of their pages when it differs from them in those
     * numbers only (with one such page followed, in one number), and the pattern makes each a `*`.
     * With no followed page past page 1, the number that sets $u apart from the listing's own
     * address tells (apart()); a link of another form than the followed pages' is no page of it,
     * while the walk's own next page ($next) is, whatever its form. Null when nothing shows a page.
     *
     * @param list<string> $pages
     */
    private static function pagingPattern(string $listing, string $u, array $pages, bool $next): ?string
    {
        $runs = self::runs(self::target($u));
        $form = self::form($runs);
        $own = self::target($listing);
        $same = [];
        $past = false;
        $followed = false;
        foreach (array_unique([$own, ...array_map([self::class, 'target'], array_filter($pages, static fn($p): bool => is_string($p) && self::bare(Cursor::hostOf($p)) === self::bare(Cursor::hostOf($u))))]) as $t) {
            $past = $past || $t !== $own;
            $r = self::runs($t);
            if (self::form($r) !== $form) { continue; }
            $same[] = $r;
            $followed = $followed || $t !== $own;
        }
        $slots = [];
        $differs = [];
        foreach ($same as $r) {
            for ($i = 1; $i < count($runs); $i += 2) {
                if ($r[$i] !== $same[0][$i]) { $slots[$i] = true; }
                if ($r[$i] !== $runs[$i]) { $differs[$i] = true; }
            }
        }
        if ($followed && $differs !== [] && ($slots === [] ? count($differs) === 1 : array_diff_key($differs, $slots) === [])) {
            foreach (array_keys($slots + $differs) as $i) { $runs[$i] = '*'; }
            return implode('', $runs);
        }
        // A link of another form than the followed pages' (or one of them) is no page of the listing.
        if (!$next && $past) { return null; }
        return self::apart($listing, $u, $next);
    }

    /**
     * The pattern of $u's listing pages when one number of a page sets $u apart from the listing's
     * own address: a query value changed to or added as a number, every other pair the same
     * (`?page=*`, `?start=*`); the listing's path and one segment more that is the number, maybe
     * after one short word (`/*`, `/page/*`, `/p/*\/`); or another file of the listing's directory
     * with the same extension, its name holding the number (`index.html` and `page-*.html`).
     */
    private static function apart(string $listing, string $u, bool $next): ?string
    {
        $digits = $next ? '\d+' : '\d{1,' . self::LINK_DIGITS . '}';
        [$pa, $pb] = [self::path($listing), self::path($u)];
        [$qa, $qb] = [self::query($listing), self::query($u)];
        if ($pa === $pb) {
            $own = [];
            foreach (self::pairs($qa) as [$k, $v]) { $own[$k] = $v; }
            $before = [];
            $changed = null;
            foreach (self::pairs($qb) as [$k, $v, $pair]) {
                if (array_key_exists($k, $own) && $own[$k] === $v) { if ($changed === null) { $before[] = $pair; } unset($own[$k]); continue; }
                if ($changed !== null || preg_match('/^' . $digits . '$/', $v) !== 1) { return null; }
                $changed = $k;
                unset($own[$k]);
            }
            return $changed !== null && $own === [] ? $pb . '?' . implode('&', [...$before, $changed . '=*']) : null;
        }
        if ($qa !== $qb) { return null; }
        $base = rtrim($pa, '/');
        $m = [];
        if (str_starts_with($pb, $base . '/') && preg_match('#^/(?:([^/\d]{1,8})/)?(' . $digits . ')(/?)$#', substr($pb, strlen($base)), $m) === 1) {
            return $base . '/' . ($m[1] !== '' ? $m[1] . '/' : '') . '*' . $m[3] . ($qb !== '' ? '?' . $qb : '');
        }
        $cut = strrpos($pa, '/');
        [$dir, $file] = [substr($pa, 0, (int) $cut + 1), substr($pa, (int) $cut + 1)];
        $ext = strrchr($file, '.');
        if ($ext !== false && $ext !== $file && str_starts_with($pb, $dir) && str_ends_with($pb, $ext) && preg_match('/\d/', $file) !== 1) {
            $name = substr($pb, strlen($dir), -strlen($ext));
            if ($name !== '' && !str_contains($name, '/') && preg_match_all('/\d+/', $name) === 1 && preg_match('/^\D*' . $digits . '\D*$/', $name) === 1) {
                return $dir . preg_replace('/\d+/', '*', $name) . $ext . ($qb !== '' ? '?' . $qb : '');
            }
        }
        return null;
    }

    /** An address's path and query as a crawl pattern is matched against them. */
    private static function target(string $url): string
    {
        $q = self::query($url);
        return self::path($url) . ($q !== '' ? '?' . $q : '');
    }

    /** An address split at its numbers: text, number, text, ..., text (the numbers at the odd places). @return list<string> */
    private static function runs(string $target): array
    {
        return preg_split('/(\d+)/', $target, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$target];
    }

    /** The form of an address split at its numbers: its text without them. @param list<string> $runs */
    private static function form(array $runs): string
    {
        $text = [];
        foreach ($runs as $i => $r) { if ($i % 2 === 0) { $text[] = $r; } }
        return implode("\0", $text);
    }

    /** @var array<string, ?string> segment => entity(), for the screen of a listing's addresses against each page read */
    private static array $entities = [];

    /** NUMBER or ENTITY for a segment that names one entity (PageLayout's {id} or {slug}), null for any other. */
    private static function entity(string $segment): ?string
    {
        if (array_key_exists($segment, self::$entities)) { return self::$entities[$segment]; }
        $layout = PageLayout::of('/' . $segment);
        $e = $layout !== '/{id}' && $layout !== '/{slug}' ? null : (preg_match('/^\d+$/', $segment) === 1 ? self::NUMBER : self::ENTITY);
        if (count(self::$entities) >= 4096) { self::$entities = []; }
        return self::$entities[$segment] = $e;
    }

    /** An address's shape: its path segments (literal ones folded, entity ones NUMBER or ENTITY, '' after a trailing slash); null when it names no entity. @return ?list<string> */
    private static function shape(string $url): ?array
    {
        $out = [];
        $entity = false;
        $segs = explode('/', self::path($url));
        array_shift($segs);
        foreach ($segs as $s) {
            $e = $s === '' ? null : self::entity($s);
            $out[] = $e ?? self::fold($s);
            $entity = $entity || $e !== null;
        }
        if ($entity) { return $out; }
        foreach (self::pairs(self::query($url)) as [$k, $v]) {
            if ($v !== '' && ($e = self::entity($v)) !== null) { return [...$out, '?' . self::fold($k), $e]; }
        }
        return null;
    }

    /** @return list<string> the path's non-empty segments */
    private static function segments(string $path): array
    {
        return array_values(array_filter(explode('/', $path), static fn(string $s): bool => $s !== ''));
    }

    /** @return list<array{0: string, 1: string, 2: string}> the query's pairs: key, value, as written */
    private static function pairs(string $query): array
    {
        $out = [];
        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            if ($pair === '') { continue; }
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $out[] = [$k, $v, $pair];
        }
        return $out;
    }

    private static function path(string $url): string
    {
        $p = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        return $p === '' ? '/' : $p;
    }

    private static function query(string $url): string
    {
        return (string) (parse_url($url, PHP_URL_QUERY) ?? '');
    }

    private static function fold(string $segment): string
    {
        return strtolower(rawurldecode($segment));
    }

    private static function bare(string $host): string
    {
        $h = strtolower(trim($host));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
