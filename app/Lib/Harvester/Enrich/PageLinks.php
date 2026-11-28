<?php
namespace App\Lib\Harvester\Enrich;

use App\Lib\Harvester\Entity\IdentityTokens;
use App\Lib\Harvester\Entity\Normalizer;

/**
 * The links on a page, and the two a targeted read looks for among them: the entity's own
 * site (ownLink) and the contact page on that site (contactLink). Link texts and paths are data
 * (app/Config/website_links.json, app/Config/contact_links.json).
 */
final class PageLinks
{
    /** @var array<string, array{texts: list<string>, paths: list<string>}> config file => its link texts and paths */
    private static array $linkData = [];

    /**
     * The links on a page, absolute, with their text: markdown links from the page text, and
     * anchors from its HTML.
     *
     * @return list<array{0:string,1:string}>
     */
    public static function links(string $text, string $html, string $base): array
    {
        $out = [];
        if ($text !== '' && preg_match_all('/\[([^\]]*)\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)/u', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $out[] = [$x[2], trim(strip_tags($x[1]))];
            }
        }
        if ($html !== '' && preg_match_all('#<a\s[^>]*?href\s*=\s*["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $out[] = [html_entity_decode($x[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    trim(html_entity_decode(strip_tags($x[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))];
            }
        }
        $abs = [];
        foreach ($out as [$href, $t]) {
            $u = self::absolute($href, $base);
            if ($u !== null) {
                $abs[] = [$u, (string) preg_replace('/\s+/u', ' ', $t)];
            }
        }
        return $abs;
    }

    /**
     * The entity's own site among a page's external links: links off the page's host, the row's
     * listing hosts and the hosts never an own site. Exactly one host whose host or link text
     * carries the entity's name, or whose link text is a generic website label, is it; otherwise
     * null (a lone unrelated link, or ambiguous).
     *
     * @param list<array{0:string,1:string}> $links
     * @param list<string> $rowHosts
     */
    public static function ownLink(array $links, string $pageUrl, array $rowHosts, Normalizer $normalizer, string $identity): ?string
    {
        $pageHost = $normalizer->website($pageUrl) ?? self::bare((string) parse_url($pageUrl, PHP_URL_HOST));
        $byHost = [];
        foreach ($links as [$url, $text]) {
            if (preg_match('#^https?://#i', $url) !== 1) {
                continue;
            }
            $host = $normalizer->website($url);
            if ($host === null || $host === $pageHost || str_ends_with($host, '.' . $pageHost) || in_array($host, $rowHosts, true)) {
                continue;
            }
            $byHost[$host] ??= ['url' => $url, 'texts' => []];
            $byHost[$host]['texts'][] = $text;
        }
        if ($byHost === []) {
            return null;
        }
        $tokens = IdentityTokens::significant(IdentityTokens::sequence($identity));
        $labels = array_fill_keys(array_map([IdentityTokens::class, 'fold'], self::linkData('website_links.json')['texts']), true);
        $named = [];
        foreach ($byHost as $host => $c) {
            $label = str_replace(['-', '.', '_'], '', IdentityTokens::fold(preg_replace('/\.[a-z]{2,}(\.[a-z]{2})?$/i', '', (string) $host) ?? ''));
            $words = IdentityTokens::sequence(implode(' ', $c['texts']));
            $ok = false;
            foreach ($c['texts'] as $text) {
                $ok = $ok || isset($labels[IdentityTokens::fold(trim($text))]);
            }
            foreach ($tokens as $t) {
                $ok = $ok || str_contains($label, $t) || in_array($t, $words, true);
            }
            if ($ok) {
                $named[] = $c['url'];
            }
        }
        return count($named) === 1 ? $named[0] : null;
    }

