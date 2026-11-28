<?php
namespace App\Test\Eval\Audit;

/**
 * Where a value stands in the saved text of the page it was read from, and the stretch of text
 * around it a person (or the pre-check) reads to judge the value.
 *
 * The page is read as text: scripts and styles out, tags out, entities decoded, white space
 * collapsed (markdown stays as it is). A value is looked for by its type:
 * - a phone: a number written on the page whose digits hold the last MATCH_DIGITS digits of the
 *   value's (any spacing or punctuation, a country code or trunk added or dropped);
 * - an email: the address, case aside; a site: its host without www;
 * - anything else: the value as written, case aside, else its words in order with only spaces
 *   or punctuation between them.
 * When the value is not there, the snippet is taken around the entity's name instead, and says
 * so: `anchor` is `value`, `markup` (the value is only in the page's markup, a tel: link or a
 * script's data: the visible text around it, the markup excerpt between), `entity` (the name as
 * written, or its words in order), `entity_part` (two of the name's words side by side),
 * `entity_word`
 * (only the name's longest word, which may stand for another entry) or `none` (the page's
 * opening, when neither is there).
 */
final class PageSnippet
{
    /** Characters kept on each side of the anchor. */
    public const RADIUS = 300;
    private const MATCH_DIGITS = 8;

