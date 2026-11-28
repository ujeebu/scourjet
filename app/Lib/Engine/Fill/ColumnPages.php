<?php

declare(strict_types=1);

namespace App\Lib\Engine\Fill;

use App\Lib\Harvester\Attribution\OwnWebsite;
use App\Lib\Harvester\Enrich\PageLinks;
use App\Lib\Harvester\Entity\IdentityTokens;

/**
 * Which page of an entity's own site is likely to hold an empty column (the parked column_fill), by what the column means:
 * generic rules as data (app/Config/engine/column_pages.json, every language the engine reads, no site named).
 *
 * - kindsFor(): the kinds of page a column is likely on (pricing, shop, about, legal, contact, menu, jobs, news, services,
 *   awards, and `subject`: a page named for what the column is about), by its type and the words of its name, in the order
 *   the first matching rules give them; a column no rule matches gets the default kinds;
 * - subjectOf(): what a column is about, its name less the rules' words, stop words, numbers and units ("Price of 100 g
 *   green tea (EUR)": "green tea");
 * - link(): the first link of the site's own pages (its host, a subdomain of it; a repository's own pages on a code host) of a
 *   kind: its whole text one of the kind's texts or a word run of it, or a path segment one of its paths (a segment's words
 *   split at - and _ count too); for `subject`, a link whose text holds every word of one of the phrases given.
 */
final class ColumnPages
{
    public const FILE = 'engine/column_pages.json';
    /** The kind that is a page named for what the column is about (no link list of its own). */
    public const SUBJECT = 'subject';
    /** A lone word left of a column's name says what it is about only from this many letters. */
    private const LONE_WORD = 5;

    private static ?self $loaded = null;

    /**
     * @param array<string, array{texts: array<string, true>, paths: array<string, true>}> $kinds
     * @param list<array{kinds: list<string>, types: array<string, true>, words: list<string>}> $rules
     * @param list<string> $default
     * @param array<string, true> $drop the words no column is about (stop words, units, the rules' own words)
     */
    private function __construct(private readonly array $kinds, private readonly array $rules, private readonly array $default, private readonly array $drop) {}

