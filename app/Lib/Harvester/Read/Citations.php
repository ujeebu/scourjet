<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Harvester\Entity\IdentityTokens;

/**
 * Whether an entry is a citation inside another document: the page line that holds it (its name,
 * else another of its values of 8 characters or more) stands under a heading that names the
 * document's list of cited works (References, Bibliography: app/Config/reference_headings.json),
 * before the next heading. Such an entry is a lead to its own page, never a row of the citing page
 * (Campaign\PagePipeline): a document's references are the works it cites, of any year or subject.
 */
final class Citations
{
    /** A heading line: a markdown heading, an html heading, or a short line alone that is one of the headings. */
    private const SHORT_LINE = 40;

    /** @param array<string, mixed> $data the entry's values */
    public static function cited(array $data, ?string $identity, string $pageText): bool
    {
        if ($pageText === '') { return false; }
        $probes = [];
        if ($identity !== null && is_scalar($data[$identity] ?? null) && trim((string) $data[$identity]) !== '') { $probes[] = trim((string) $data[$identity]); }
        foreach ($data as $f => $v) {
            if ($f !== $identity && is_scalar($v) && mb_strlen(trim((string) $v)) >= 8) { $probes[] = trim((string) $v); }
        }
        if ($probes === []) { return false; }
        $lines = preg_split('/\R/u', $pageText) ?: [];
        foreach ($probes as $p) {
            $probe = mb_substr($p, 0, 60);
            foreach ($lines as $i => $line) {
                if (mb_stripos($line, $probe) === false) { continue; }
                return self::underReferences($lines, $i);
            }
        }
        return false;
    }

    /** @param list<string> $lines */
    private static function underReferences(array $lines, int $at): bool
    {
        for ($i = $at; $i >= 0; $i--) {
            $heading = self::heading($lines[$i]);
            if ($heading === null) { continue; }
            return isset(self::headings()[$heading]);
        }
        return false;
    }

    /** The folded words of a heading line, or null when the line is no heading. */
    private static function heading(string $line): ?string
    {
        $l = trim($line);
        if (preg_match('/^#{1,6}\s+(.+)$/u', $l, $m) === 1) { return self::fold($m[1]); }
        if (preg_match('#^<h[1-6][^>]*>(.*?)</h[1-6]>#iu', $l, $m) === 1) { return self::fold(strip_tags($m[1])); }
        if ($l !== '' && mb_strlen($l) <= self::SHORT_LINE && isset(self::headings()[self::fold($l)])) { return self::fold($l); }
        return null;
    }

    private static function fold(string $s): string
    {
        return IdentityTokens::fold(trim((string) preg_replace('/[\d.:*_]+/u', ' ', strip_tags($s))));
    }

    /** @var array<string, true>|null */
    private static ?array $headings = null;

    /** @return array<string, true> */
    private static function headings(): array
    {
        if (self::$headings === null) {
            self::$headings = [];
            // Every language's: app/Config/reference_headings.json through Language\Vocabulary.
            foreach (\App\Lib\Harvester\Language\Vocabulary::words('reference_headings', 'headings') as $h) { self::$headings[IdentityTokens::fold($h)] = true; }
        }
        return self::$headings;
    }
}
