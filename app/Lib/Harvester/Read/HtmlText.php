<?php
namespace App\Lib\Harvester\Read;

/**
 * Page HTML as compact text for the reading LLM that, unlike a markdown view, keeps what the page
 * only hides: text of hidden elements, tel:/mailto: targets, contact data attributes, the pages
 * it embeds under a title (an event's own website in an iframe), and the
 * contact data of its inline scripts (InlineData, before the text, capped). Scripts, styles, svg,
 * noscript and comments are dropped otherwise. The inline data kept is what the schema wants
 * (InlineData).
 */
final class HtmlText
{
    public const DEFAULT_MAX_CHARS = 400000;
    private const LABEL_CAP = 120;

    /** Most characters of inline script data put before the text, and its most share of $maxChars. */
    public const DATA_MAX_CHARS = 8000;
    private const DATA_MAX_SHARE = 0.25;

    /**
     * @param ?int $dataMaxChars most characters of the inline data block (default DATA_MAX_CHARS);
     *        a reader passes less than its chunk size so the block is read with the first chunk
     * @param array $schema the fields the page is read for (InlineData)
     */
    public static function from(string $html, string $baseUrl = '', int $maxChars = self::DEFAULT_MAX_CHARS, ?int $dataMaxChars = null, array $schema = []): string
    {
        // Data the page holds only in its inline scripts (InlineData) comes first: a long page is
        // read in chunks, and a record read may stop after the first one.
        $data = self::data($html, min($dataMaxChars ?? self::DATA_MAX_CHARS, (int) floor($maxChars * self::DATA_MAX_SHARE)), $schema);
        $text = self::visible($html, $baseUrl, $data === '' ? $maxChars : max(0, $maxChars - mb_strlen($data) - 2));
        return $data === '' ? $text : rtrim($data . "\n\n" . $text);
    }

    /** The inline data block the schema wants, cut to at most $max characters at a line end. */
    public static function data(string $html, int $max = self::DATA_MAX_CHARS, array $schema = []): string
    {
        $data = InlineData::text($html, $schema);
        if ($max <= 0) {
            return '';
        }
        if (mb_strlen($data) <= $max) {
            return $data;
        }
        $cut = mb_substr($data, 0, $max);
        $nl = mb_strrpos($cut, "\n");
        return $nl !== false && $nl > 0 ? mb_substr($cut, 0, $nl) : $cut;
    }

    private static function visible(string $html, string $baseUrl, int $maxChars): string
    {
        $html = preg_replace('#<!--.*?-->#s', ' ', $html) ?? $html;
        $html = preg_replace('#<(script|style|svg|noscript)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $html = self::dataAttributes($html);
        $html = self::links($html, $baseUrl);
        $html = self::embeds($html, $baseUrl);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return mb_strlen($text) > $maxChars ? rtrim(mb_substr($text, 0, $maxChars)) : $text;
    }

    /** The data-* attribute words (app/Config/field_synonyms.json data_attributes) as a regex alternation. */
    private static function dataWords(): string
    {
        static $alt = null;
        return $alt ??= implode('|', array_map(static fn(string $w): string => preg_quote($w, '#'), InlineKeys::dataAttributeWords() ?: ['phone']));
    }

    /** data-phone="…", data-email="…" and the like (the listed words) become text after their element's opening tag. */
    private static function dataAttributes(string $html): string
    {
        return (string) preg_replace_callback(
            '#<([a-z][a-z0-9]*)\b([^>]*)>#i',
            static function (array $m): string {
                if (!preg_match_all('#\bdata-[a-z0-9_-]*(?:' . self::dataWords() . ')[a-z0-9_-]*\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $m[2], $a, PREG_SET_ORDER)) {
                    return $m[0];
                }
                $vals = [];
                foreach ($a as $x) {
                    $v = trim($x[1] !== '' ? $x[1] : ($x[2] ?? ''));
                    if ($v !== '') {
                        $vals[] = $v;
                    }
                }
                return $m[0] . ($vals ? ' ' . implode(' ', $vals) . ' ' : '');
            },
            $html,
        ) ?? $html;
    }

    /** <a href>label</a> becomes "label [target]" for tel:, mailto: and http(s) targets (relative ones resolved). */
    private static function links(string $html, string $baseUrl): string
    {
        return (string) preg_replace_callback(
            '#<a\b[^>]*\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')[^>]*>(.*?)</a>#is',
            static function (array $m) use ($baseUrl): string {
                $href = trim(html_entity_decode($m[1] !== '' ? $m[1] : $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $label = mb_substr(trim(strip_tags($m[3])), 0, self::LABEL_CAP);
                $target = self::target($href, $baseUrl);
                if ($target === '') {
                    return $label;
                }
                return $label !== '' ? "$label [$target]" : "[$target]";
            },
            $html,
        ) ?? $html;
    }

    /**
     * <iframe title="…" src="…"> becomes "title [target]": a page that shows another page inside
     * itself (an event listing embedding the event's own website) says what it embeds only there.
     * An embed with no title says nothing of itself (an ad slot, a tracker) and stays out.
     */
    private static function embeds(string $html, string $baseUrl): string
    {
        return (string) preg_replace_callback(
            '#<iframe\b([^>]*)>(?:.*?</iframe>)?#is',
            static function (array $m) use ($baseUrl): string {
                $attr = static fn(string $name): string => preg_match('#\b' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $m[1], $a) === 1
                    ? trim(html_entity_decode(($a[1] ?? '') !== '' ? $a[1] : ($a[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
                $title = mb_substr($attr('title'), 0, self::LABEL_CAP);
                $target = self::target($attr('src'), $baseUrl);
                return $title !== '' && preg_match('#^https?://#i', $target) === 1 ? " $title [$target] " : ' ';
            },
            $html,
        ) ?? $html;
    }

    private static function target(string $href, string $baseUrl): string
    {
        if ($href === '' || $href[0] === '#' || stripos($href, 'javascript:') === 0) {
            return '';
        }
        if (preg_match('#^(tel:|mailto:|https?://)#i', $href)) {
            return $href;
        }
        if (str_starts_with($href, '//')) {
            return ((string) (parse_url($baseUrl, PHP_URL_SCHEME) ?: 'https')) . ':' . $href;
        }
        $p = parse_url($baseUrl);
        if (!is_array($p) || empty($p['host']) || preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            return '';
        }
        $root = ($p['scheme'] ?? 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        return $root . (str_starts_with($href, '/') ? '' : '/') . $href;
    }
}
