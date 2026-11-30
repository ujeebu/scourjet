<?php
namespace Taphra;

/**
 * Allowlist HTML sanitiser for user-supplied rich text (editor output,
 * comments, Markdown rendered to HTML).
 *
 *   $clean = HtmlSanitizer::clean($_POST['body']);
 *   $this->body = new SafeString($clean);
 *
 * The input is parsed with DOMDocument and written out again from scratch:
 * only the allowed elements and attributes are kept, all text and attribute
 * values are re-escaped, and the output is always well formed.
 *
 * - Elements on the allowlist are kept with their allowed attributes.
 * - script, style, iframe, object, embed, svg, math, template, form
 *   controls and similar elements are removed with their content.
 * - Any other element is unwrapped: its text and allowed children stay.
 * - Comments and processing instructions are removed.
 * - href/src values must be relative or use http, https or mailto (src:
 *   http/https only); anything else (javascript:, data:, vbscript:, ...)
 *   drops the attribute.
 * - Links with target are given rel="noopener noreferrer".
 *
 * Pass your own allowlist as [tag => [attribute, ...]] to narrow or widen
 * it. Never allow `style` or `on*` attributes for untrusted input.
 *
 * Needs ext-dom (bundled with most PHP builds).
 */
final class HtmlSanitizer
{
    /** @var array<string, list<string>> Default allowlist: tag => attributes. */
    public const DEFAULT_ALLOWED = [
        'a'          => ['href', 'title', 'target', 'rel'],
        'abbr'       => ['title'],
        'b'          => [],
        'blockquote' => ['cite'],
        'br'         => [],
        'code'       => [],
        'del'        => [],
        'div'        => [],
        'em'         => [],
        'h1'         => [], 'h2' => [], 'h3' => [], 'h4' => [], 'h5' => [], 'h6' => [],
        'hr'         => [],
        'i'          => [],
        'img'        => ['src', 'alt', 'title', 'width', 'height'],
        'ins'        => [],
        'li'         => [],
        'mark'       => [],
        'ol'         => ['start'],
        'p'          => [],
        'pre'        => [],
        's'          => [],
        'small'      => [],
        'span'       => [],
        'strong'     => [],
        'sub'        => [],
        'sup'        => [],
        'table'      => [],
        'tbody'      => [],
        'td'         => ['colspan', 'rowspan'],
        'tfoot'      => [],
        'th'         => ['colspan', 'rowspan', 'scope'],
        'thead'      => [],
        'tr'         => [],
        'u'          => [],
        'ul'         => [],
    ];

