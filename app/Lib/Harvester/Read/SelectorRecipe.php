<?php
namespace App\Lib\Harvester\Read;

use Symfony\Component\CssSelector\CssSelectorConverter;

/**
 * A page layout's recipe: one rule per field that reads the field's value from a detail page of
 * the layout with no LLM call, inside the entity's own block of the page.
 *
 *     {block: ?css, fingerprint, rules: {key: {selector, type: text|attr, attribute?, path}
 *                                       | {type: jsonld, path, node_type}}, empty: [keys]}
 *
 * - `block`: an anchored selector (a class, an id, an itemprop or a data-* attribute) of the
 *   element that holds every value the CSS rules read: the closest such ancestor of them that
 *   matches exactly one element on every training page, outside the page's nav, aside and footer.
 * - A CSS rule reads the matched element's text (`text`) or an attribute (`attr`: a link's href,
 *   a meta tag's content) and takes from it what the field's type is: a phone number's run of
 *   digits, an email address, a link, or the whole text (at most MAX_TEXT characters). `path` is
 *   the tag and class path from the block to the element on the training pages.
 * - A `jsonld` rule reads the values at a key path (`telephone`, `address.addressLocality`) of the
 *   page's JSON-LD entity nodes of one @type (never a node about the page or the site).
 * - `fingerprint`: the coarse page skeleton (the kinds of element the body is made of) every
 *   training page shared; `block_path`: the tag and class path from the body to the block, the
 *   same on every training page.
 *
 * Induction (induce), on pages that share one skeleton: for each field the reading LLM read, the
 * first rule (JSON-LD paths, shortest first; then CSS selectors anchored on the element or a
 * close ancestor, fewest levels then shortest; bare tags and positions only when nothing anchored
 * works) that matches exactly one element on every page where the LLM read a value, gives that
 * value, and gives nothing where it read none, matching nothing inside a nav, aside or footer. A
 * recipe is accepted only when every such field has a rule and an anchored block holds them; a
 * field the LLM read on none of the pages is kept as `empty`.
 *
 * Application (apply): the page must have the training skeleton and exactly one block, on the
 * training block's path. A field
 * whose rule matches nothing inside the block is empty (a match elsewhere on the page is never
 * taken); a rule that matches two elements there, an element on another path, or two entity
 * nodes, makes the page not one the recipe can read (null: the LLM reads it).
 *
 * Values agree by what they are (same): a phone by its last 8 digits, an email case aside, a link
 * by host and path, any other text after folding case, spacing and punctuation.
 */
final class SelectorRecipe
{
    /** Longest text a rule takes whole (a longer element is a block, not a value). */
    private const MAX_TEXT = 300;
    /** Longest text a phone number or an email is taken from. */
    private const MAX_CONTACT_TEXT = 80;
    /** Digits a phone number's match compares (Traceability's). */
    private const PHONE_DIGITS = 8;
    /** Ancestors looked at for a selector's context. */
    private const MAX_DEPTH = 4;
    /** Regions of a page that are never an entity's own. */
    private const OUTSIDE = ['nav', 'aside', 'footer'];
    /** Most selectors whose XPath is kept. */
    private const MAX_CACHED = 5000;
    /** @var array<string, ?string> css => xpath */
    private static array $xpath = [];

