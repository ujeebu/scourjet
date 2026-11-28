<?php

namespace App\Lib\I18n;

use Taphra\L10n;

/**
 * Text in the page's language, English source text as the key (the global t(), th() and ta() call these). The catalogs
 * are app/Translations/<lang>.yml; a string a catalog lacks shows in English, formatted. Messages are ICU MessageFormat:
 * {name} for a value, {count, plural, one {# row} other {# rows}} for a count (French and Spanish plurals and digits come
 * from intl), {kind, select, ...} for a choice. A sentence is always one message, never pieces glued together.
 *
 * French typography is applied to the catalog's text here (Typography): a translation is written with plain spaces.
 */
final class Text
{
    /** Plain text, not escaped: for code, and for views that escape what they print. @param array<string, mixed> $args */
    public static function t(string $source, array $args = [], ?string $context = null): string
    {
        $lang = Lang::current();
        return L10n::format(self::raw($source, $context), $args, $lang === Lang::PSEUDO ? Lang::SOURCE : $lang);
    }

    /**
     * The message in the page's language as written, not formatted: for a script that formats it with its own values
     * (the public table's count line). The English when the catalog has none.
     */
    public static function raw(string $source, ?string $context = null): string
    {
        $lang = Lang::current();
        if ($lang === Lang::PSEUDO) { return Pseudo::of($source); }
        if ($lang === Lang::SOURCE) { return $source; }
        $catalog = L10n::catalog($lang);
        $key = L10n::catalogKey($source, $context);
        return isset($catalog[$key]) ? Typography::apply($catalog[$key], $lang) : $source;
    }

    /**
     * An element's text as HTML: the message escaped (&, < and >; quotes stay as written), then its values put in.
     * A string value is HTML the caller made safe; a number is formatted. A pair of tags in the message, <name>…</name>,
     * takes the opening tag given as the value of name (the closing tag follows from it), so a link stays inside its
     * sentence: th('Read the <policy>usage policy</policy>.', ['policy' => '<a href="/policy">']).
     *
     * @param array<string, mixed> $args
     */
    public static function html(string $source, array $args = [], ?string $context = null): string
    {
        $tags = [];
        $tokens = [];
        $values = [];
        foreach ($args as $k => $v) {
            $k = (string) $k;
            if (str_contains($source, '<' . $k . '>')) { $tags[$k] = (string) $v; continue; }
            if (is_int($v) || is_float($v)) { $values[$k] = $v; continue; }
            $token = "\u{E000}" . count($tokens) . "\u{E001}";
            $tokens[$token] = (string) $v;
            $values[$k] = $token;
        }
        $out = htmlspecialchars(self::t($source, $values, $context), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        foreach ($tags as $name => $open) {
            $element = preg_match('/^<([a-z][a-z0-9]*)/i', $open, $m) === 1 ? strtolower($m[1]) : 'span';
            $out = str_replace(['&lt;' . $name . '&gt;', '&lt;/' . $name . '&gt;'], [$open, '</' . $element . '>'], $out);
        }
        return $tokens === [] ? $out : strtr($out, $tokens);
    }

    /** An attribute's value: the text escaped for a double-quoted attribute (&, <, > and "). @param array<string, mixed> $args */
    public static function attr(string $source, array $args = [], ?string $context = null): string
    {
        return htmlspecialchars(self::t($source, $args, $context), ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** The tag names a message uses for th()'s <name>…</name> pairs, sorted. @return list<string> */
    public static function tags(string $message): array
    {
        preg_match_all('#<([a-z][a-z0-9_]*)>#i', $message, $m);
        $out = array_values(array_unique($m[1]));
        sort($out);
        return $out;
    }
}
