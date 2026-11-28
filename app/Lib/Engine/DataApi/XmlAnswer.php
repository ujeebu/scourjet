<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

/**
 * An XML answer (an Atom feed: arXiv's) read as the same decoded array a JSON answer is, so a description's paths reach into it
 * the same way (ApiDescription::at): an element is its text when it has neither attributes nor children, else an array of its
 * attributes ("@term") and children; a child named twice or more is a list of them; a child of another namespace keeps the
 * prefix the document gives it ("arxiv:doi", "opensearch:totalResults"); text has its runs of white space made one space
 * (a feed's titles break across lines). No entity is expanded and nothing is fetched (no DTD, no network).
 */
final class XmlAnswer
{
    /** Largest answer read (an arXiv page of 2000 entries is about 6 MB). */
    public const MAX_BYTES = 16 << 20;

    /** @return ?array<string, mixed> the document's root element as an array; null when the body is no XML */
    public static function decode(string $body): ?array
    {
        if (trim($body) === '' || strlen($body) > self::MAX_BYTES || preg_match('/<!DOCTYPE/i', $body) === 1) { return null; }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $ok = $doc->loadXML($body, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$ok || $doc->documentElement === null) { return null; }
        $root = self::element($doc->documentElement);
        return is_array($root) ? $root : ['#text' => $root];
    }

    /** @return string|array<string, mixed> */
    private static function element(\DOMElement $e): string|array
    {
        $out = [];
        foreach ($e->attributes ?? [] as $a) {
            if ($a instanceof \DOMAttr) { $out['@' . $a->nodeName] = self::text($a->value); }
        }
        $children = [];
        $text = '';
        foreach ($e->childNodes as $n) {
            if ($n instanceof \DOMElement) {
                $children[$n->nodeName][] = self::element($n);
            } elseif ($n instanceof \DOMText) {
                $text .= $n->data;
            }
        }
        foreach ($children as $name => $list) { $out[(string) $name] = count($list) === 1 ? $list[0] : $list; }
        $text = self::text($text);
        if ($out === []) { return $text; }
        if ($text !== '') { $out['#text'] = $text; }
        return $out;
    }

    private static function text(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }
}