    public static function load(): self
    {
        return self::$loaded ??= self::fromArray((array) json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/' . self::FILE), true),
            (array) json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/contact_links.json'), true));
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $contact the contact links (app/Config/contact_links.json) */
    public static function fromArray(array $data, array $contact = []): self
    {
        $fold = static fn(mixed $s): string => IdentityTokens::fold((string) $s);
        $kinds = [];
        foreach ((array) ($data['kinds'] ?? []) as $k => $v) {
            $texts = array_map($fold, (array) ($v['texts'] ?? []));
            $paths = array_map(static fn($p): string => strtolower((string) $p), (array) ($v['paths'] ?? []));
            if ($k === 'contact') {
                $texts = [...$texts, ...array_map($fold, (array) ($contact['texts'] ?? []))];
                $paths = [...$paths, ...array_map(static fn($p): string => strtolower((string) $p), (array) ($contact['paths'] ?? []))];
            }
            $kinds[(string) $k] = ['texts' => array_fill_keys(array_filter($texts, 'strlen'), true), 'paths' => array_fill_keys(array_filter($paths, 'strlen'), true)];
        }
        $rules = [];
        $drop = array_fill_keys(array_map($fold, (array) ($data['stop_words'] ?? [])), true);
        foreach ((array) ($data['columns'] ?? []) as $r) {
            $words = array_values(array_filter(array_map($fold, (array) ($r['words'] ?? [])), 'strlen'));
            foreach ($words as $w) { foreach (explode(' ', $w) as $t) { $drop[$t] = true; } }
            $rules[] = ['kinds' => array_values(array_map('strval', (array) ($r['kinds'] ?? []))),
                'types' => array_fill_keys(array_map(static fn($t): string => strtolower((string) $t), (array) ($r['types'] ?? [])), true), 'words' => $words];
        }
        return new self($kinds, $rules, array_values(array_map('strval', (array) ($data['default'] ?? []))), $drop);
    }

    /** @return list<string> the kinds of page a column is likely on, in order, each once */
    public function kindsFor(string $name, string $type, string $description = ''): array
    {
        $text = ' ' . IdentityTokens::fold($name . ' ' . $description) . ' ';
        $type = strtolower($type);
        $out = [];
        foreach ($this->rules as $r) {
            $hit = isset($r['types'][$type]);
            foreach ($r['words'] as $w) {
                if ($hit) { break; }
                $hit = str_contains($text, ' ' . $w . ' ');
            }
            if ($hit) { foreach ($r['kinds'] as $k) { $out[$k] = true; } }
        }
        return $out === [] ? $this->default : array_keys($out);
    }

    /** What a column is about: the words of its name left once the rules' words, stop words, numbers and units are out ('' none). */
    public function subjectOf(string $name): string
    {
        $left = array_values(array_filter(explode(' ', IdentityTokens::fold($name)),
            fn(string $t): bool => $t !== '' && !isset($this->drop[$t]) && preg_match('/^\d+$/', $t) !== 1 && mb_strlen($t) > 1));
        if (count($left) === 1 && mb_strlen($left[0]) < self::LONE_WORD) { return ''; }
        return implode(' ', $left);
    }

    /**
     * The first link of the site's own pages that is of $kind, none of $planned (pages already asked for) and not the site's
     * home page; for `subject`, a link whose text holds every word of one of $phrases, the phrases in their order first.
     *
     * @param list<array{0: string, 1: string}> $links a page's links (url, text)
     * @param list<string> $phrases what the column is about, then the request's subject
     * @param list<string> $planned
     */
    public function link(string $kind, array $links, string $siteUrl, array $phrases = [], array $planned = []): ?string
    {
        $own = $this->ownLinks($links, $siteUrl, $planned);
        if ($kind === self::SUBJECT) {
            foreach ($phrases as $p) {
                $words = array_values(array_filter(explode(' ', IdentityTokens::fold($p)), 'strlen'));
                if ($words === []) { continue; }
                foreach ($own as [$url, $text]) {
                    $have = array_flip(explode(' ', IdentityTokens::fold($text)));
                    if (array_diff($words, array_keys($have)) === []) { return $url; }
                }
            }
            return null;
        }
        $k = $this->kinds[$kind] ?? null;
        if ($k === null) { return null; }
        foreach ($own as [$url, $text]) {
            $t = IdentityTokens::fold($text);
            if ($t !== '' && (isset($k['texts'][$t]) || $this->holdsRun(' ' . $t . ' ', $k['texts']))) { return $url; }
            foreach (explode('/', strtolower(rawurldecode((string) parse_url($url, PHP_URL_PATH)))) as $seg) {
                $seg = (string) preg_replace('/\.(html?|php|aspx?)$/', '', $seg);
                if ($seg === '') { continue; }
                if (isset($k['paths'][$seg])) { return $url; }
                $words = preg_split('/[-_]+/', $seg) ?: [];
                foreach ($words as $w) { if ($w !== '' && isset($k['paths'][$w])) { return $url; } }
            }
        }
        return null;
    }

    /** @param array<string, true> $texts */
    private function holdsRun(string $text, array $texts): bool
    {
        foreach (array_keys($texts) as $x) {
            if (str_contains($text, ' ' . $x . ' ')) { return true; }
        }
        return false;
    }

    /**
     * The links that are the site's own pages: its host or a subdomain of it (or it of theirs), on a code host the repository's
     * own pages; never its home page, a link to another page's fragment only, or a page already planned.
     *
     * @param list<array{0: string, 1: string}> $links @param list<string> $planned @return list<array{0: string, 1: string}>
     */
    private function ownLinks(array $links, string $siteUrl, array $planned): array
    {
        $site = PageLinks::bare((string) parse_url($siteUrl, PHP_URL_HOST));
        if ($site === '') { return []; }
        $code = OwnWebsite::onCodeHost($siteUrl);
        $repo = $code ? OwnWebsite::repository($siteUrl) : null;
        if ($code && $repo === null) { return []; }
        $home = PageLinks::canonical($siteUrl);
        $skip = array_fill_keys(array_map(static fn(string $u): string => PageLinks::canonical($u), $planned), true);
        $out = [];
        foreach ($links as [$url, $text]) {
            $h = PageLinks::bare((string) parse_url($url, PHP_URL_HOST));
            if ($h === '' || ($h !== $site && !str_ends_with($h, '.' . $site) && !str_ends_with($site, '.' . $h))) { continue; }
            if ($repo !== null && (OwnWebsite::repository($url)['root'] ?? '') !== $repo['root']) { continue; }
            $c = PageLinks::canonical($url);
            if ($c === $home || isset($skip[$c]) || rtrim((string) parse_url($url, PHP_URL_PATH), '/') === '' && (string) parse_url($url, PHP_URL_QUERY) === '') { continue; }
            $out[] = [$url, (string) $text];
        }
        return $out;
    }
}
