<?php
namespace App\Lib\Harvester\Training;

use App\Lib\Clock;
use App\Lib\Harvester\Reveal\{PageLayout, RevealResult, RevealVocabulary};

/**
 * The training records of one page reveal: one record per control the reveal considered (each
 * control it clicked or skipped, and the candidates and other controls it left, as the reveal
 * script described them), with the page's context, the decision and its outcome. Nothing in a
 * record is a value a page showed: label parts and nearby text have their digits masked (0),
 * e-mail addresses and web addresses replaced, and every capitalised word that is not a word of
 * the reveal vocabulary (app/Config reveal phrase and deny lists) replaced by `Xx` (names of
 * people and places are written so); data-* values are kept only when short plain words,
 * and a link is kept as its kind (none, same-site, offsite, javascript, tel, mailto, fragment),
 * never its address. The run is named by a hash of its nonce, never the nonce.
 *
 * Outcome of a clicked control (`outcome.class`):
 *  - navigated_away: the click left the page (it came back without the reveal's marker);
 *  - barrier: a CAPTCHA, login or paywall came up after this click;
 *  - field_revealed: the page read after the reveal gave a wanted field (outcome.fields: the
 *    field types, never values) and this click changed the page;
 *  - changed: it changed the page, but no wanted field came of the page;
 *  - nothing: it changed nothing;
 *  - unread: the revealed page was not read (the read failed or was stopped);
 *  - replay: an offline replay (no network): only `changed` is known.
 * A skipped control's class is `skipped`. Every outcome carries the page's own result: the
 * field types its read gave (`fields`), captured responses, and `final`, the row's result per
 * wanted field type after the read (filled or not).
 */
final class ControlRecords
{
    public const VERSION = 1;
    /** Label parts and their limit (characters). */
    public const LABEL_PARTS = ['aria', 'by', 'title', 'text', 'value'];
    public const LABEL_CHARS = 200;
    public const NEAR_CHARS = 150;
    public const HREF_KINDS = ['none', 'same-site', 'offsite', 'javascript', 'tel', 'mailto', 'fragment'];
    public const POSITIONS = ['header', 'nav', 'main', 'aside', 'footer', 'dialog', 'other'];
    public const SHADOWS = ['none', 'open', 'closed'];
    /** Most data-* attribute names, and values, kept per control. */
    private const DATA_NAMES = 10;
    private const DATA_VALUES = 5;

    /**
     * @param array<string, array<string, list<string>>> $deny the deny list by category and language (folded)
     * @param list<string> $labelOnly the categories checked against what a visitor reads only
     */
    public function __construct(
        private readonly array $deny,
        private readonly array $labelOnly = [],
        /** @var array<string,true> folded words a capitalised word may be and still be kept */
        private readonly array $known = [],
    ) {
    }

    /** The installed deny list (app/Config/reveal_deny.json). */
    public static function installed(): self
    {
        static $self = null;
        if ($self === null) {
            $d = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/reveal_deny.json'), true);
            $d = is_array($d) ? $d : [];
            $p = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/reveal_phrases.json'), true);
            $p = is_array($p) ? $p : [];
            $known = [];
            array_walk_recursive($p, static function ($w) use (&$known): void {
                foreach (explode(' ', RevealVocabulary::fold((string) $w)) as $t) {
                    $known[$t] = true;
                }
            });
            foreach (['categories', 'generic_patterns'] as $k) {
                array_walk_recursive($d[$k], static function ($w) use (&$known): void {
                    foreach (explode(' ', RevealVocabulary::fold((string) $w)) as $t) {
                        $known[$t] = true;
                    }
                });
            }
            unset($known['']);
            $deny = [];
            foreach ((array) ($d['categories'] ?? []) as $cat => $byLanguage) {
                foreach ((array) $byLanguage as $lang => $words) {
                    $deny[(string) $cat][(string) $lang] = array_values(array_filter(array_map(
                        static fn($w): string => RevealVocabulary::fold((string) $w), (array) $words)));
                }
            }
            $self = new self($deny, array_map('strval', (array) ($d['label_only'] ?? [])), $known);
        }
        return $self;
    }

