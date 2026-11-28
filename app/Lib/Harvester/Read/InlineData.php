<?php
namespace App\Lib\Harvester\Read;

/**
 * Data a page carries only in its inline scripts (JSON-LD, `application/json` blocks and
 * app-state objects assigned in script, `window.x = {…}` / `= […]`) as text lines for the
 * reading LLM. An object is kept when one of its keys names a field the schema wants and the
 * value fits that field's type (InlineKeys, app/Config/field_synonyms.json); its identity, link
 * and currency values are kept with it, so they stay tied to their entry:
 *
 *     full_name: Dr. A | phone_number: +1 555 0100 | profile_url: https://…
 *
 * A key with a generic word only (url, site, key) keeps nothing, so a script's settings (a
 * captcha's site key, an API's url) are not taken for an entry. Generic: no site's script is
 * known; anything that does not parse as JSON is skipped.
 */
final class InlineData
{
    /** Most lines kept from one page. */
    public const MAX_LINES = 400;
    /** Longest value kept (a value past it is no contact detail). */
    private const MAX_VALUE = 300;
    /** Deepest nesting walked. */
    private const MAX_DEPTH = 12;
    /** Script bodies longer than this are not scanned for assigned objects (a bundled library). */
    private const MAX_SCRIPT = 500000;
    /** Most script bytes scanned on one page. */
    private const MAX_SCANNED = 2000000;
    /** Longest line kept (an object with many wanted values is cut there). */
    private const MAX_LINE = 600;

    /**
     * The lines, under a "Page data:" heading; '' when the page carries none.
     *
     * @param array $schema the fields the page is read for (empty: every type the synonyms list knows)
     */
    public static function text(string $html, array $schema = []): string
    {
        $lines = self::lines($html, $schema);
        return $lines === [] ? '' : "Page data:\n" . implode("\n", $lines);
    }

    /** @return list<string> */
    public static function lines(string $html, array $schema = []): array
    {
        if (stripos($html, '<script') === false) {
            return [];
        }
        $keys = new InlineKeys($schema);
        $out = [];
        $scanned = 0;
        if (preg_match_all('#<script\b([^>]*)>(.*?)</script>#is', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as [, $attrs, $body]) {
                $scanned += strlen($body);
                if ($scanned > self::MAX_SCANNED) {
                    break;
                }
                foreach (self::values($attrs, $body) as $v) {
                    self::walk($v, $keys, $out, 0);
                    if (count($out) >= self::MAX_LINES) {
                        break 2;
                    }
                }
            }
        }
        return array_slice(array_keys($out), 0, self::MAX_LINES);
    }

    /**
     * Every JSON value the page's scripts hold, for a deterministic lookup (Read\InlineRecord),
     * never for the reading LLM's text (lines() is unchanged): the values lines() reads, and the
     * page data a framework streams into the page as strings (`self.__next_f.push([1, "…"])`,
     * each chunk a run of `id:value` records, a text record running on into the next id),
     * decoded. Anything that does not parse is skipped.
     *
     * @return list<mixed>
     */
    public static function documents(string $html): array
    {
        if (stripos($html, '<script') === false) {
            return [];
        }
        $out = [];
        $scanned = 0;
        if (preg_match_all('#<script\b([^>]*)>(.*?)</script>#is', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as [, $attrs, $body]) {
                $scanned += strlen($body);
                if ($scanned > self::MAX_SCANNED) {
                    break;
                }
                array_push($out, ...self::values($attrs, $body), ...self::streamed($body));
            }
        }
        return $out;
    }