    /**
     * The first link on the entity's own site that leads to its contact details: same host, and
     * a contact-like link text or path segment (app/Config/contact_links.json).
     *
     * @param list<array{0:string,1:string}> $links
     */
    public static function contactLink(array $links, string $siteUrl): ?string
    {
        // A repository on a code host: its own pages only, never the host's (its support, its terms).
        $repo = \App\Lib\Harvester\Attribution\OwnWebsite::onCodeHost($siteUrl) ? \App\Lib\Harvester\Attribution\OwnWebsite::repository($siteUrl) : null;
        if (\App\Lib\Harvester\Attribution\OwnWebsite::onCodeHost($siteUrl) && $repo === null) {
            return null;
        }
        $siteHost = self::bare((string) parse_url($siteUrl, PHP_URL_HOST));
        $data = self::linkData('contact_links.json');
        $texts = array_fill_keys(array_map([IdentityTokens::class, 'fold'], $data['texts']), true);
        $paths = array_fill_keys(array_map('strtolower', $data['paths']), true);
        foreach ($links as [$url, $text]) {
            if (self::bare((string) parse_url($url, PHP_URL_HOST)) !== $siteHost) {
                continue;
            }
            if ($repo !== null && (\App\Lib\Harvester\Attribution\OwnWebsite::repository($url)['root'] ?? '') !== $repo['root']) {
                continue;
            }
            $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
            if ($path === '' && $text === '') {
                continue;
            }
            if (isset($texts[IdentityTokens::fold(trim($text))])) {
                return $url;
            }
            foreach (explode('/', strtolower(rawurldecode($path))) as $seg) {
                $seg = (string) preg_replace('/\.(html?|php|aspx?)$/', '', $seg);
                if ($seg !== '' && isset($paths[$seg])) {
                    return $url;
                }
            }
        }
        return null;
    }

    /** $url in one spelling per page: no fragment, scheme and host lower-cased, no trailing slash on the path. */
    public static function canonical(string $url): string
    {
        $url = trim((string) preg_replace('/#.*$/', '', $url));
        if (preg_match('#^([a-z][a-z0-9+.-]*://)([^/?]+)(.*)$#i', $url, $m) !== 1) {
            return $url;
        }
        $rest = $m[3];
        $q = strpos($rest, '?');
        $path = $q === false ? $rest : substr($rest, 0, $q);
        $query = $q === false ? '' : substr($rest, $q);
        return strtolower($m[1] . $m[2]) . rtrim($path, '/') . $query;
    }

    /**
     * How many entry-like links a page (its HTML or markdown) holds: links to other pages on its
     * own host, as entries of a listing link their own pages. Generic heuristic:
     *  - nav and aside blocks, the page's own header and footer (not those of an entry's card
     *    inside an article, li or section) and elements with a navigation, banner or
     *    contentinfo role are left out, where the HTML marks them;
     *  - the page itself, its pagination (the page in another query, or its path with only its
     *    trailing number changed, after a pagination word or near the page's own number: see
     *    pagination()) and the page's ancestors (breadcrumbs, the home page) are left out;
     *  - entries repeat: their pages sit in one section of the site at one depth
     *    (/section/…/entry). The links are grouped by first path segment and depth, and the
     *    largest group is the count. A root-level page (/about, /contact) counts as one on its
     *    own, so a menu of such pages never looks like a listing's entries.
     */
    public static function entryLinks(string $body, string $url): int
    {
        $host = self::bare((string) parse_url($url, PHP_URL_HOST));
        $page = self::canonical($url);
        $pagePath = rtrim((string) parse_url($page, PHP_URL_PATH), '/');
        $body = self::withoutPageChrome($body);
        $body = (string) preg_replace('#<(nav|aside)\b[^>]*>.*?</\1\s*>#is', ' ', $body);
        $body = (string) preg_replace('#<([a-z][a-z0-9]*)\b[^>]*\brole\s*=\s*["\']?(?:navigation|banner|contentinfo)\b[^>]*>.*?</\1\s*>#is', ' ', $body);
        $paths = [];
        foreach (self::links($body, $body, $url) as [$link]) {
            if (self::bare((string) parse_url($link, PHP_URL_HOST)) === $host) {
                $c = self::canonical($link);
                $paths[$c] = rtrim((string) parse_url($c, PHP_URL_PATH), '/');
            }
        }
        $pagination = self::pagination(array_values(array_unique($paths)), $pagePath);
        $groups = [];
        foreach ($paths as $c => $path) {
            $c = (string) $c;
            if ($path === $pagePath || ($path === '' ? $pagePath !== '' : str_starts_with($pagePath . '/', $path . '/'))
                || isset($pagination[$path])) {
                continue;   // the page itself, its pagination, or an ancestor of it
            }
            $segments = explode('/', ltrim($path, '/'));
            $section = count($segments) > 1 ? $segments[0] . '/' . count($segments) : $c;
            $groups[$section][$c] = true;
        }
        return $groups === [] ? 0 : max(array_map('count', $groups));
    }

