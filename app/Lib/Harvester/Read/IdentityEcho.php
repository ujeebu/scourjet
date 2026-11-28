<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Harvester\Entity\IdentityTokens;

/**
 * An entry's name that only copies another of its values: a reference list in citation form
 * (authors, journal, year, DOI, no title) read with the journal as the paper's title. The name
 * is then unknown, not the other column's value: it is left out unless the entry's own block (the
 * page line holding another of its values: its DOI, its authors) writes the value twice (once as the name, once as a value
 * of its own: a heading, then an address line); with no such line, unless the page writes
 * it twice for each entry carrying it. The value is counted where the page writes it whole: not as the start of a longer
 * name ("Nature" in "Nature Communications").
 */
final class IdentityEcho
{
    /**
     * The column whose value the identity only copies, or null.
     *
     * @param array<string, mixed> $data the entry's values
     * @param int $entries the page's entries whose name copies that same value (each would need two writings)
     */
    public static function of(array $data, ?string $identity, string $pageText, int $entries = 1): ?string
    {
        if ($identity === null || !is_scalar($data[$identity] ?? null)) { return null; }
        $name = IdentityTokens::fold((string) $data[$identity]);
        if ($name === '') { return null; }
        foreach ($data as $f => $v) {
            if ($f === $identity || !is_scalar($v) || IdentityTokens::fold((string) $v) !== $name) { continue; }
            // The entry's own block, found by another of its values the page writes (a DOI, its authors): two writings there.
            $block = self::block($data, [$identity, $f], $pageText);
            // Inside the block, a writing that is part of another of its values (the journal's name in its DOI or link) is none:
            // a value the entry shows only once is copied, whatever its length.
            if ($block !== null) { return self::writings((string) $data[$identity], self::withoutValues($block, $data, [$identity, $f])) >= 2 ? null : (string) $f; }
            return self::writings((string) $data[$identity], $pageText) >= 2 * max(1, $entries) ? null : (string) $f;
        }
        return null;
    }

    /** Longest line of an entry's block kept whole; a longer one is cut to a window around the anchor. */
    private const BLOCK_CHARS = 1500;
    private const WINDOW = 400;

    /**
     * The page line holding another value of the entry (8 characters or more, its longest first),
     * or null when the page writes none of them.
     *
     * @param array<string, mixed> $data
     * @param list<string> $skip the fields not to anchor on
     */
    private static function block(array $data, array $skip, string $pageText): ?string
    {
        $anchors = [];
        foreach ($data as $f => $v) {
            if (in_array($f, $skip, true) || !is_scalar($v) || mb_strlen(trim((string) $v)) < 8) { continue; }
            $anchors[] = trim(preg_replace('#^https?://(dx\.)?doi\.org/#i', '', (string) $v) ?? (string) $v);
        }
        usort($anchors, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $lines = preg_split('/\R/u', $pageText) ?: [];
        foreach ($anchors as $a) {
            $probe = mb_substr($a, 0, 60);
            foreach ($lines as $line) {
                $at = mb_stripos($line, $probe);
                if ($at === false) { continue; }
                return mb_strlen($line) <= self::BLOCK_CHARS ? $line : mb_substr($line, max(0, $at - self::WINDOW), 2 * self::WINDOW + mb_strlen($probe));
            }
        }
        return null;
    }

    /** @param array<string, mixed> $data @param list<string> $skip The block with the entry's other values (but $skip's) taken out. */
    private static function withoutValues(string $block, array $data, array $skip): string
    {
        $values = [];
        foreach ($data as $f => $v) {
            if (in_array($f, $skip, true) || !is_scalar($v) || mb_strlen(trim((string) $v)) < 8) { continue; }
            $values[] = trim((string) $v);
            $bare = preg_replace('#^https?://(dx\.)?doi\.org/#i', '', trim((string) $v)) ?? '';
            if ($bare !== trim((string) $v)) { $values[] = $bare; }
        }
        usort($values, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($values as $v) { $block = str_ireplace($v, ' ', $block); }
        return $block;
    }

    /** How often the page writes the value whole (not followed by another word, nor preceded by one of its own letters). */
    private static function writings(string $value, string $pageText): int
    {
        // A tag or a line break ends a writing: a heading's name is whole even when text follows the tag.
        $text = trim(preg_replace('/[ \t]+/u', ' ', preg_replace('/\R/u', ' | ', strip_tags(str_replace('<', ' | <', $pageText))) ?? '') ?? '');
        $v = preg_quote(trim(preg_replace('/\s+/u', ' ', $value) ?? ''), '/');
        return (int) preg_match_all('/(?<![\p{L}\p{N}])' . $v . '(?![\p{L}\p{N}])(?!\s+\p{L})/iu', $text);
    }
}