    /**
     * The values of a script that pushes page data as strings (`….push([1, "<chunk>"])`): each
     * chunk JSON-decoded, then each `id:` record in it that opens with an object or a list.
     *
     * @return list<mixed>
     */
    private static function streamed(string $body): array
    {
        if (strlen($body) > self::MAX_SCRIPT || !preg_match_all('/\.push\(\s*(?=\[)/', $body, $at, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $out = [];
        foreach ($at[0] as [$match, $offset]) {
            $literal = self::literal($body, $offset + strlen($match));
            $args = $literal !== null ? json_decode($literal, true) : null;
            $chunk = is_array($args) && is_string($args[1] ?? null) ? $args[1] : null;
            // A record starts with its short id: after a line break, or right after a text record,
            // which has no line break of its own ("…the end of a text.13:[…]").
            if ($chunk === null || !preg_match_all('/(?<![0-9a-z"\\\\])[0-9a-z]{1,8}:(?=[\[{])/i', $chunk, $rec, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($rec[0] as [$head, $at2]) {
                $value = self::literal($chunk, $at2 + strlen($head));
                $v = $value !== null ? json_decode($value, true) : null;
                if (is_array($v) && $v !== []) {
                    $out[] = $v;
                }
            }
        }
        return $out;
    }

    /** @return list<mixed> the JSON values a script holds */
    private static function values(string $attrs, string $body): array
    {
        $body = trim(preg_replace('#^\s*(<!--|//\s*<!\[CDATA\[)|(-->|//\s*\]\]>)\s*$#', '', $body) ?? $body);
        if ($body === '') {
            return [];
        }
        if (preg_match('#\btype\s*=\s*["\']?[^"\'>]*json#i', $attrs)) {
            $v = json_decode($body, true);
            return is_array($v) ? [$v] : [];
        }
        if (strlen($body) > self::MAX_SCRIPT || !preg_match_all('/=\s*(?=[\[{])/', $body, $at, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $out = [];
        foreach ($at[0] as [$match, $offset]) {
            $literal = self::literal($body, $offset + strlen($match));
            if ($literal === null) {
                continue;
            }
            $v = json_decode($literal, true);
            if (is_array($v) && $v !== []) {
                $out[] = $v;
            }
        }
        return $out;
    }

    /** The balanced {…} or […] starting at $start (strings respected), or null. */
    private static function literal(string $s, int $start): ?string
    {
        $depth = 0;
        $quote = null;
        for ($i = $start, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === '"' || $c === "'" || $c === '`') {
                $quote = $c;
            } elseif ($c === '{' || $c === '[') {
                $depth++;
            } elseif ($c === '}' || $c === ']') {
                $depth--;
                if ($depth === 0) {
                    return substr($s, $start, $i - $start + 1);
                }
            }
        }
        return null;
    }

    /**
     * @param array<string,true> $out lines found so far (in order)
     * @param list<string> $inherited the nearest enclosing object's identity parts: a nested
     *        object without an identity of its own (an Offer under its Product) is kept with them
     */
    private static function walk(mixed $v, InlineKeys $keys, array &$out, int $depth, array $inherited = []): void
    {
        if (!is_array($v) || $depth > self::MAX_DEPTH || count($out) >= self::MAX_LINES) {
            return;
        }
        $scalars = [];
        foreach ($v as $k => $x) {
            if (is_string($k) && (is_string($x) || is_int($x) || is_float($x)) && trim((string) $x) !== '' && mb_strlen((string) $x) <= self::MAX_VALUE) {
                $scalars[$k] = self::flat((string) $x);
            }
        }
        $parts = [];
        $identity = [];
        $wanted = false;
        foreach ($v as $k => $x) {
            if (!is_string($k)) {
                continue;
            }
            if (!isset($scalars[$k])) {
                // A key naming a wanted field over a nested object or list (author: [{name}],
                // baseSalary: {currency, value: {…}}): its names and values are kept for it.
                $m = is_array($x) ? $keys->match($k) : null;
                $text = $m !== null ? self::nested($x, $keys, 0) : '';
                if ($text !== '' && mb_strlen($text) <= self::MAX_VALUE && InlineKeys::fits($m['check'], $text, $scalars, $m['exact'])) {
                    $parts[] = $k . ': ' . $text;
                    $wanted = true;
                }
                continue;
            }
            $x = $scalars[$k];
            if (InlineKeys::isCurrency($k)) {
                $parts[] = $k . ': ' . $x;   // a companion, before any field match (priceCurrency)
            } elseif (($m = $keys->match($k)) !== null) {
                if (InlineKeys::fits($m['check'], $x, $scalars, $m['exact'])) {
                    $parts[] = $k . ': ' . $x;
                    $wanted = true;
                }
            } elseif ($keys->isIdentity($k)) {
                $parts[] = $identity[] = $k . ': ' . $x;
            } elseif (InlineKeys::isLink($k) && InlineKeys::isAbsoluteUrl($x)) {
                $parts[] = $k . ': ' . $x;
            }
        }
        if ($wanted) {
            $line = implode(' | ', $identity === [] ? array_merge($inherited, $parts) : $parts);
            $out[mb_strlen($line) > self::MAX_LINE ? mb_substr($line, 0, self::MAX_LINE) : $line] = true;
        }
        foreach ($v as $x) {
            if (is_array($x)) {
                self::walk($x, $keys, $out, $depth + 1, $identity !== [] ? $identity : $inherited);
            }
        }
    }

    /** The names, amounts and currencies a nested object or list holds, as one value ('' when none). */
    private static function nested(array $v, InlineKeys $keys, int $depth): string
    {
        if ($depth > 3) {
            return '';
        }
        $bits = [];
        foreach ($v as $k => $x) {
            if (is_array($x)) {
                if (!is_string($k) || InlineKeys::isNestedValue($k)) {
                    $bits[] = self::nested($x, $keys, $depth + 1);
                }
            } elseif (is_string($k) && (is_string($x) || is_int($x) || is_float($x)) && trim((string) $x) !== ''
                && ($keys->isIdentity($k) || InlineKeys::isNestedValue($k) || InlineKeys::isCurrency($k))) {
                $bits[] = self::flat((string) $x);
            }
        }
        $bits = array_values(array_filter($bits, static fn(string $b): bool => $b !== ''));
        return implode(array_is_list($v) ? '; ' : ' ', $bits);
    }

    private static function flat(string $x): string
    {
        return preg_replace('/\s+/u', ' ', trim($x)) ?? trim($x);
    }
}
