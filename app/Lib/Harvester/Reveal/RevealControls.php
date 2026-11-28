<?php
namespace App\Lib\Harvester\Reveal;

/**
 * A cheap look at a page's saved HTML, without a browser:
 *
 * - find(): the reveal-type controls it shows (buttons, links, summaries, role=button/tab
 *   elements and elements with click handlers whose label is a reveal phrase of a wanted kind, or
 *   that carry a contact data-* attribute), never a denied one nor one inside a form or a
 *   cookie-consent banner;
 * - interactive(): its interactive elements as a compact list (tag, role, accessible name, text,
 *   a short CSS path), the input the reading LLM proposes a recipe from.
 *
 * Elements hidden by the `hidden` attribute or an inline display:none are left out: a reveal
 * clicks only what a visitor can click.
 */
final class RevealControls
{
    /** Most elements interactive() lists. */
    public const MAX_ELEMENTS = 150;
    private const MAX_LABEL = 120;
    private const MAX_TEXT = 80;
    private const CLICKABLE = '//button | //a | //summary | //input[@type="button" or @type="submit"] | //*[@role="button" or @role="tab" or @role="link" or @role="menuitem"] | //*[@onclick] | //*[@aria-expanded="false"]';

    public function __construct(private readonly RevealVocabulary $vocabulary) {}

    /**
     * @param list<string> $kinds
     * @return list<array{kind: string, label: string, path: string}>
     */
    public function find(string $html, array $kinds = RevealVocabulary::KINDS): array
    {
        $out = [];
        foreach ($this->elements($html) as $el) {
            $label = self::label($el);
            if ($this->deniedPart($el) || self::inForm($el) || self::leavesPage($el) || $this->inConsent($el)) {
                continue;
            }
            $kind = $this->vocabulary->kindOf($label, $kinds);
            if ($kind === null && in_array('contact', $kinds, true) && $this->contactData($el)) {
                $kind = 'contact';
            }
            if ($kind !== null) {
                $out[] = ['kind' => $kind, 'label' => $label, 'path' => self::path($el)];
            }
        }
        return $out;
    }

    /** True when the page shows a reveal-type control of one of $kinds. @param list<string> $kinds */
    public function has(string $html, array $kinds = RevealVocabulary::KINDS): bool
    {
        return $this->find($html, $kinds) !== [];
    }

    /**
     * The page's interactive elements, at most MAX_ELEMENTS, denied ones left out.
     *
     * @return list<array{tag: string, role: string, name: string, text: string, path: string}>
     */
    public function interactive(string $html, int $max = self::MAX_ELEMENTS): array
    {
        $out = [];
        $seen = [];
        foreach ($this->elements($html) as $el) {
            $label = self::label($el);
            $path = self::path($el);
            if ($label === '' || $this->deniedPart($el) || isset($seen[$path . "\n" . $label])) {
                continue;
            }
            $seen[$path . "\n" . $label] = true;
            $out[] = [
                'tag' => strtolower($el->nodeName),
                'role' => (string) $el->getAttribute('role'),
                'name' => mb_substr(trim((string) ($el->getAttribute('aria-label') ?: $el->getAttribute('title'))), 0, self::MAX_TEXT),
                'text' => mb_substr(self::text($el), 0, self::MAX_TEXT),
                'path' => $path,
            ];
            if (count($out) >= $max) {
                break;
            }
        }
        return $out;
    }

    /** @return list<\DOMElement> the clickable elements not hidden */
    private function elements(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $xp = new \DOMXPath($doc);
        $out = [];
        $seen = new \SplObjectStorage();
        foreach ($xp->query(self::CLICKABLE) ?: [] as $el) {
            if (!$el instanceof \DOMElement || $seen->contains($el) || self::hidden($el)) {
                continue;
            }
            $seen->attach($el);
            $out[] = $el;
        }
        return $out;
    }

    private static function hidden(\DOMElement $el): bool
    {
        for ($n = $el; $n instanceof \DOMElement; $n = $n->parentNode) {
            if ($n->hasAttribute('hidden') || preg_match('/display\s*:\s*none|visibility\s*:\s*hidden/i', (string) $n->getAttribute('style')) === 1
                || strtolower((string) $n->getAttribute('type')) === 'hidden') {
                return true;
            }
        }
        return false;
    }

    /** Inside a form: a reveal never clicks there (a click may submit it). */
    private static function inForm(\DOMElement $el): bool
    {
        for ($n = $el->parentNode; $n instanceof \DOMElement; $n = $n->parentNode) {
            if (strtolower($n->nodeName) === 'form') {
                return true;
            }
        }
        return false;
    }

