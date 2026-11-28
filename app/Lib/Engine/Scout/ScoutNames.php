<?php

declare(strict_types=1);

namespace App\Lib\Engine\Scout;

use App\Lib\Harvester\Entity\IdentityTokens;

/**
 * Whether what a page gave names a first answer's row (ScoutReads), and whether two rows' names are one (the battery's
 * scorer): names folded into tokens (Entity\IdentityTokens: case, accents and punctuation aside, a title dropped), one name
 * holding every word of the other and at least half of its words ("Sylter Teehaus" in "Das Sylter Teehaus Teekula"; "Tea"
 * alone is not "Tea Kontor Kiel").
 */
final class ScoutNames
{
    /** Longest value of an entry read as a name: a longer one is a description, never a name. */
    private const MAX_NAME_CHARS = 160;

    public static function same(string $a, string $b): bool
    {
        $x = IdentityTokens::sequence($a);
        $y = IdentityTokens::sequence($b);
        if ($x === [] || $y === []) { return false; }
        if ($x === $y) { return true; }
        [$short, $long] = count($x) <= count($y) ? [$x, $y] : [$y, $x];
        $shared = IdentityTokens::coverage($long, $short);
        if ($shared === null || $shared < 1) { return false; }
        return 2 * count(IdentityTokens::significant($short)) >= count(IdentityTokens::significant($long));
    }

    /** True when one of an entry's text values (a name, a title: at most MAX_NAME_CHARS) is $name. @param array<string, mixed> $data */
    public static function inEntry(string $name, array $data): bool
    {
        foreach ($data as $v) {
            if (!is_string($v) || trim($v) === '' || mb_strlen($v) > self::MAX_NAME_CHARS) { continue; }
            if (self::same($name, $v)) { return true; }
        }
        return false;
    }

    /** True when the page's text writes $name, its words in a row (both folded; markup left out). */
    public static function inText(string $name, string $text): bool
    {
        $n = implode(' ', IdentityTokens::sequence($name));
        if ($n === '' || trim($text) === '') { return false; }
        return str_contains(' ' . implode(' ', IdentityTokens::sequence(strip_tags($text))) . ' ', ' ' . $n . ' ');
    }
}