    /** Most numbers in a run of numbered siblings that is still taken for pagination (a longer run is entries' ids). */
    private const PAGINATION_RUN = 10;

    /**
     * The paths among $paths that are the page's pagination: the page's path with only its
     * trailing number changed (none on the page counts as 1), when the text before the number
     * is a pagination word (app/Config/pagination_words.json: /list/page/2), or when the number
     * is in the run of consecutive numbers around the page's own of at most PAGINATION_RUN
     * (/list/16, /list/18 on /list/17; not /category/101, /category/205 on /category).
     *
     * @param list<string> $paths
     * @return array<string,true>
     */
    private static function pagination(array $paths, string $pagePath): array
    {
        [$stem, $current] = preg_match('#^(.*?)(\d+)$#', $pagePath, $m) === 1 ? [rtrim($m[1], '/-_'), (int) $m[2]] : [$pagePath, 1];
        $siblings = [];
        foreach ($paths as $p) {
            if (preg_match('#^(.*?)(\d+)$#', $p, $x) === 1 && rtrim($x[1], '/-_') === $stem && $p !== $pagePath) {
                $siblings[$p] = (int) $x[2];
            }
        }
        if ($siblings === []) {
            return [];
        }
        $words = preg_split('#[^\p{L}]+#u', mb_strtolower($stem), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $named = $words !== [] && in_array($words[count($words) - 1], self::paginationWords(), true);
        if ($named) {
            return array_fill_keys(array_map('strval', array_keys($siblings)), true);
        }
        $numbers = array_flip($siblings);
        $run = [$current];
        for ($n = $current - 1; isset($numbers[$n]); $n--) { $run[] = $n; }
        for ($n = $current + 1; isset($numbers[$n]); $n++) { $run[] = $n; }
        if (count($run) < 2 || count($run) > self::PAGINATION_RUN) {
            return [];
        }
        $run = array_flip($run);
        return array_fill_keys(array_map('strval', array_keys(array_filter($siblings, static fn(int $n): bool => isset($run[$n])))), true);
    }

    /** @return list<string> */
    private static function paginationWords(): array
    {
        static $words = null;
        return $words ??= array_values(array_map(static fn($w): string => mb_strtolower((string) $w),
            (array) (json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/pagination_words.json'), true)['words'] ?? [])));
    }

    /** $html without its top-level header and footer blocks (those inside an article, li or section are an entry's own). */
    private static function withoutPageChrome(string $html): string
    {
        if (!preg_match_all('#<(header|footer)\b[^>]*>.*?</\1\s*>#is', $html, $m, PREG_OFFSET_CAPTURE)) {
            return $html;
        }
        $out = '';
        $at = 0;
        foreach ($m[0] as [$block, $offset]) {
            $before = substr($html, 0, $offset);
            $open = preg_match_all('#<(article|li|section)\b#i', $before) - preg_match_all('#</(article|li|section)\s*>#i', $before);
            if ($open <= 0) {
                $out .= substr($html, $at, $offset - $at) . ' ';
                $at = $offset + strlen($block);
            }
        }
        return $out . substr($html, $at);
    }

    public static function bare(string $host): string
    {
        $host = strtolower(trim($host));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    private static function absolute(string $href, string $base): ?string
    {
        $href = trim($href);
        if ($href === '' || $href[0] === '#' || preg_match('#^(mailto|tel|javascript|data):#i', $href) === 1) {
            return null;
        }
        if (preg_match('#^https?://#i', $href) === 1) {
            return $href;
        }
        $p = parse_url($base);
        if (!isset($p['scheme'], $p['host'])) {
            return null;
        }
        $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($href, '//')) {
            return $p['scheme'] . ':' . $href;
        }
        if ($href[0] === '/') {
            return $root . $href;
        }
        $dir = preg_replace('#/[^/]*$#', '/', (string) ($p['path'] ?? '/')) ?: '/';
        return $root . $dir . $href;
    }

    /**
     * Link texts and paths kept as data in app/Config/<file> (contact pages, website labels).
     *
     * @return array{texts: list<string>, paths: list<string>}
     */
    private static function linkData(string $file): array
    {
        if (!isset(self::$linkData[$file])) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/' . $file), true);
            self::$linkData[$file] = [
                'texts' => array_values(array_map('strval', (array) ($json['texts'] ?? []))),
                'paths' => array_values(array_map('strval', (array) ($json['paths'] ?? []))),
            ];
        }
        return self::$linkData[$file];
    }
}