    /**
     * Inside a cookie-consent banner or dialog, as reveal.js judges it without layout: an ancestor
     * (or the control) whose id or class names one, or a dialog (role, aria-modal, <dialog>) or an
     * inline fixed/sticky box whose text holds a consent word.
     */
    private function inConsent(\DOMElement $el): bool
    {
        for ($n = $el; $n instanceof \DOMElement; $n = $n->parentNode) {
            $tag = strtolower($n->nodeName);
            if ($tag === 'body' || $tag === 'html') {
                break;
            }
            $names = strtolower($n->getAttribute('id') . ' ' . $n->getAttribute('class'));
            foreach ($this->vocabulary->consentContainers as $part) {
                if (str_contains($names, $part)) {
                    return true;
                }
            }
            $role = strtolower(trim($n->getAttribute('role')));
            $overlay = $role === 'dialog' || $role === 'alertdialog' || $n->getAttribute('aria-modal') === 'true' || $tag === 'dialog'
                || preg_match('/position\s*:\s*(fixed|sticky)/i', $n->getAttribute('style')) === 1;
            if ($overlay && RevealVocabulary::firstIn(mb_substr(self::text($n), 0, 4000), $this->vocabulary->consent) !== null) {
                return true;
            }
        }
        return false;
    }

    /** A link to another page (or a tel:/mailto: target, already visible): not a reveal control. */
    private static function leavesPage(\DOMElement $el): bool
    {
        if (strtolower($el->nodeName) !== 'a') {
            return false;
        }
        $href = trim((string) $el->getAttribute('href'));
        return $href !== '' && $href[0] !== '#' && stripos($href, 'javascript:') !== 0;
    }

    /** A data-* attribute named with a contact word (data-phone, data-show-number...). */
    private function contactData(\DOMElement $el): bool
    {
        foreach ($el->attributes ?? [] as $a) {
            $name = strtolower($a->nodeName);
            if (!str_starts_with($name, 'data-')) {
                continue;
            }
            foreach (preg_split('/[-_]/', substr($name, 5)) ?: [] as $part) {
                if (in_array($part, $this->vocabulary->dataAttributes, true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * True when any part a control is known by, whole, names a denied action: its accessible
     * name, the text of the elements its aria-labelledby names, title, text, value, and each
     * data-* attribute's name and value.
     */
    private function deniedPart(\DOMElement $el): bool
    {
        $parts = [(string) $el->getAttribute('aria-label'), (string) $el->getAttribute('title'), self::text($el), (string) $el->getAttribute('value')];
        foreach (preg_split('/\s+/', trim((string) $el->getAttribute('aria-labelledby'))) ?: [] as $id) {
            $named = $id !== '' ? $el->ownerDocument?->getElementById($id) : null;
            if ($named instanceof \DOMElement) {
                $parts[] = self::text($named);
            }
        }
        foreach ($parts as $p) {
            if (trim($p) !== '' && $this->vocabulary->denied($p) !== null) {
                return true;
            }
        }
        foreach ($el->attributes ?? [] as $a) {
            if (str_starts_with(strtolower($a->nodeName), 'data-')
                && ($this->vocabulary->deniedData(str_replace(['-', '_'], ' ', substr($a->nodeName, 5))) !== null
                    || $this->vocabulary->deniedData((string) $a->nodeValue) !== null)) {
                return true;
            }
        }
        return false;
    }

    /** The accessible name and the text a control is known by. */
    private static function label(\DOMElement $el): string
    {
        $parts = [(string) $el->getAttribute('aria-label'), (string) $el->getAttribute('title'), self::text($el), (string) $el->getAttribute('value')];
        $label = trim(implode(' ', array_unique(array_filter(array_map('trim', $parts)))));
        return mb_substr($label, 0, self::MAX_LABEL);
    }

    /** The element's text, its text nodes joined by spaces (two adjacent spans are two words). */
    private static function text(\DOMElement $el): string
    {
        $parts = [];
        foreach ((new \DOMXPath($el->ownerDocument))->query('.//text()', $el) ?: [] as $t) {
            $parts[] = (string) $t->nodeValue;
        }
        return trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)) ?? '');
    }

    /** A short CSS path: up to three levels, each its tag with its id or first two classes. */
    private static function path(\DOMElement $el): string
    {
        $parts = [];
        for ($n = $el, $i = 0; $n instanceof \DOMElement && $i < 3 && strtolower($n->nodeName) !== 'body'; $n = $n->parentNode, $i++) {
            $p = strtolower($n->nodeName);
            $id = trim((string) $n->getAttribute('id'));
            if ($id !== '' && preg_match('/^[A-Za-z][\w-]*$/', $id) === 1 && preg_match('/\d{3,}/', $id) !== 1) {
                array_unshift($parts, $p . '#' . $id);
                break;
            }
            $classes = array_slice(array_values(array_filter(preg_split('/\s+/', trim((string) $n->getAttribute('class'))) ?: [],
                static fn(string $c): bool => preg_match('/^[A-Za-z][\w-]*$/', $c) === 1)), 0, 2);
            array_unshift($parts, $p . ($classes !== [] ? '.' . implode('.', $classes) : ''));
        }
        return implode(' > ', $parts);
    }
}
