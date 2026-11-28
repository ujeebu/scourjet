<?php

namespace App\Lib\I18n;

/**
 * The pseudo-locale's text (Lang::PSEUDO, tests and screenshots): each letter of a message accented, about a third more
 * length, the whole between ⟦ and ⟧. Placeholders, the plural and select structure, #, and th()'s <name> tags are kept,
 * so the message still formats. A string on a page that is not in brackets did not go through the catalogs.
 */
final class Pseudo
{
    public const OPEN = '⟦';
    public const CLOSE = '⟧';

    private const MAP = ['a' => 'á', 'b' => 'ƀ', 'c' => 'ç', 'd' => 'ð', 'e' => 'é', 'f' => 'ƒ', 'g' => 'ĝ', 'h' => 'ĥ', 'i' => 'í',
        'j' => 'ĵ', 'k' => 'ķ', 'l' => 'ļ', 'n' => 'ñ', 'o' => 'ó', 'r' => 'ŕ', 's' => 'š', 't' => 'ţ', 'u' => 'ú', 'w' => 'ŵ',
        'y' => 'ý', 'z' => 'ž', 'A' => 'Å', 'C' => 'Ç', 'E' => 'É', 'I' => 'Î', 'N' => 'Ñ', 'O' => 'Ö', 'S' => 'Š', 'U' => 'Û', 'Y' => 'Ý'];

    public static function of(string $message): string
    {
        $text = self::text($message);
        $letters = (int) preg_match_all('/\p{L}/u', (string) preg_replace('/\{[^{}]*\}|<[^>]*>/', '', $message));
        return self::OPEN . $text . ($letters > 0 ? ' ' . str_repeat('~', (int) ceil($letters * 0.3)) : '') . self::CLOSE;
    }

    private static function text(string $m): string
    {
        $out = '';
        $len = strlen($m);
        $i = 0;
        while ($i < $len) {
            $c = $m[$i];
            if ($c === '{') {
                $end = self::closing($m, $i);
                if ($end === null) { return $out . substr($m, $i); }
                $inner = substr($m, $i + 1, $end - $i - 1);
                $parts = explode(',', $inner, 3);
                $type = isset($parts[1]) ? strtolower(trim($parts[1])) : '';
                $out .= in_array($type, ['plural', 'select', 'selectordinal'], true)
                    ? '{' . $parts[0] . ',' . $parts[1] . ',' . self::branches($parts[2] ?? '') . '}'
                    : '{' . $inner . '}';
                $i = $end + 1;
                continue;
            }
            if ($c === '<' && preg_match('#^</?[a-z][a-z0-9_]*>#i', substr($m, $i, 40), $t) === 1) {
                $out .= $t[0];
                $i += strlen($t[0]);
                continue;
            }
            $ch = mb_substr(substr($m, $i, 4), 0, 1, 'UTF-8');
            if ($ch === '') { $ch = $c; }
            $out .= self::MAP[$ch] ?? $ch;
            $i += strlen($ch);
        }
        return $out;
    }

    /** Each branch's text accented, the selectors (one, other, =0) as they are. */
    private static function branches(string $s): string
    {
        $out = '';
        $len = strlen($s);
        $i = 0;
        while ($i < $len) {
            if ($s[$i] === '{') {
                $end = self::closing($s, $i);
                if ($end === null) { return $out . substr($s, $i); }
                $out .= '{' . self::text(substr($s, $i + 1, $end - $i - 1)) . '}';
                $i = $end + 1;
                continue;
            }
            $out .= $s[$i];
            $i++;
        }
        return $out;
    }

    private static function closing(string $s, int $open): ?int
    {
        $depth = 0;
        for ($i = $open, $n = strlen($s); $i < $n; $i++) {
            if ($s[$i] === '{') { $depth++; }
            elseif ($s[$i] === '}' && --$depth === 0) { return $i; }
        }
        return null;
    }
}