    /** The page as plain text. */
    public static function text(string $body): string
    {
        $t = $body;
        if (preg_match('/<[a-z!\/][^>]*>/i', $t) === 1) {
            $t = preg_replace('#<(script|style|noscript|svg)\b[^>]*>.*?</\1>#is', ' ', $t) ?? $t;
            $t = preg_replace('#<br\s*/?>|</(p|div|li|tr|h[1-6]|td|th|section|article)>#i', "\n", $t) ?? $t;
            $t = preg_replace('/<[^>]*>/', ' ', $t) ?? $t;
            $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $t = mb_scrub($t, 'UTF-8');
        $t = preg_replace('/[ \t\x{00A0}]+/u', ' ', $t) ?? $t;
        $t = preg_replace('/\s*\n\s*/u', "\n", $t) ?? $t;
        return trim($t);
    }

    /**
     * Where $value stands in $text, in characters, or null.
     *
     * @return ?array{0: int, 1: int} [offset, length]
     */
    public static function find(string $text, string $value, string $type): ?array
    {
        $value = trim($value);
        if ($value === '' || $text === '') { return null; }
        if ($type === 'phone') { return self::findPhone($text, $value); }
        if ($type === 'url') {
            $host = strtolower((string) (parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) === 1 ? $value : 'http://' . $value, PHP_URL_HOST) ?: ''));
            $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
            return $host === '' ? null : self::findPlain($text, $host);
        }
        return self::findPlain($text, $value) ?? ($type === 'email' ? null : self::findWords($text, $value));
    }

    /**
     * The snippet of $body for $value, anchored on the value, else on the entity's name, else on
     * the page's opening.
     *
     * @return array{text: string, anchor: string, highlight: ?array{0: int, 1: int}, page_chars: int}
     */
    public static function around(string $body, string $value, string $type, string $entity): array
    {
        $text = self::text($body);
        $anchor = 'value';
        $at = self::find($text, $value, $type);
        if ($at === null && ($m = self::inMarkup($body, $value, $type)) !== null) { return $m; }
        if ($at === null && trim($entity) !== '') {
            $anchor = 'entity';
            $at = self::find($text, $entity, 'string');
            if ($at === null) {
                $anchor = 'entity_part';
                $at = self::findPair($text, $entity);
            }
            if ($at === null) {
                $anchor = 'entity_word';
                $at = self::findLongestWord($text, $entity);
            }
        }
        if ($at === null) {
            $anchor = 'none';
            $at = [0, 0];
        }
        $len = mb_strlen($text);
        $start = max(0, $at[0] - self::RADIUS);
        $end = min($len, $at[0] + $at[1] + self::RADIUS);
        // Whole words at both ends.
        if ($start > 0) {
            $sp = mb_strpos($text, ' ', $start);
            if ($sp !== false && $sp < $at[0]) { $start = $sp + 1; }
        }
        if ($end < $len) {
            $sp = mb_strrpos(mb_substr($text, 0, $end), ' ');
            if ($sp !== false && $sp > $at[0] + $at[1]) { $end = $sp; }
        }
        $pre = $start > 0 ? '…' : '';
        $snippet = $pre . mb_substr($text, $start, $end - $start) . ($end < $len ? '…' : '');
        return [
            'text' => $snippet,
            'anchor' => $anchor,
            'highlight' => $anchor === 'none' ? null : [$at[0] - $start + mb_strlen($pre), $at[1]],
            'page_chars' => $len,
        ];
    }

    /**
     * A value the page holds only in its markup (a tel: or mailto: link, a link target, data in
     * a script): the visible text before and after it, with the markup around the value between
     * them on a line of its own, marked `[markup]`.
     *
     * @return ?array{text: string, anchor: string, highlight: array{0: int, 1: int}, page_chars: int}
     */
    private static function inMarkup(string $body, string $value, string $type): ?array
    {
        if (preg_match('/<[a-z!\/][^>]*>/i', $body) !== 1) { return null; }
        $markup = mb_scrub(html_entity_decode(rawurldecode($body), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
        $at = self::find($markup, $value, $type);
        if ($at === null) { return null; }
        $before = self::text(mb_substr($markup, max(0, $at[0] - 6 * self::RADIUS), min($at[0], 6 * self::RADIUS)));
        $after = self::text(mb_substr($markup, $at[0] + $at[1], 6 * self::RADIUS));
        $before = mb_substr($before, -self::RADIUS);
        $after = mb_substr($after, 0, self::RADIUS);
        $from = max(0, $at[0] - 80);
        $excerpt = preg_replace('/\s+/u', ' ', mb_substr($markup, $from, $at[0] - $from)) ?? '';
        $lead = ($before !== '' ? "…$before\n" : '') . '[markup] …' . $excerpt;
        $tail = preg_replace('/\s+/u', ' ', mb_substr($markup, $at[0] + $at[1], 80)) ?? '';
        return [
            'text' => $lead . mb_substr($markup, $at[0], $at[1]) . $tail . "…\n" . ($after !== '' ? "{$after}…" : ''),
            'anchor' => 'markup',
            'highlight' => [mb_strlen($lead), $at[1]],
            'page_chars' => mb_strlen(self::text($body)),
        ];
    }

    /** @return ?array{0: int, 1: int} */
    private static function findPhone(string $text, string $value): ?array
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (strlen($digits) < 6) { return null; }
        $tail = substr($digits, -self::MATCH_DIGITS);
        if (preg_match_all('/(?:\+|00)?\d[\d \.\-()\/\x{00A0}]{4,}\d/u', $text, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[0] as [$run, $byte]) {
                if (str_contains(preg_replace('/\D+/', '', $run) ?? '', $tail)) {
                    return [mb_strlen(substr($text, 0, $byte)), mb_strlen($run)];
                }
            }
        }
        return null;
    }

    /** @return ?array{0: int, 1: int} */
    private static function findPlain(string $text, string $needle): ?array
    {
        $at = mb_stripos($text, $needle);
        return $at === false ? null : [$at, mb_strlen($needle)];
    }

    /** @return ?array{0: int, 1: int} the value's words in order, only spaces or punctuation between */
    private static function findWords(string $text, string $value): ?array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) { return null; }
        $re = '/(?<![\p{L}\p{N}])' . implode('[^\p{L}\p{N}]+', array_map(static fn(string $w): string => preg_quote($w, '/'), $words)) . '(?![\p{L}\p{N}])/iu';
        if (preg_match($re, $text, $m, PREG_OFFSET_CAPTURE) !== 1) { return null; }
        return [mb_strlen(substr($text, 0, $m[0][1])), mb_strlen($m[0][0])];
    }

    /** @return ?array{0: int, 1: int} two words side by side in the name (3 letters or more each), side by side on the page */
    private static function findPair(string $text, string $name): ?array
    {
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [], static fn(string $w): bool => mb_strlen($w) >= 3));
        for ($i = 0; $i + 1 < count($words); $i++) {
            if (($at = self::findWords($text, $words[$i] . ' ' . $words[$i + 1])) !== null) { return $at; }
        }
        return null;
    }

    /** @return ?array{0: int, 1: int} the name's longest word of 5 letters or more, as a whole word */
    private static function findLongestWord(string $text, string $name): ?array
    {
        $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [], static fn(string $w): bool => mb_strlen($w) >= 5);
        usort($words, static fn(string $a, string $b): int => [mb_strlen($b), $a] <=> [mb_strlen($a), $b]);
        foreach ($words as $w) {
            if (($at = self::findWords($text, $w)) !== null) { return $at; }
        }
        return null;
    }
}