    /**
     * @param list<array{html: string, values: array<string, mixed>}> $pages the LLM's values per page (traced ones only)
     * @param array<string,string> $types key => field type, every key the pages were read for
     * @return ?array{block: ?string, fingerprint: string, rules: array<string, array<string,string>>, empty: list<string>}
     */
    public static function induce(array $pages, array $types): ?array
    {
        if ($pages === []) {
            return null;
        }
        $docs = array_map(static fn(array $p): array => self::parse($p['html']), $pages);
        $fingerprint = $docs[0]['skeleton'];
        foreach ($docs as $d) {
            if ($d['skeleton'] !== $fingerprint) {
                return null;   // two templates under one layout key
            }
        }
        $rules = [];
        $empty = [];
        $matched = [];   // page => the elements the CSS rules read there
        foreach ($types as $key => $type) {
            $want = [];
            foreach ($pages as $i => $p) {
                $v = $p['values'][$key] ?? null;
                $want[$i] = is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null;
            }
            $first = array_key_first(array_filter($want, static fn($v) => $v !== null));
            if ($first === null) {
                $empty[] = (string) $key;
                continue;
            }
            $rule = null;
            foreach (self::candidates($docs[$first], (string) $want[$first], $type) as $cand) {
                $els = self::reproduces($cand, $docs, $want, $type);
                if ($els !== null) {
                    $rule = $cand;
                    foreach ($els as $i => $el) {
                        $matched[$i][(string) $key] = $el;
                    }
                    break;
                }
            }
            if ($rule === null) {
                return null;   // a value no rule reproduces: the LLM keeps reading the layout
            }
            $rules[(string) $key] = $rule;
        }
        if ($rules === []) {
            return null;
        }
        $block = null;
        if ($matched !== []) {
            $block = self::block($docs, $matched);
            if ($block === null) {
                return null;   // nothing anchored holds the entity's values
            }
            foreach ($docs as $i => $doc) {
                $root = self::single($doc, $block);
                $path = self::pathFrom($doc['xp']->query('//body')->item(0), $root);
                if (isset($blockPath) && $blockPath !== $path) {
                    return null;   // the block sits elsewhere in the page from page to page: two templates
                }
                $blockPath = $path;
            }
            foreach ($matched as $i => $els) {
                $root = self::single($docs[$i], $block);
                foreach ($els as $key => $el) {
                    $path = self::pathFrom($root, $el);
                    if (isset($rules[$key]['path']) && $rules[$key]['path'] !== $path) {
                        return null;   // the value sits elsewhere in the block from page to page
                    }
                    $rules[$key]['path'] = $path;
                }
            }
        }
        return ['block' => $block, 'block_path' => $blockPath ?? '', 'fingerprint' => $fingerprint, 'rules' => $rules, 'empty' => $empty];
    }

    /**
     * The values the recipe reads on a page, by key (an empty field left out), or null when the
     * page is not one it can read (another skeleton, no single block, a rule that matches twice
     * in the block or on another path, two entity nodes).
     *
     * @param array{block?: ?string, fingerprint?: string, rules: array<string, array<string,mixed>>} $recipe
     * @param array<string,string> $types key => field type
     * @return ?array<string,string>
     */
    public static function apply(array $recipe, string $html, array $types, string $url = ''): ?array
    {
        $doc = self::parse($html);
        if (($recipe['fingerprint'] ?? '') !== $doc['skeleton']) {
            return null;
        }
        $root = null;
        if (($recipe['block'] ?? null) !== null) {
            $root = self::single($doc, (string) $recipe['block']);
            if ($root === null || self::pathFrom($doc['xp']->query('//body')->item(0), $root) !== ($recipe['block_path'] ?? '')) {
                return null;
            }
        }
        $out = [];
        foreach ((array) ($recipe['rules'] ?? []) as $key => $rule) {
            $type = $types[$key] ?? 'string';
            if (($rule['type'] ?? '') === 'jsonld') {
                $values = self::jsonValues($doc, (array) $rule, $type);
                if ($values === null || count($values) > 1) {
                    return null;
                }
                if ($values !== []) {
                    $out[(string) $key] = $values[0];
                }
                continue;
            }
            if ($root === null) {
                return null;
            }
            $els = array_values(array_filter(self::query($doc, (string) ($rule['selector'] ?? '')) ?? [],
                static fn(\DOMElement $e): bool => self::within($e, $root) && !self::outside($e)));
            if (count($els) > 1 || ($els !== [] && self::pathFrom($root, $els[0]) !== ($rule['path'] ?? ''))) {
                return null;
            }
            $v = $els !== [] ? self::valueOf($els[0], (array) $rule, $type, $url) : null;
            if ($v !== null) {
                $out[(string) $key] = $v;
            }
        }
        return $out;
    }

