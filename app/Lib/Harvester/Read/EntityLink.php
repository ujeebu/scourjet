<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Harvester\Entity\{IdentityTokens, Normalizer};

/**
 * The link to an entry's own page (a paper's, a product offer's, a channel's), for the schema's one
 * url column that is not a website (Entity\Normalizer::websiteFieldNames: a website is the entity's
 * own site, never a page about it on another site). It is filled only from what shows the page is
 * the entry's own:
 *  - the page's link list labels the link with the entry's name (the link's words are mostly its
 *    name: a paper's title, never a card naming it among other things);
 *  - the page itself, when it is the one entry the page gives and the search says what one row is;
 *  - an identifier that names its own link (a DOI: app/Config/identifier_links.json).
 * A link the reader gave for an entry of another kind (a video for a channel) is never taken.
 */
final class EntityLink
{
    /** The name's words must make at least this share of the link label's words. */
    private const LABEL_SHARE = 0.6;

    /** The schema's one url column that is not a website, or null (none, or several). */
    public static function field(array $schema): ?string
    {
        $website = Normalizer::websiteFieldNames($schema);
        $out = [];
        foreach ($schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($type === 'url' && $name !== '' && !in_array($name, $website, true)) { $out[] = $name; }
        }
        return count($out) === 1 ? $out[0] : null;
    }

    /** True when the page's link list labels $url with the entry's name $name. */
    public static function labelled(string $url, string $name, string $pageText): bool
    {
        $nameWords = IdentityTokens::sequence($name);
        if ($nameWords === [] || $url === '' || $pageText === '') { return false; }
        foreach (PageLinkList::split($pageText)[1] as [$label, $href]) {
            if (rtrim($href, '/') !== rtrim($url, '/')) { continue; }
            $labelWords = IdentityTokens::sequence($label);
            if ($labelWords !== [] && array_diff($nameWords, $labelWords) === [] && count($nameWords) >= self::LABEL_SHARE * count($labelWords)) {
                return true;
            }
        }
        return false;
    }

    /** Most words of a name the page's address must hold (a long title's slug is often cut short). */
    private const ADDRESS_WORDS = 3;

    /** The shortest identifier (its letters and digits) the page's address is looked for. */
    private const ADDRESS_ID_LEN = 6;

    /**
     * True when a page's address names the entry as its own page: its words (for a name of
     * ADDRESS_WORDS words or fewer all of them, else at least ADDRESS_WORDS; a word also counts
     * written into a longer one, as "/c/ThePlainBagel" writes "plain") or an identifier the entry
     * holds (a text value with a digit and a letter or separator, at least ADDRESS_ID_LEN letters
     * and digits: a DOI, also written as its link, a notice reference). A page addressed by another thing's id (a video's,
     * for a channel) is not the entry's own.
     *
     * @param list<string> $names the entry's names (its read name, the name it was followed by)
     * @param array<string,mixed> $values the entry's values
     * @param array<string,string> $types field => type (only text values are identifiers)
     */
    public static function addressed(string $url, array $names, array $values = [], array $types = []): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['host'] ?? '') === '') { return false; }
        $folded = IdentityTokens::fold(($parts['host'] ?? '') . ' ' . ($parts['path'] ?? '') . ' ' . ($parts['query'] ?? ''));
        $tokens = array_fill_keys(explode(' ', $folded), true);
        $squeezed = str_replace(' ', '', $folded);
        foreach ($names as $name) {
            $words = IdentityTokens::significant(IdentityTokens::sequence((string) $name));
            if ($words === []) { continue; }
            $found = 0;
            foreach ($words as $w) {
                if (isset($tokens[$w]) || str_contains($squeezed, $w)) { $found++; }
            }
            if ($found >= min(count($words), self::ADDRESS_WORDS)) { return true; }
        }
        foreach ($values as $f => $v) {
            if (!is_string($v) || !in_array($types[$f] ?? 'string', ['string', 'text'], true)) { continue; }
            // An identifier written as its own link (a DOI as a link): its path is the identifier.
            $v = preg_match('#^https?://#i', trim($v)) === 1 ? ltrim((string) (parse_url(trim($v), PHP_URL_PATH) ?? ''), '/') : $v;
            $id = str_replace(' ', '', IdentityTokens::fold($v));
            if (mb_strlen($id) >= self::ADDRESS_ID_LEN && preg_match('/\d/', $id) === 1 && preg_match('/\p{L}|[.\/-]/u', $v) === 1 && str_contains($squeezed, $id)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The link an identifier among the row's values names (app/Config/identifier_links.json), or null.
     *
     * @param array<string,mixed> $values
     */
    public static function derived(array $values): ?string
    {
        foreach ($values as $v) {
            if (!is_scalar($v)) { continue; }
            $v = trim((string) $v);
            foreach (self::schemes() as $s) {
                if (@preg_match('#' . str_replace('#', '\#', (string) ($s['pattern'] ?? '')) . '#u', $v) === 1) {
                    return str_replace('{value}', $v, (string) ($s['link'] ?? ''));
                }
            }
        }
        return null;
    }

    /** @var list<array<string,string>>|null */
    private static ?array $schemes = null;

    /** @return list<array<string,string>> */
    private static function schemes(): array
    {
        if (self::$schemes === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/identifier_links.json'), true);
            self::$schemes = array_values(array_filter((array) ($j['schemes'] ?? []), static fn($s): bool => is_array($s) && !empty($s['pattern']) && !empty($s['link'])));
        }
        return self::$schemes;
    }
}
