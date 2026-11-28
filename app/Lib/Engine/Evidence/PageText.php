<?php

declare(strict_types=1);

namespace App\Lib\Engine\Evidence;

use App\Lib\Harvester\Read\HtmlText;

/**
 * A saved read of a page as the text its values are checked against (ValueMatch::page): a markdown read as it is, a page's
 * HTML as the reader reads it (HtmlText: its visible text, its links' targets, its inline data), a recipe's JSON answer as its
 * values, one a line. Rules only: nothing is fetched.
 */
final class PageText
{
    /** Most characters of one saved copy read: a value is looked for in what comes first. */
    public const MAX_CHARS = 600000;

    public static function of(string $body, string $url): string
    {
        $b = trim($body);
        if ($b === '') { return ''; }
        if (($b[0] === '{' || $b[0] === '[') && is_array($json = json_decode($b, true))) {
            return mb_substr(implode("\n", self::scalars($json)), 0, self::MAX_CHARS);
        }
        if (preg_match('/<(html|body|head|div|p|span|a|table|ul|li|h[1-6])\b/i', mb_substr($b, 0, 5000)) === 1) {
            return HtmlText::from($b, $url, self::MAX_CHARS);
        }
        return mb_substr($b, 0, self::MAX_CHARS);
    }

    /** Every scalar of a JSON answer, in order. @param array<mixed> $json @return list<string> */
    private static function scalars(array $json): array
    {
        $out = [];
        array_walk_recursive($json, static function (mixed $v) use (&$out): void {
            if (is_string($v) && trim($v) !== '') { $out[] = $v; }
            elseif (is_int($v) || is_float($v)) { $out[] = (string) $v; }
        });
        return $out;
    }
}