    /** Two values of a field of $type are the same value. */
    public static function same(string $type, mixed $a, mixed $b): bool
    {
        if (!is_scalar($a) || !is_scalar($b)) {
            return false;
        }
        $ka = self::key($type, (string) $a);
        return $ka !== '' && $ka === self::key($type, (string) $b);
    }

    /** What a value is compared by. */
    private static function key(string $type, string $v): string
    {
        $v = trim($v);
        return match (self::kind($type)) {
            'phone' => strlen($d = (string) preg_replace('/\D+/', '', $v)) >= self::PHONE_DIGITS ? substr($d, -self::PHONE_DIGITS) : '',
            'email' => mb_strtolower($v),
            'url' => rtrim((string) preg_replace('#^(https?:)?//(www\.)?#i', '', mb_strtolower($v)), '/'),
            default => trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($v))),
        };
    }

    private static function kind(string $type): string
    {
        $type = strtolower($type);
        return in_array($type, ['phone', 'email', 'url'], true) ? $type : 'text';
    }

    /** The value an element gives by the rule (its text or attribute), or null. */
    private static function valueOf(\DOMElement $el, array $rule, string $type, string $url): ?string
    {
        return ($rule['type'] ?? 'text') === 'attr'
            ? self::fromAttr($el, (string) ($rule['attribute'] ?? ''), $type, $url)
            : self::fromText(self::text($el), $type);
    }

    /** @return ?list<\DOMElement> the elements a selector matches (null: not valid CSS) */
    private static function query(array $doc, string $css): ?array
    {
        $xp = self::xpathOf($css);
        $nodes = $xp !== null ? @$doc['xp']->query($xp) : false;
        if ($nodes === false) {
            return null;
        }
        return array_values(array_filter(iterator_to_array($nodes), static fn($n): bool => $n instanceof \DOMElement));
    }

    /** The one element of $css on the page, outside its nav, aside and footer; null when there are none or several. */
    private static function single(array $doc, string $css): ?\DOMElement
    {
        $els = self::query($doc, $css) ?? [];
        return count($els) === 1 && !self::outside($els[0]) ? $els[0] : null;
    }

    /** The distinct values of a JSON-LD rule on the page (null: two entity nodes give one). @return ?list<string> */
    private static function jsonValues(array $doc, array $rule, string $type): ?array
    {
        $out = [];
        $nodes = 0;
        foreach ($doc['ld'] as $node) {
            if (self::nodeType($node) !== ($rule['node_type'] ?? '')) {
                continue;
            }
            $got = [];
            foreach (self::atPath($node, explode('.', (string) ($rule['path'] ?? ''))) as $v) {
                $v = self::fromText(trim((string) preg_replace('/\s+/u', ' ', $v)), $type);
                if ($v !== null && self::key($type, $v) !== '') {
                    $got[self::key($type, $v)] = $v;
                }
            }
            if ($got !== []) {
                $nodes++;
                $out += $got;
            }
        }
        return $nodes > 1 ? null : array_values($out);
    }

    /**
     * The elements (page => element) the rule reads the wanted values from, when it reproduces
     * them: on every page exactly one match (outside a nav, aside or footer) giving the wanted
     * value, or, where none is wanted, no match or one that gives nothing. Null otherwise.
     *
     * @param array<int, ?string> $want
     * @return ?array<int, \DOMElement>
     */
    private static function reproduces(array $rule, array $docs, array $want, string $type): ?array
    {
        $out = [];
        foreach ($docs as $i => $doc) {
            if (($rule['type'] ?? '') === 'jsonld') {
                $got = self::jsonValues($doc, $rule, $type);
                if ($got === null || ($want[$i] === null ? $got !== [] : (count($got) !== 1 || !self::same($type, $got[0], $want[$i])))) {
                    return null;
                }
                continue;
            }
            $els = self::query($doc, (string) $rule['selector']);
            if ($els === null || count($els) > 1 || ($els !== [] && self::outside($els[0]))) {
                return null;
            }
            $v = $els !== [] ? self::valueOf($els[0], $rule, $type, '') : null;
            if ($want[$i] === null ? $v !== null : ($v === null || !self::same($type, $v, $want[$i]))) {
                return null;
            }
            if ($els !== []) {
                $out[$i] = $els[0];
            }
        }
        return $out;
    }

    /**
     * The block: the closest ancestor of each page's matched elements (their common ancestor, or
     * the parent of a lone one) with an anchored selector that matches exactly one element on
     * every page, outside a nav, aside or footer, holding that page's matched elements.
     *
     * @param array<int, array<string, \DOMElement>> $matched
     */
    private static function block(array $docs, array $matched): ?string
    {
        $first = array_key_first($matched);
        $els = array_values($matched[$first]);
        $a = self::commonAncestor($els);
        if (count($els) === 1 || in_array($a, $els, true)) {
            $a = $a->parentNode;
        }
        for (; $a instanceof \DOMElement && !in_array(strtolower($a->tagName), ['body', 'html'], true); $a = $a->parentNode) {
            foreach (self::simple($a, false) as [$css, $anchored]) {
                if (!$anchored) {
                    continue;
                }
                $ok = true;
                foreach ($docs as $i => $doc) {
                    $root = self::single($doc, $css);
                    if ($root === null) {
                        $ok = false;
                        break;
                    }
                    foreach ($matched[$i] ?? [] as $el) {
                        if (!self::within($el, $root) || $el === $root) {
                            $ok = false;
                            break 2;
                        }
                    }
                }
                if ($ok) {
                    return $css;
                }
            }
        }
        return null;
    }

    /** @param list<\DOMElement> $els */
    private static function commonAncestor(array $els): \DOMNode
    {
        $chain = static function (\DOMNode $n): array {
            $out = [];
            for (; $n !== null; $n = $n->parentNode) {
                $out[] = $n;
            }
            return array_reverse($out);
        };
        $common = $chain($els[0]);
        foreach (array_slice($els, 1) as $el) {
            $c = $chain($el);
            $n = 0;
            while (isset($common[$n], $c[$n]) && $common[$n] === $c[$n]) {
                $n++;
            }
            $common = array_slice($common, 0, $n);
        }
        return $common[count($common) - 1];
    }

    private static function within(\DOMNode $n, \DOMNode $root): bool
    {
        for (; $n !== null; $n = $n->parentNode) {
            if ($n === $root) {
                return true;
            }
        }
        return false;
    }

    /** True for an element inside a nav, aside or footer (or one itself). */
    private static function outside(\DOMNode $n): bool
    {
        for (; $n instanceof \DOMElement; $n = $n->parentNode) {
            if (in_array(strtolower($n->tagName), self::OUTSIDE, true)) {
                return true;
            }
        }
        return false;
    }

    /** The tag and class path from $root down to $el (`div.contact>span.tel`). */
    private static function pathFrom(?\DOMNode $root, \DOMElement $el): string
    {
        $parts = [];
        for ($n = $el; $n instanceof \DOMElement && $n !== $root; $n = $n->parentNode) {
            $parts[] = self::token($n);
        }
        return implode('>', array_reverse($parts));
    }

    /** An element's tag and its stable classes (no digit), sorted. */
    private static function token(\DOMElement $el): string
    {
        $classes = array_filter(preg_split('/\s+/', trim($el->getAttribute('class'))) ?: [], static fn(string $c): bool => $c !== '' && preg_match('/\d/', $c) !== 1);
        sort($classes);
        return strtolower($el->tagName) . ($classes !== [] ? '.' . implode('.', $classes) : '');
    }

    /**
     * The coarse page skeleton: the kinds of element the body is made of (its children's tags, as
     * a set, without classes, so an injected ad or banner does not change it), hashed. The finer
     * check is the block's own path from the body (induce, apply).
     */
    private static function skeleton(\DOMXPath $xp): string
    {
        $tags = [];
        $body = $xp->query('//body')->item(0);
        foreach ($body instanceof \DOMElement ? $body->childNodes : [] as $c) {
            if ($c instanceof \DOMElement && !in_array(strtolower($c->tagName), ['script', 'style', 'noscript', 'template', 'svg', 'link', 'meta', 'iframe', 'br', 'hr', 'ins'], true)) {
                $tags[strtolower($c->tagName)] = true;
            }
        }
        $tags = array_keys($tags);
        sort($tags);
        return substr(sha1(implode('|', $tags)), 0, 16);
    }

    /**
     * Rules that read $value on the page, in the order they are tried: its paths in the page's
     * JSON-LD entity nodes (shortest first), then CSS selectors of each element that shows it (in
     * its text or an attribute) and is not in a nav, aside or footer: anchored ones (a class, an
     * id, an itemprop, a data-* attribute or a meta name on the element or an ancestor in the
     * selector) by levels then length, then the unanchored ones the same way.
     *
     * @param array{xp: \DOMXPath, ld: list<array>} $doc
     * @return list<array<string,string>>
     */
    private static function candidates(array $doc, string $value, string $type): array
    {
        $paths = [];
        foreach ($doc['ld'] as $node) {
            $found = [];
            self::pathsOf($node, [], $value, $type, $found);
            foreach (array_keys($found) as $p) {
                $paths[self::nodeType($node) . "\0" . $p] = ['type' => 'jsonld', 'path' => $p, 'node_type' => self::nodeType($node)];
            }
        }
        $out = array_values($paths);
        usort($out, static fn(array $a, array $b): int => [substr_count($a['path'], '.'), strlen($a['path']), $a['path']] <=> [substr_count($b['path'], '.'), strlen($b['path']), $b['path']]);
        $found = [];
        foreach ($doc['xp']->query('//body//*|//head/meta') ?: [] as $el) {
            if (!$el instanceof \DOMElement || self::outside($el)) {
                continue;
            }
            $how = null;
            $text = self::fromText(self::text($el), $type);
            if ($text !== null && self::same($type, $text, $value) && !self::childShows($el, $value, $type)) {
                $how = ['type' => 'text'];
            } else {
                foreach (['href', 'content'] as $attr) {
                    $a = self::fromAttr($el, $attr, $type, '');
                    if ($a !== null && self::same($type, $a, $value)) {
                        $how = ['type' => 'attr', 'attribute' => $attr];
                        break;
                    }
                }
            }
            if ($how === null) {
                continue;
            }
            foreach (self::selectorsFor($el) as [$levels, $css, $anchored]) {
                $found[$anchored ? 0 : 1][$levels][$css . "\0" . json_encode($how)] = ['selector' => $css] + $how;
            }
        }
        ksort($found);
        foreach ($found as $byAnchor) {
            ksort($byAnchor);
            foreach ($byAnchor as $byLevel) {
                $level = array_values($byLevel);
                usort($level, static fn(array $a, array $b): int => [strlen($a['selector']), $a['selector'], $a['type']] <=> [strlen($b['selector']), $b['selector'], $b['type']]);
                array_push($out, ...$level);
            }
        }
        return $out;
    }

    /** A JSON-LD node's first @type, or '' for a node about the page or the site (never an entity's). */
    private static function nodeType(array $node): string
    {
        if (\App\Lib\Harvester\Extract\StructuredData::isPageNode($node)) {
            return '';
        }
        $t = $node['@type'] ?? '';
        return (string) (is_array($t) ? ($t[0] ?? '') : $t);
    }

    /**
     * The key paths of a structured data node whose value is $value (lists walked through, `@`
     * keys left out).
     *
     * @param list<string> $at
     * @param array<string, true> $out
     */
    private static function pathsOf(mixed $node, array $at, string $value, string $type, array &$out): void
    {
        if (count($at) > 4) {
            return;
        }
        if (is_array($node)) {
            foreach ($node as $k => $v) {
                if (is_string($k) && str_starts_with($k, '@')) {
                    continue;
                }
                self::pathsOf($v, is_int($k) ? $at : [...$at, (string) $k], $value, $type, $out);
            }
            return;
        }
        if ($at !== [] && is_scalar($node) && ($v = self::fromText(trim((string) preg_replace('/\s+/u', ' ', (string) $node)), $type)) !== null && self::same($type, $v, $value)) {
            $out[implode('.', $at)] = true;
        }
    }

    /** @param list<string> $path @return list<string> the scalar values at the path in the nodes (lists walked through) */
    private static function atPath(mixed $node, array $path): array
    {
        if (is_array($node) && array_is_list($node)) {
            return $node === [] ? [] : array_merge(...array_map(static fn($n): array => self::atPath($n, $path), $node));
        }
        if ($path === [] || $path === ['']) {
            return is_scalar($node) && !is_bool($node) ? [(string) $node] : [];
        }
        return is_array($node) && array_key_exists($path[0], $node) ? self::atPath($node[$path[0]], array_slice($path, 1)) : [];
    }

    /** True when a child element shows the value in its own text (the deepest element is the one kept). */
    private static function childShows(\DOMElement $el, string $value, string $type): bool
    {
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMElement && ($t = self::fromText(self::text($c), $type)) !== null && self::same($type, $t, $value)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array{0: int, 1: string, 2: bool}> the element's selectors: [levels, css, anchored] */
    private static function selectorsFor(\DOMElement $el): array
    {
        $own = self::simple($el, true);
        $out = [];
        foreach ($own as [$css, $anchored]) {
            $out[] = [1, $css, $anchored];
        }
        $anc = [];
        $p = $el->parentNode;
        for ($d = 1; $d <= self::MAX_DEPTH && $p instanceof \DOMElement && !in_array(strtolower($p->tagName), ['html', 'body'], true); $d++, $p = $p->parentNode) {
            $anc[$d] = self::simple($p, false);
        }
        foreach ($anc as $d => $parents) {
            foreach ($parents as [$a, $aa]) {
                foreach ($own as [$css, $anchored]) {
                    $out[] = [2, $a . ($d === 1 ? ' > ' : ' ') . $css, $aa || $anchored];
                }
            }
        }
        if (isset($anc[1])) {
            foreach ($anc as $d => $outer) {
                if ($d < 2) {
                    continue;
                }
                foreach ($outer as [$o, $oa]) {
                    foreach ($anc[1] as [$a, $aa]) {
                        foreach ($own as [$css, $anchored]) {
                            $out[] = [3, $o . ' ' . $a . ' > ' . $css, $oa || $aa || $anchored];
                        }
                    }
                }
            }
        }
        return $out;
    }

    /**
     * The element's simple selectors, each with whether it is anchored: its tag (not), with a
     * class, an id, an itemprop, a data-* attribute or a meta name (anchored), a tel: or mailto:
     * link (not: any block shows those), and for the element itself its position among its kind
     * (not).
     *
     * @return list<array{0: string, 1: bool}>
     */
    private static function simple(\DOMElement $el, bool $self): array
    {
        $tag = strtolower($el->tagName);
        $out = [[$tag, false]];
        foreach (preg_split('/\s+/', trim($el->getAttribute('class'))) ?: [] as $c) {
            if (self::stableName($c)) {
                $out[] = [$tag . '.' . $c, true];
            }
        }
        $id = $el->getAttribute('id');
        if (self::stableName($id)) {
            $out[] = [$tag . '#' . $id, true];
        }
        foreach ($el->attributes ?? [] as $attr) {
            $name = strtolower($attr->name);
            $v = (string) $attr->value;
            $named = $name === 'itemprop' || ($tag === 'meta' && in_array($name, ['name', 'property'], true));
            if ($named && $v !== '' && preg_match('/^[\w:.-]{1,60}$/', $v) === 1) {
                $out[] = [$tag . '[' . $name . '="' . $v . '"]', true];
            } elseif (str_starts_with($name, 'data-') && preg_match('/^data-[a-z][\w-]{0,30}$/', $name) === 1) {
                $out[] = [$v !== '' && preg_match('/^[A-Za-z_-]{1,30}$/', $v) === 1 ? $tag . '[' . $name . '="' . $v . '"]' : $tag . '[' . $name . ']', true];
            }
        }
        if ($tag === 'a') {
            $href = strtolower($el->getAttribute('href'));
            foreach (['tel:', 'mailto:'] as $scheme) {
                if (str_starts_with($href, $scheme)) {
                    $out[] = ['a[href^="' . $scheme . '"]', false];
                }
            }
        }
        if ($self) {
            $n = 1;
            for ($s = $el->previousSibling; $s !== null; $s = $s->previousSibling) {
                $n += $s instanceof \DOMElement && strtolower($s->tagName) === $tag ? 1 : 0;
            }
            $out[] = [$tag . ':nth-of-type(' . $n . ')', false];
        }
        return $out;
    }

    /** A class or id written by hand, not generated (no run of digits). */
    private static function stableName(string $n): bool
    {
        return $n !== '' && preg_match('/^[A-Za-z_][\w-]{0,40}$/', $n) === 1 && preg_match('/\d{3}/', $n) !== 1;
    }

    private static function fromText(string $text, string $type): ?string
    {
        if ($text === '') {
            return null;
        }
        return match (self::kind($type)) {
            'phone' => mb_strlen($text) <= self::MAX_CONTACT_TEXT ? self::phoneIn($text) : null,
            'email' => mb_strlen($text) <= self::MAX_CONTACT_TEXT && preg_match('/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', $text, $m) === 1 ? $m[0] : null,
            'url' => mb_strlen($text) <= self::MAX_TEXT && preg_match('#^(https?://)?([\w-]+\.)+[a-z]{2,}(/\S*)?$#i', $text) === 1 ? $text : null,
            default => mb_strlen($text) <= self::MAX_TEXT ? $text : null,
        };
    }

    private static function fromAttr(\DOMElement $el, string $attr, string $type, string $url): ?string
    {
        if ($attr === '' || !$el->hasAttribute($attr)) {
            return null;
        }
        $v = trim(html_entity_decode($el->getAttribute($attr), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($attr === 'href') {
            $lower = strtolower($v);
            if (str_starts_with($lower, 'tel:')) {
                return self::kind($type) === 'phone' ? self::phoneIn(rawurldecode(substr($v, 4))) : null;
            }
            if (str_starts_with($lower, 'mailto:')) {
                $addr = rawurldecode((string) strtok(substr($v, 7), '?'));
                return self::kind($type) === 'email' && str_contains($addr, '@') ? $addr : null;
            }
            if (self::kind($type) !== 'url' || !preg_match('#^(https?:)?//#i', $v)) {
                return null;
            }
            return $v;
        }
        return self::fromText($v, $type);
    }

    private static function phoneIn(string $text): ?string
    {
        if (preg_match('/\+?\(?\d[\d\s().\/-]{6,}\d/u', $text, $m) !== 1) {
            return null;
        }
        $digits = strlen((string) preg_replace('/\D+/', '', $m[0]));
        return $digits >= self::PHONE_DIGITS && $digits <= 15 ? trim($m[0]) : null;
    }

    private static function text(\DOMNode $n): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($n->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private static function xpathOf(string $css): ?string
    {
        if ($css === '') {
            return null;
        }
        if (!array_key_exists($css, self::$xpath)) {
            if (count(self::$xpath) >= self::MAX_CACHED) {
                self::$xpath = [];
            }
            try {
                self::$xpath[$css] = (new CssSelectorConverter())->toXPath($css);
            } catch (\Throwable) {
                self::$xpath[$css] = null;
            }
        }
        return self::$xpath[$css];
    }

    /** @return array{xp: \DOMXPath, ld: list<array<string,mixed>>, skeleton: string} the page's elements, its JSON-LD nodes and its skeleton */
    private static function parse(string $html): array
    {
        $xp = self::dom($html);
        return ['xp' => $xp, 'ld' => \App\Lib\Harvester\Extract\StructuredData::jsonLdNodes($html), 'skeleton' => self::skeleton($xp)];
    }

    private static function dom(string $html): \DOMXPath
    {
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . ($html !== '' ? $html : '<html></html>'), LIBXML_NONET | LIBXML_COMPACT | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        foreach (iterator_to_array($doc->getElementsByTagName('script')) as $s) {
            $s->parentNode?->removeChild($s);
        }
        foreach (iterator_to_array($doc->getElementsByTagName('style')) as $s) {
            $s->parentNode?->removeChild($s);
        }
        return new \DOMXPath($doc);
    }
}
