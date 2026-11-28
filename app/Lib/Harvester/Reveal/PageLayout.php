<?php
namespace App\Lib\Harvester\Reveal;

/**
 * A page's layout as its URL path shape: what one host's pages of a kind share, so a reveal
 * recipe, a learned recipe or a mark learned on one detail page applies to its siblings, and to
 * no page of another template. Each path segment that names one entity is generalised:
 * - `{id}`: digits only, or a code with no word of three letters or more in it (`fp9p39z9`);
 * - `{slug}`: words joined by a hyphen or an underscore, with or without digits
 *   (`dr-amina-benali-223864`), or a segment longer than 40 characters;
 * - a segment made only of the words that name a sub-page (app/Config/subpage_words.json:
 *   `reviews`, `photos-and-videos`, `prise-de-rendez-vous`) keeps its name.
 * Any other segment keeps its name, lower case. The query and the fragment are dropped.
 *
 *     /doctor/kind/city/name-of-entity-123  =>  /doctor/kind/city/{slug}
 *     /annonceur/name-of-firm/3040980/city.php  =>  /annonceur/{slug}/{id}/city.php
 */
final class PageLayout
{
    /** @var ?array<string,true> */
    private static ?array $subPageWords = null;

    public static function of(string $url): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $out = [];
        foreach (explode('/', trim($path, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $out[] = self::segment(strtolower(rawurldecode($seg)));
        }
        return '/' . implode('/', $out);
    }

    private static function segment(string $seg): string
    {
        $joined = preg_match('/[-_]/', $seg) === 1;
        $digit = preg_match('/\d/', $seg) === 1;
        if (!$joined && !$digit && strlen($seg) <= 40) {
            return $seg;
        }
        $words = array_values(array_filter(preg_split('/[-_]+/', $seg) ?: [], static fn(string $w): bool => $w !== ''));
        if ($words !== [] && !$digit && array_diff($words, array_keys(self::subPageWords())) === []) {
            return $seg;   // a sub-page: reviews, photos-and-videos
        }
        if (preg_match('/^\d+$/', $seg) === 1 || preg_match('/\p{L}{3,}/u', $seg) !== 1) {
            return '{id}';
        }
        return '{slug}';
    }

    /**
     * The key a layout had before ids and slugs were told apart: every generalised segment, and
     * every kept segment the earlier scheme generalised (a digit, a hyphen or an underscore, more
     * than 40 characters), is `*`. Every new key that generalises to an old key is one of the
     * layouts that old key stood for, so an entry kept under it is read as theirs (a fallback).
     */
    public static function legacy(string $layout): string
    {
        $out = [];
        foreach (explode('/', trim($layout, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $out[] = in_array($seg, ['{id}', '{slug}', '*'], true) || preg_match('/\d/', $seg) === 1 || preg_match('/[-_]/', $seg) === 1 || strlen($seg) > 40 ? '*' : $seg;
        }
        return '/' . implode('/', $out);
    }

    /** @return array<string,true> */
    private static function subPageWords(): array
    {
        if (self::$subPageWords === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/subpage_words.json'), true);
            self::$subPageWords = array_fill_keys(array_map('strval', (array) ($json['words'] ?? [])), true);
        }
        return self::$subPageWords;
    }

    /** The host without `www.`, lower case. */
    public static function host(string $url): string
    {
        $h = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
