<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Harvester\Entity\IdentityTokens;

/**
 * An entity's own record in a page's inline script data (InlineData::documents: JSON-LD, app
 * state, a framework's streamed page data), read without the LLM: an object whose name (a key
 * of the synonyms list's identity words: name, brandName, company...) is the entity's very name,
 * as the page writes it apart from case, accents and punctuation. A directory's product page
 * often carries the product's own site only there (a "Visit website" button the page renders
 * from it), next to records of other products it lists as alternatives, each under its own name.
 */
final class InlineRecord
{
    /**
     * The website the entity's own record gives: the absolute url under a key the synonyms list
     * names for a website (website, websiteUrl, homepage...: never a bare `url`, which is the
     * record's page on the directory). Null when no record has the entity's name, or when its
     * records give two different sites.
     */
    public static function website(string $html, string $name): ?string
    {
        $want = self::key($name);
        if ($want === '' || $html === '') {
            return null;
        }
        $keys = new InlineKeys([]);
        $found = [];
        foreach (InlineData::documents($html) as $doc) {
            self::walk($doc, $want, $keys, $found, 0);
        }
        return count($found) === 1 ? (string) reset($found) : null;
    }

    /** @param array<string,string> $found the websites of the entity's records: comparable form => the url as first written */
    private static function walk(mixed $v, string $want, InlineKeys $keys, array &$found, int $depth): void
    {
        if (!is_array($v) || $depth > 12) {
            return;
        }
        $named = false;
        $sites = [];
        foreach ($v as $k => $x) {
            if (!is_string($k) || !is_string($x) || trim($x) === '') {
                continue;
            }
            if ($keys->isIdentity($k) && self::key($x) === $want) {
                $named = true;
            } elseif (($m = $keys->match($k)) !== null && $m['check'] === 'url' && $m['exact'] && InlineKeys::isAbsoluteUrl($x)) {
                $sites[] = trim($x);
            }
        }
        if ($named) {
            foreach ($sites as $s) {
                // One site written two ways (https://www.x.test, https://x.test/) is one site: the first form is kept.
                $found[strtolower(rtrim((string) preg_replace('#^https?://(www\.)?#i', '', $s), '/'))] ??= $s;
            }
        }
        foreach ($v as $x) {
            if (is_array($x)) {
                self::walk($x, $want, $keys, $found, $depth + 1);
            }
        }
    }

    /** A name in one comparable form: its words, case, accents and punctuation aside ("Quill.test", "quill test"). */
    private static function key(string $name): string
    {
        return implode(' ', IdentityTokens::sequence($name));
    }
}
