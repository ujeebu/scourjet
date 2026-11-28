<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Harvester\Enrich\PageLinks;

/**
 * Whether a link the reader gave for an entry is on the page it read: one of the page's own links
 * (its HTML anchors, its markdown links, resolved against the page's address) or written in its
 * text. A reader asked for each entry's own page sometimes writes one that is not there: the
 * comparison study's lead-site listing held 50 real entry links, and the reader gave 23 others
 * whose ids and hashes ran in sequence; reading them cost half the pass, every one refused. A link
 * that is not on the page is never followed nor kept; the row's source stays the page read.
 *
 * Compared in one spelling (PageLinks::canonical: no fragment, scheme and host in lower case, no
 * trailing slash; "www." and the scheme aside). A site address (a website column) is on the page
 * when its host is: a page names a site by its address as often as it links it ("www.acme.test").
 * Only a reader's own writing is checked (PagePipeline: an LLM read); a recipe's or a page's structured data gives the
 * links the page carries by construction.
 */
final class LinkEvidence
{
    /** @var array<string, array{links: array<string, true>, hosts: array<string, true>, text: string, decoded: string}> page digest => what it holds */
    private static array $pages = [];

    /** The page holds $link: one of its links, or written in its text. $site: compared by host (a website column). */
    public static function onPage(string $link, string $page, string $pageUrl, bool $site = false): bool
    {
        $link = trim($link);
        if ($link === '' || $page === '') { return true; }   // nothing to compare with: not this check's to judge
        $p = self::of($page, $pageUrl);
        $abs = PageLinks::links('[x](' . $link . ')', '', $pageUrl)[0][0] ?? $link;
        $key = self::key($abs);
        if ($key !== '' && (isset($p['links'][$key]) || ($pageUrl !== '' && $key === self::key($pageUrl)))) { return true; }
        // Written in the page's text as it was given, without its scheme and "www." (the text as written, and decoded: a link a
        // page carries inside another one's parameters, "gcReferrer=https%3A%2F%2Fwww.acme.test%2Fshop").
        $plain = mb_strtolower((string) preg_replace('#^([a-z][a-z0-9+.-]*://)?(www\.)?#i', '', rtrim($link, '/')));
        if (mb_strlen($plain) >= 4 && (str_contains($p['text'], $plain) || str_contains($p['decoded'], $plain))) { return true; }
        if ($site) {
            $host = self::host($abs);
            if ($host !== '' && (isset($p['hosts'][$host]) || str_contains($p['text'], $host))) { return true; }
        }
        return false;
    }

    /** @return array{links: array<string, true>, hosts: array<string, true>, text: string, decoded: string} */
    private static function of(string $page, string $pageUrl): array
    {
        $digest = md5($pageUrl . "\0" . $page);
        if (isset(self::$pages[$digest])) { return self::$pages[$digest]; }
        if (count(self::$pages) > 32) { self::$pages = []; }
        $html = preg_match('/<a\s[^>]*href/i', $page) === 1;
        $links = [];
        $hosts = [];
        foreach (PageLinks::links($html ? '' : $page, $html ? $page : '', $pageUrl) as [$u]) {
            $links[self::key($u)] = true;
            if (($h = self::host($u)) !== '') { $hosts[$h] = true; }
        }
        // JSON escapes its slashes ("https:\/\/acme.test"): read as written.
        $text = str_replace('\\/', '/', mb_strtolower(html_entity_decode($page, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return self::$pages[$digest] = ['links' => $links, 'hosts' => $hosts, 'text' => $text, 'decoded' => mb_strtolower(rawurldecode($text))];
    }

    /** One spelling of a link: canonical, without its scheme and a leading "www.". */
    private static function key(string $url): string
    {
        // Case aside too: a reader writes a handle or a path in another case than the page ("/@Nischa", "/@nischa").
        $c = PageLinks::canonical(rawurldecode($url));
        return mb_strtolower((string) preg_replace('#^[a-z][a-z0-9+.-]*://(www\.)?#i', '', $c));
    }

    private static function host(string $url): string
    {
        $h = strtolower((string) parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1 ? $url : 'http://' . $url, PHP_URL_HOST));
        return (string) preg_replace('/^www\./', '', $h);
    }
}
