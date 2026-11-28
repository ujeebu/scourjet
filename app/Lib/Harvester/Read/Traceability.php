<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Harvester\Language\TextUnits;

use App\Lib\Harvester\Entity\{IdentityTokens, LocationRelevance};

/**
 * Whether a value read from a page can be found in that page's text: tags stripped (a number
 * split over several tags reads whole), entities decoded, every script's digits read as ASCII
 * digits (Arabic-Indic ones too), the values of its attributes added (a tel:, mailto: or link
 * target, a title, an alt), and emails behind Cloudflare's protection decoded:
 * - a phone: the last MATCH_DIGITS digits of one of its numbers are among the digits of a number
 *   written on the page (any spacing or punctuation; a country code or trunk added or dropped
 *   does not matter);
 * - an email: the address, case aside; a site: its host without www;
 * - the identity (a name), by its words of 3 letters or more that are no title (Dr, Mme...):
 *   traced when they stand on the page as written, in that order, or when two of them that
 *   stand side by side in the name stand side by side on the page (either order, at most one
 *   word between), neither
 *   repeated all over it (PAGE_GENERIC times or more: a listing's own words): "Cabinet
 *   Dentaire Dr Amina Benali" on a page that says "Dr. Amina Benali", never words taken from
 *   two other entries.
 * Other fields are not checked. A value that is not traceable is flagged FLAG where it is kept
 * (field sources): it counts toward no coverage and forms no entity key.
 */
final class Traceability
{
    /** The flag an untraceable value carries in its field sources. */
    public const FLAG = 'unverified';

    private const MATCH_DIGITS = 8;
    /** A word on the page this many times or more is the page's own, not one entity's. */
    private const PAGE_GENERIC = 5;
    /** Visible text below this many characters: a stub (a consent wall, an error, an empty shell). */
    private const STUB_CHARS = 600;
    /** A short page that names a barrier (a captcha, a log-in wall) is a stub too. */
    private const BARRIER_PAGE_CHARS = 2000;
    /** A page shorter than this whose text is all about cookie consent but CONSENT_REST_CHARS is a consent wall. */
    private const CONSENT_PAGE_CHARS = 1200;
    private const CONSENT_REST_CHARS = 200;

    /**
     * The readable text a page is checked against is cut to this many bytes: its visible text
     * and attribute values first, then its scripts' text (a video or shop page holds megabytes
     * of script data; a value is looked for in what comes first).
     */
    public const MAX_TEXT_BYTES = 2_000_000;

    /** page hash => [haystack, digit runs, word counts, name-word sequence], kept by the memory it takes (PageMemo) */
    private static ?PageMemo $prepared = null;

    /**
     * The fields whose values the page does not show, or null when there is no page text to
     * check against.
     *
     * @param array<string,mixed> $values field => value read from the page
     * @param array<string,string> $types field => type
     * @return ?list<string>
     */
    public static function untraced(array $values, array $types, ?string $identityField, ?string $page): ?array
    {
        if ($page === null || trim($page) === '') { return null; }
        [$hay, $runs, $words, $sequence, $joined] = self::prepare($page);
        $out = [];
        foreach ($values as $field => $value) {
            if (!is_scalar($value) || trim((string) $value) === '') { continue; }
            $v = trim((string) $value);
            $type = $types[$field] ?? 'string';
            $ok = match (true) {
                $type === 'phone' => self::phoneOn($v, $runs),
                $type === 'email' => str_contains($hay, mb_strtolower($v)),
                $type === 'url' => self::hostOn($v, $hay),
                (string) $field === $identityField => self::nameOn($v, $words, $sequence, $joined),
                default => true,
            };
            if (!$ok) { $out[] = (string) $field; }
        }
        return $out;
    }