    /** Elements removed together with everything inside them. */
    private const DROP_WITH_CONTENT = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
        'svg', 'math', 'template', 'noscript', 'noembed', 'noframes', 'xmp', 'plaintext',
        'textarea', 'select', 'option', 'button', 'input', 'form', 'head', 'title',
        'meta', 'link', 'base', 'audio', 'video', 'source', 'track', 'canvas', 'param',
    ];

    private const VOID = ['br', 'hr', 'img', 'wbr'];

    /** URL-bearing attributes and the schemes each accepts. */
    private const URL_SCHEMES = [
        'href' => ['http', 'https', 'mailto'],
        'src'  => ['http', 'https'],
        'cite' => ['http', 'https'],
    ];

    private const MAX_DEPTH = 100;

    /**
     * Return a safe HTML fragment built from $html.
     *
     * @param string                          $html    Untrusted HTML fragment.
     * @param array<string, list<string>>|null $allowed tag => allowed attributes; null for DEFAULT_ALLOWED.
     */
    public static function clean(string $html, ?array $allowed = null): string
    {
        if (!class_exists(\DOMDocument::class)) {
            throw new \RuntimeException('HtmlSanitizer needs the PHP dom extension (ext-dom).');
        }
        if (trim($html) === '') {
            return '';
        }

        $allowed = array_change_key_case($allowed ?? self::DEFAULT_ALLOWED, CASE_LOWER);
        foreach ($allowed as $tag => $attrs) {
            $allowed[$tag] = array_values(array_filter(
                array_map('strtolower', $attrs),
                static fn ($a) => $a !== 'style' && strncmp($a, 'on', 2) !== 0
            ));
        }

        $doc      = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML(
                '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head>'
                . '<body><div id="taphra-sanitizer-root">' . $html . '</div></body></html>',
                LIBXML_NONET | LIBXML_COMPACT
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $root = null;
        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body !== null) {
            foreach ($body->childNodes as $child) {
                if ($child instanceof \DOMElement && $child->getAttribute('id') === 'taphra-sanitizer-root') {
                    $root = $child;
                    break;
                }
            }
        }
        if ($root === null) {
            return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return self::children($root, $allowed, 0);
    }

    /**
     * Sanitise every child of $node in order and join the results.
     *
     * @param array<string, list<string>> $allowed tag => allowed attributes.
     */
    private static function children(\DOMNode $node, array $allowed, int $depth): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::node($child, $allowed, $depth + 1);
        }
        return $out;
    }

    /**
     * Write one node out again: text is escaped, an allowed element keeps only
     * its allowed attributes (URLs checked, rel="noopener noreferrer" added to
     * links with a target), other elements are unwrapped or, for the
     * DROP_WITH_CONTENT list, removed. Deeper than MAX_DEPTH, only the text remains.
     *
     * @param array<string, list<string>> $allowed tag => allowed attributes.
     */
    private static function node(\DOMNode $node, array $allowed, int $depth): string
    {
        if ($node instanceof \DOMText) {
            // DOMCdataSection extends DOMText; both are plain text here.
            return self::escape($node->nodeValue ?? '');
        }
        if (!$node instanceof \DOMElement) {
            return ''; // comments, processing instructions, ...
        }

        $tag = strtolower($node->nodeName);
        if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
            return '';
        }
        if ($depth > self::MAX_DEPTH) {
            return self::escape($node->textContent ?? '');
        }
        if (!isset($allowed[$tag])) {
            return self::children($node, $allowed, $depth);
        }

        $out = '<' . $tag;
        $hasTarget = false;
        foreach ($allowed[$tag] as $name) {
            if (!$node->hasAttribute($name)) {
                continue;
            }
            $value = $node->getAttribute($name);
            if (isset(self::URL_SCHEMES[$name])) {
                $value = self::safeUrl($value, self::URL_SCHEMES[$name]);
                if ($value === null) {
                    continue;
                }
            }
            if ($name === 'target') {
                $hasTarget = true;
            }
            if ($name === 'rel' && $tag === 'a') {
                continue; // set below
            }
            $out .= ' ' . $name . '="' . self::escape($value) . '"';
        }
        if ($tag === 'a') {
            $rel = $hasTarget ? 'noopener noreferrer' : '';
            if (in_array('rel', $allowed[$tag], true) && $node->hasAttribute('rel')) {
                $given = preg_replace('/[^a-z0-9 _-]/i', '', $node->getAttribute('rel')) ?? '';
                $rel   = trim($given . ' ' . $rel);
            }
            if ($rel !== '') {
                $out .= ' rel="' . self::escape($rel) . '"';
            }
        }

        if (in_array($tag, self::VOID, true)) {
            return $out . '>';
        }
        return $out . '>' . self::children($node, $allowed, $depth) . '</' . $tag . '>';
    }

    /**
     * The URL if it is relative or uses one of $schemes, else null. Control
     * characters and whitespace are removed first, as browsers ignore them
     * inside a scheme (java&#x09;script:).
     */
    private static function safeUrl(string $url, array $schemes): ?string
    {
        $url   = trim($url, " \t\n\r\0\x0B\x0C");
        $check = preg_replace('/[\x00-\x20\x7F]+/', '', $url) ?? '';
        if ($check === '') {
            return null;
        }
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $check, $m)) {
            return in_array(strtolower($m[1]), $schemes, true) ? $url : null;
        }
        // No scheme: a relative URL, a fragment or //host. A colon before the
        // first / ? or # would make some parsers see a scheme: refuse it.
        $firstSep = strcspn($check, '/?#');
        if (strpos(substr($check, 0, $firstSep), ':') !== false) {
            return null;
        }
        return $url;
    }

    /** Escape text or an attribute value for HTML5 output (quotes included, invalid UTF-8 replaced). */
    private static function escape(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