    /**
     * Free text with nothing personal left in it: e-mail and web addresses replaced, every digit
     * (any script) masked as 0, white space collapsed, cut to $chars. With $known, each
     * capitalised word whose folded form is not in it becomes `Xx` (a name is written so).
     *
     * @param ?array<string,true> $known
     */
    public static function mask(mixed $text, int $chars, ?array $known = null): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', is_scalar($text) ? (string) $text : ''));
        $t = (string) preg_replace('/[^\s@<>()"\',;:]+@[\p{L}\p{N}.-]+\.\p{L}{2,}/u', '[email]', $t);
        $t = (string) preg_replace('~\b(?:[a-z][a-z0-9+.-]*://|www\.)\S+|\S+\.[a-z]{2,}/\S*|\S*\?\S*=\S*~iu', '[url]', $t);
        $t = (string) preg_replace('/\p{Nd}/u', '0', $t);
        if ($known !== null) {
            $t = (string) preg_replace_callback('/(?<![\p{L}\p{M}])\p{Lu}[\p{L}\p{M}\'’-]*/u',
                static fn(array $m): string => isset($known[RevealVocabulary::fold($m[0])]) ? $m[0] : 'Xx', $t);
        }
        return mb_substr($t, 0, $chars);
    }

    /**
     * The records of one reveal.
     *
     * @param string $url the page revealed (only its host and layout are kept)
     * @param string $source the way the reveal was run: published, learned, auto or llm
     * @param list<string> $kinds the kinds of control it looked for
     * @param ?array{fields?: list<string>, final?: array<string,string>, read?: bool} $page what the page's read gave
     *        (field types filled by the read, the row's result per wanted field type), null for a replay
     * @return list<array<string,mixed>>
     */
    public function build(RevealResult $r, string $url, string $source, array $kinds, ?array $page, ?int $now = null): array
    {
        $replay = $page === null;
        $entries = [];
        $logIndex = [];
        foreach ($r->log as $j => $e) {
            if (in_array($e['decision'] ?? '', ['clicked', 'skipped'], true)) {
                $logIndex[count($entries)] = $j;
                $entries[] = $e;
            }
        }
        foreach ($r->others as $e) {
            if (is_array($e)) {
                $entries[] = ['decision' => 'skipped'] + $e;
            }
        }
        if ($entries === []) {
            return [];
        }
        $controls = [];
        foreach ($entries as $e) {
            $controls[] = $this->control($e);
        }
        $context = [
            'v' => self::VERSION,
            'ts' => gmdate('Y-m-d\TH:i:s\Z', $now ?? Clock::now()),
            'host' => PageLayout::host($url),
            'layout' => self::mask(PageLayout::of($url), 200),
        ] + self::language($r->html, $controls, $this->deny) + [
            'driver' => $replay ? 'replay' : $r->driver,
            'source' => in_array($source, ['published', 'learned', 'auto', 'llm'], true) ? $source : 'auto',
            'run' => $r->nonce !== null ? substr(hash('sha256', $r->nonce), 0, 16) : null,
            'kinds' => array_values(array_map('strval', $kinds)),
            'replay' => $replay,
            'n' => count($entries),
        ];
        // The click after which a barrier came up: the last one before the reveal stopped there.
        $barrierAt = null;
        foreach ($r->log as $i => $e) {
            if (($e['decision'] ?? '') === 'stopped' && in_array($e['reason'] ?? '', RevealResult::BARRIERS, true)) {
                for ($j = $i - 1; $j >= 0; $j--) {
                    if (($r->log[$j]['decision'] ?? '') === 'clicked') {
                        $barrierAt = $j;
                        break;
                    }
                }
                break;
            }
        }
        $fields = array_values(array_unique(array_map('strval', (array) ($page['fields'] ?? []))));
        $final = [];
        foreach ((array) ($page['final'] ?? []) as $type => $state) {
            $final[(string) $type] = $state === 'filled' ? 'filled' : 'not';
        }
        $out = [];
        foreach ($entries as $i => $e) {
            $clicked = ($e['decision'] ?? '') === 'clicked';
            $control = $controls[$i];
            $reason = $clicked ? null : $this->reason($e, $control);
            $class = match (true) {
                !$clicked => 'skipped',
                $replay => 'replay',
                $r->left => 'navigated_away',
                $barrierAt !== null && ($logIndex[$i] ?? null) === $barrierAt => 'barrier',
                ($page['read'] ?? true) === false => 'unread',
                !empty($e['changed']) && $fields !== [] => 'field_revealed',
                !empty($e['changed']) => 'changed',
                default => 'nothing',
            };
            $out[] = $context + [
                'i' => $i,
                'control' => $control,
                'decision' => $clicked ? 'clicked' : 'skipped',
                'reason' => $reason,
                'outcome' => [
                    'class' => $class,
                    'changed' => $clicked ? !empty($e['changed']) : null,
                    'fields' => $replay ? null : $fields,
                    'navigated_away' => $r->left,
                    'barrier' => $class === 'barrier' ? $r->barrier : null,
                    'page_barrier' => $r->barrier,
                    'captured' => count($r->captured),
                    'final' => $replay ? null : $final,
                ],
            ];
        }
        return $out;
    }

    /** One control's features as the script gave them, safe to keep. @param array<string,mixed> $e @return array<string,mixed> */
    private function control(array $e): array
    {
        $f = is_array($e['f'] ?? null) ? $e['f'] : [];
        $label = [];
        foreach (self::LABEL_PARTS as $p) {
            $label[$p] = self::mask($f[$p] ?? '', self::LABEL_CHARS, $this->known);
        }
        $data = [];
        foreach (array_slice(array_values((array) ($f['data'] ?? [])), 0, self::DATA_NAMES) as $n) {
            if (is_string($n) && ($n = self::mask(strtolower($n), 40)) !== '') {
                $data[] = $n;
            }
        }
        $values = [];
        foreach ((array) ($f['dv'] ?? []) as $n => $v) {
            if (count($values) < self::DATA_VALUES && is_string($v) && preg_match('/^[a-z][a-z_-]{0,19}$/', $v) === 1 && in_array(self::mask(strtolower((string) $n), 40), $data, true)) {
                $values[self::mask(strtolower((string) $n), 40)] = $v;
            }
        }
        $pick = static fn(mixed $v, array $allowed, string $else): string => is_string($v) && in_array($v, $allowed, true) ? $v : $else;
        return [
            'tag' => self::word($f['tag'] ?? ''),
            'role' => self::word($f['role'] ?? ''),
            'type' => self::word($f['type'] ?? ''),
            'label' => $label,
            'data' => $data,
            'data_values' => (object) $values,
            'href' => $pick($f['href'] ?? null, self::HREF_KINDS, 'none'),
            'pos' => $pick($f['pos'] ?? null, self::POSITIONS, 'other'),
            'visible' => isset($f['vis']) ? (bool) $f['vis'] : null,
            'in_form' => isset($f['form']) ? (bool) $f['form'] : null,
            'shadow' => $pick($f['shadow'] ?? null, self::SHADOWS, 'none'),
            'near' => self::mask($f['near'] ?? '', self::NEAR_CHARS, $this->known),
            'path' => self::mask($e['path'] ?? '', 200),
            'kind' => is_string($e['kind'] ?? null) ? self::word($e['kind']) : null,
            'phrase' => is_string($e['phrase'] ?? null) ? self::mask($e['phrase'], 80) : null,
            'deny' => null,
        ];
    }

    /** Why a control was skipped; a denied one names its deny category (denied:login, ...). @param array<string,mixed> $control */
    private function reason(array $e, array &$control): string
    {
        $reason = self::word($e['reason'] ?? '') ?: 'unknown';
        if ($reason !== 'denied') {
            return $reason;
        }
        $category = $this->denyCategory($control);
        $control['deny'] = $category;
        return 'denied:' . ($category ?? 'unknown');
    }

    /** The deny category a control's label (or, but for label-only ones, its data-* parts) holds. */
    private function denyCategory(array $control): ?string
    {
        $read = array_values(array_filter($control['label']));
        $data = array_merge($control['data'], array_values((array) $control['data_values']));
        foreach ($this->deny as $cat => $byLanguage) {
            $parts = in_array($cat, $this->labelOnly, true) ? $read : array_merge($read, $data);
            foreach ($byLanguage as $words) {
                foreach ($parts as $p) {
                    if (RevealVocabulary::firstIn((string) $p, $words) !== null) {
                        return $cat;
                    }
                }
            }
        }
        return null;
    }

    /**
     * The page's language: its <html lang> (primary subtag), else the deny-list language whose
     * words its controls' labels hold most (two at least), else null.
     *
     * @param list<array<string,mixed>> $controls
     * @return array{lang: ?string, lang_from: ?string}
     */
    private static function language(string $html, array $controls, array $deny): array
    {
        if (preg_match('/<html\b[^>]*?\blang\s*=\s*["\']?([A-Za-z]{2,3})\b/i', $html, $m) === 1) {
            return ['lang' => strtolower($m[1]), 'lang_from' => 'html'];
        }
        $text = '';
        foreach ($controls as $c) {
            $text .= ' ' . implode(' ', $c['label']) . ' ' . $c['near'];
        }
        if (preg_match_all('/\p{Arabic}/u', $text) > 10) {
            return ['lang' => 'ar', 'lang_from' => 'detected'];
        }
        $scores = [];
        foreach ($deny as $byLanguage) {
            foreach ($byLanguage as $lang => $words) {
                foreach ($words as $w) {
                    if (RevealVocabulary::contains($text, $w)) {
                        $scores[$lang][$w] = true;
                    }
                }
            }
        }
        $scores = array_map('count', $scores);
        arsort($scores);
        $best = array_key_first($scores);
        return $best !== null && $scores[$best] >= 2 ? ['lang' => (string) $best, 'lang_from' => 'detected'] : ['lang' => null, 'lang_from' => null];
    }

    /** A short token (tag, role, reason): lower-case letters, digits, - _ : only. */
    private static function word(mixed $v): string
    {
        return is_string($v) ? substr((string) preg_replace('/[^a-z0-9_:-]/', '', strtolower($v)), 0, 40) : '';
    }
}