    /** True for a page that holds next to nothing to read (a consent wall, a log-in or captcha wall, an empty shell). */
    public static function isStub(string $page): bool
    {
        $text = self::visibleText($page);
        if (mb_strlen($text) < self::STUB_CHARS) { return true; }
        if (mb_strlen($text) < self::BARRIER_PAGE_CHARS) {
            $folded = ' ' . IdentityTokens::fold($text) . ' ';
            foreach (self::barriers() as $b) {
                if (str_contains($folded, ' ' . $b . ' ')) { return true; }
            }
            // A consent wall: a short page that asks to accept cookies and shows nothing else to read.
            if (mb_strlen($text) < self::CONSENT_PAGE_CHARS) {
                // Its sentences that ask for consent aside, next to nothing is left to read.
                $rest = '';
                foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [] as $sentence) {
                    $f = ' ' . IdentityTokens::fold($sentence) . ' ';
                    $consent = false;
                    foreach (self::consentWords() as $w) { if (str_contains($f, ' ' . $w . ' ')) { $consent = true; break; } }
                    if (!$consent) { $rest .= $sentence . ' '; }
                }
                if (mb_strlen(trim($rest)) < self::CONSENT_REST_CHARS) { return true; }
            }
        }
        return false;
    }

    private static function phoneOn(string $value, array $runs): bool
    {
        foreach (LocationRelevance::numbersIn($value) as $number) {
            $d = preg_replace('/\D+/', '', $number) ?? '';
            if (strlen($d) < 6) { continue; }
            $tail = substr($d, -self::MATCH_DIGITS);
            foreach ($runs as $run) {
                if (str_contains($run, $tail)) { return true; }
            }
        }
        return false;
    }

    private static function hostOn(string $value, string $hay): bool
    {
        $host = strtolower((string) (parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) === 1 ? $value : 'http://' . $value, PHP_URL_HOST) ?: ''));
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        return $host === '' || str_contains($hay, $host);
    }

    /**
     * @param array<string,int> $words the page's words with how often each is there
     * @param string $sequence the page's words of 3 letters or more, titles aside, in order, space-delimited
     */
    private static function nameOn(string $value, array $words, string $sequence, string $joined = ''): bool
    {
        $seq = self::nameWords($value);
        if ($seq === []) { return true; }
        // As written (titles and short words aside).
        if (str_contains($sequence, ' ' . implode(' ', $seq) . ' ')) { return true; }
        // A name written with no spaces (田中歯科) stands in the page's text however its words were cut: its folded text, spaces aside.
        if ($joined !== '' && TextUnits::hasNoSpaceScript($value) && str_contains($joined, implode('', IdentityTokens::sequence($value)))) { return true; }
        if (count($seq) === 1) { return false; }
        // Or two of its words side by side on the page (either order), neither repeated all over
        // the page (a listing's own words): "Cabinet Dentaire Dr Amina Benali" on a page saying
        // "Dr. Amina Benali", never words taken from two other entries.
        for ($i = 0; $i + 1 < count($seq); $i++) {
            [$x, $y] = [$seq[$i], $seq[$i + 1]];
            if ($x === $y || ($words[$x] ?? 0) >= self::PAGE_GENERIC || ($words[$y] ?? 0) >= self::PAGE_GENERIC) { continue; }
            // Side by side, or with one word between (a badge or a tag between a card's title and subtitle).
            if (preg_match('/ (?:' . preg_quote($x, '/') . '(?: \S+)? ' . preg_quote($y, '/') . '|' . preg_quote($y, '/') . '(?: \S+)? ' . preg_quote($x, '/') . ') /u', $sequence) === 1) { return true; }
        }
        return false;
    }

    /** @return list<string> a text's words long enough to be a name's evidence (3 letters, 2 in a script with no spaces) that are no title, in order */
    private static function nameWords(string $text): array
    {
        static $titles = null;
        $titles ??= array_fill_keys(array_map(static fn(string $h): string => IdentityTokens::fold($h), IdentityTokens::honorifics()), true);
        return array_values(array_filter(IdentityTokens::sequence($text), static fn(string $t): bool => TextUnits::isEvidence($t) && !isset($titles[$t])));
    }

    /** The memory the prepared pages take (at most PageMemo::BUDGET_BYTES). */
    public static function keptBytes(): int
    {
        return self::$prepared?->bytes() ?? 0;
    }

    /** Forget the prepared pages (a page step is over). */
    public static function forget(): void
    {
        self::$prepared?->clear();
    }

    /** @return array{0: string, 1: list<string>, 2: array<string,int>, 3: string} */
    private static function prepare(string $page): array
    {
        $cap = PageInProgress::textCap(self::MAX_TEXT_BYTES);
        self::$prepared ??= new PageMemo();
        return self::$prepared->get(md5($page) . ':' . $cap, static function () use ($page, $cap): array {
            $text = self::readable($page, $cap);
            preg_match_all('/(?:\+|00)?\d[\d\s.\-()\/\x{00A0}]{4,}\d/u', $text, $m);
            $runs = [];
            foreach ($m[0] as $s) {
                $d = preg_replace('/\D+/', '', $s) ?? '';
                if (strlen($d) >= 6) { $runs[$d] = true; }
            }
            unset($m);
            [$words, $sequence] = self::words($text);
            // The folded text with no space, where a name written with no spaces is looked for (only on pages that write such a script).
            $joined = TextUnits::hasNoSpaceScript($text) ? str_replace(' ', '', IdentityTokens::fold($text)) : '';
            return [mb_strtolower($text), array_map('strval', array_keys($runs)), $words, $sequence, $joined];
        });
    }

    /**
     * The text's words with how often each is there, and its name words (3 letters or more, no
     * title) in order, space-delimited: read off the folded text one word at a time, so no list
     * of every word on the page is built.
     *
     * @return array{0: array<string,int>, 1: string}
     */
    private static function words(string $text): array
    {
        static $titles = null;
        $titles ??= array_fill_keys(array_map(static fn(string $h): string => IdentityTokens::fold($h), IdentityTokens::honorifics()), true);
        $words = [];
        $sequence = ' ';
        $leading = true;   // leading titles are dropped, as IdentityTokens::sequence drops them
        for ($tok = strtok(IdentityTokens::fold($text), ' '); $tok !== false; $tok = strtok(' ')) {
            // A run written with no spaces (Japanese, Chinese, Thai) is cut into its words (Language\TextUnits).
            foreach (TextUnits::hasNoSpaceScript($tok) ? TextUnits::split([$tok]) : [$tok] as $t) {
                if ($leading && isset($titles[$t])) { continue; }
                $leading = false;
                $words[$t] = ($words[$t] ?? 0) + 1;
                if (!isset($titles[$t]) && TextUnits::isEvidence($t)) { $sequence .= $t . ' '; }
            }
        }
        return [$words, $sequence === ' ' ? '  ' : $sequence];
    }

    /**
     * The page as text to look values up in: its visible text (tags out, entities decoded) and
     * its attributes' values (url-decoded: tel:%2B212...), Cloudflare-protected emails decoded,
     * then the text of its scripts (JSON in a script may still carry a value: a profile's data),
     * every decimal digit as an ASCII digit; cut to $cap bytes. Scripts and styles are taken out
     * before any other pattern runs, and a script's text is kept only while it fits under $cap.
     * Read in the light mode (PageInProgress), the scripts are left out.
     */
    private static function readable(string $page, int $cap): string
    {
        $scripts = '';
        $light = PageInProgress::light();
        $visible = self::withoutScripts($page, static function (string $tag, int $from, int $length) use (&$scripts, $cap, $light, $page): void {
            if (!$light && $tag === 'script' && strlen($scripts) < $cap) {
                $scripts .= "\n" . substr($page, $from, min($length, $cap - strlen($scripts)));
            }
        });
        $extra = [];
        if (preg_match_all('/data-cfemail\s*=\s*["\']([0-9a-fA-F]{4,})["\']/', $visible, $cf) > 0) {
            foreach ($cf[1] as $hex) { $extra[] = self::cloudflareEmail($hex); }
        }
        unset($cf);
        $attrBytes = 0;
        preg_replace_callback('/\s[\w:-]+\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/', static function (array $m) use (&$extra, &$attrBytes, $cap): string {
            if ($attrBytes < $cap) {
                $v = rawurldecode(($m[1] ?? '') . ($m[2] ?? '') . ($m[3] ?? ''));
                $attrBytes += strlen($v) + 1;
                $extra[] = $v;
            }
            return '';
        }, $visible);
        // An inline tag inside a word or a number joins it (Ben<b>ali</b>); any other tag separates.
        $visible = preg_replace('#</?(?:b|i|u|em|strong|span|small|sup|sub|mark|font|abbr|bdi|bdo)\b[^>]*>#i', '', $visible) ?? $visible;
        $visible = preg_replace('/<[^>]*>/', ' ', $visible) ?? $visible;
        $text = substr($visible . "\n" . implode("\n", $extra), 0, $cap);
        unset($visible, $extra);
        $text = html_entity_decode(mb_scrub($text, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($scripts !== '' && strlen($text) < $cap) {
            $text .= "\n" . html_entity_decode(mb_scrub(substr($scripts, 0, $cap - strlen($text)), 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        unset($scripts);
        return self::asciiDigits(mb_scrub($text, 'UTF-8'));
    }

    /** Every decimal digit of any script (Arabic-Indic, Devanagari...) as its ASCII digit. */
    private static function asciiDigits(string $text): string
    {
        return preg_replace_callback('/[^\x00-\x7F]/u', static function (array $m): string {
            $cp = mb_ord($m[0], 'UTF-8');
            $d = class_exists(\IntlChar::class) && $cp !== false ? \IntlChar::charDigitValue($cp) : -1;
            return $d >= 0 && $d <= 9 && \IntlChar::isdigit($cp) ? (string) $d : $m[0];
        }, $text) ?? $text;
    }

    /** An email behind Cloudflare's protection: its first byte is the key the others are XOR-ed with. */
    private static function cloudflareEmail(string $hex): string
    {
        $key = hexdec(substr($hex, 0, 2));
        $out = '';
        for ($i = 2; $i + 1 < strlen($hex); $i += 2) { $out .= chr(hexdec(substr($hex, $i, 2)) ^ $key); }
        return $out;
    }

    /**
     * The page with the content of its script, style and noscript elements taken out (each
     * leaves its opening tag and a space),
     * found by a linear scan: a lazy pattern over a multi-megabyte script would hit PCRE's limits
     * and fail. $each, when given, is told each element's tag and where its content stands.
     *
     * @param ?callable(string, int, int): void $each
     */
    private static function withoutScripts(string $page, ?callable $each = null): string
    {
        $out = '';
        $at = 0;
        while (preg_match('#<(script|style|noscript)\b[^>]*>#i', $page, $m, PREG_OFFSET_CAPTURE, $at) === 1) {
            $tag = strtolower($m[1][0]);
            $open = (int) $m[0][1];
            $from = $open + strlen($m[0][0]);
            $close = stripos($page, '</' . $tag . '>', $from);
            if ($close === false) { break; }   // never closed: kept as it is
            $out .= substr($page, $at, $from - $at) . ' ';   // its opening tag stays: its attributes are read
            if ($each !== null) { $each($tag, $from, $close - $from); }
            $at = $close + strlen($tag) + 3;
        }
        return $at === 0 ? $page : $out . substr($page, $at);
    }

    private static function visibleText(string $page): string
    {
        $t = self::withoutScripts($page);
        $t = html_entity_decode(strip_tags(str_replace('<', ' <', $t)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $t) ?? $t);
    }

    /** @return list<string> the consent words of app/Config/reveal_deny.json (a cookie banner's), folded */
    private static function consentWords(): array
    {
        static $list = null;
        if ($list === null) {
            $d = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/reveal_deny.json'), true);
            $words = [];
            foreach ((array) ($d['categories']['consent'] ?? []) as $lang) { foreach ((array) $lang as $w) { $words[] = IdentityTokens::fold((string) $w); } }
            $list = array_values(array_unique(array_filter($words)));
        }
        return $list;
    }

    /** @return list<string> the barrier phrases of app/Config/reveal_phrases.json, folded */
    private static function barriers(): array
    {
        static $list = null;
        if ($list === null) {
            $d = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/reveal_phrases.json'), true);
            $list = array_values(array_filter(array_map(static fn($p): string => IdentityTokens::fold((string) $p), (array) ($d['barriers'] ?? []))));
        }
        return $list;
    }
}
