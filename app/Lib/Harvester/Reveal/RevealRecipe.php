<?php
namespace App\Lib\Harvester\Reveal;

/**
 * How to reveal what a host's pages hide behind a user action: data, never code. Validated on
 * load (fromArray), whoever wrote it (a published site guide, the host knowledge, the reading
 * LLM): an invalid recipe or one that names a denied control (RevealVocabulary::denied) is
 * refused as a whole.
 *
 *     {kinds: [contact|expand|load_more], click: [{selector?, role?, text_pattern?}], wait_for?,
 *      capture_glob?, max_clicks, source: published|learned|auto, verified_at?, success_rate?}
 *
 * - `click`: the controls to click, in order; each names a text pattern (plain words, matched
 *   folded as whole words, never a regular expression) or a CSS selector with an id or an
 *   attribute, and optionally a role. A control named without a text pattern must still read as
 *   a reveal in the page (a phrase or a contact data attribute). Empty: the script auto-detects
 *   controls of `kinds` by their labels.
 * - `wait_for`: a CSS selector that shows the reveal is done (else any DOM change is waited for).
 * - `capture_glob`: the same-origin JSON responses kept (`*` any run of characters; runs of
 *   stars collapse, at most three).
 */
final class RevealRecipe
{
    public const SOURCES = ['published', 'learned', 'auto'];
    public const ROLES = ['button', 'link', 'tab', 'menuitem', 'switch', 'treeitem'];
    public const DEFAULT_MAX_CLICKS = 8;
    public const MAX_CLICKS = 12;
    private const MAX_SELECTOR = 200;
    private const MAX_TEXT = 80;
    /** A CSS selector of plain characters: no braces, semicolons, angle brackets or escapes. */
    private const SELECTOR = '/^[A-Za-z0-9\s\-_#.\[\]=:"\'()*>+~,^$|@]+$/';
    private const GLOB = '#^[A-Za-z0-9\-._~/:?=&%*+]+$#';
    /** Most stars a capture glob holds. */
    private const MAX_STARS = 3;

    /**
     * @param list<string> $kinds
     * @param list<array{selector?: string, role?: string, text_pattern?: string}> $click
     */
    private function __construct(
        public readonly array $kinds,
        public readonly array $click,
        public readonly ?string $waitFor,
        public readonly ?string $captureGlob,
        public readonly int $maxClicks,
        public readonly string $source,
        public readonly ?string $verifiedAt,
        public readonly ?float $successRate,
    ) {}

    /** A recipe that lets the script auto-detect controls of $kinds. @param list<string> $kinds */
    public static function auto(array $kinds): self
    {
        $kinds = array_values(array_intersect(RevealVocabulary::KINDS, $kinds)) ?: ['contact'];
        return new self($kinds, [], null, null, self::DEFAULT_MAX_CLICKS, 'auto', null, null);
    }

    /**
     * The recipe $a describes, validated.
     *
     * @throws \InvalidArgumentException naming every problem found
     */
    public static function fromArray(array $a, RevealVocabulary $vocabulary): self
    {
        $errors = [];
        $kinds = array_values(array_unique(array_map('strval', (array) ($a['kinds'] ?? ['contact']))));
        if ($kinds === [] || array_diff($kinds, RevealVocabulary::KINDS) !== []) {
            $errors[] = 'kinds must be a non-empty list of ' . implode(', ', RevealVocabulary::KINDS);
        }
        $click = [];
        $specs = $a['click'] ?? [];
        if (!is_array($specs) || !array_is_list($specs) || count($specs) > self::MAX_CLICKS) {
            $errors[] = 'click must be a list of at most ' . self::MAX_CLICKS . ' controls';
            $specs = [];
        }
        foreach ($specs as $i => $s) {
            if (!is_array($s)) {
                $errors[] = "click[$i] is not an object";
                continue;
            }
            $spec = [];
            if (isset($s['selector'])) {
                $e = self::selectorError($s['selector'], $vocabulary);
                if ($e === null) {
                    $spec['selector'] = trim((string) $s['selector']);
                } else {
                    $errors[] = "click[$i].selector $e";
                }
            }
            if (isset($s['role'])) {
                if (in_array($s['role'], self::ROLES, true)) {
                    $spec['role'] = (string) $s['role'];
                } else {
                    $errors[] = "click[$i].role must be one of " . implode(', ', self::ROLES);
                }
            }
            if (isset($s['text_pattern'])) {
                $t = is_string($s['text_pattern']) ? trim($s['text_pattern']) : '';
                $folded = RevealVocabulary::fold($t);
                if ($t === '' || mb_strlen($t) > self::MAX_TEXT || $folded === '') {
                    $errors[] = "click[$i].text_pattern must be plain words of at most " . self::MAX_TEXT . ' characters';
                } elseif (($d = $vocabulary->denied($t)) !== null) {
                    $errors[] = "click[$i].text_pattern names a denied control ($d)";
                } elseif (in_array($folded, $vocabulary->generic, true) || mb_strlen($folded) < 3) {
                    // A word that names any control (ok, yes, show, more...) names none in particular.
                    $errors[] = "click[$i].text_pattern '$t' is too generic to name one control";
                } else {
                    $spec['text_pattern'] = $t;
                }
            }
            // A control is named by its words, or by a selector precise enough to be its own (an id
            // or an attribute): a role or a class alone may name any control.
            if (!isset($s['text_pattern']) && !(isset($s['selector']) && preg_match('/[#\[]/', (string) $s['selector']) === 1)) {
                $errors[] = "click[$i] needs a text_pattern, or a selector with an id or an attribute";
            }
            $click[] = $spec;
        }
        $waitFor = null;
        if (isset($a['wait_for']) && $a['wait_for'] !== '') {
            $e = self::selectorError($a['wait_for'], $vocabulary, false);
            if ($e === null) {
                $waitFor = trim((string) $a['wait_for']);
            } else {
                $errors[] = "wait_for $e";
            }
        }
        $glob = null;
        if (isset($a['capture_glob']) && $a['capture_glob'] !== '') {
            // Runs of stars are one star, and a glob holds at most MAX_STARS of them.
            $g = is_string($a['capture_glob']) ? (string) preg_replace('/\*+/', '*', trim($a['capture_glob'])) : '';
            if ($g !== '' && strlen($g) <= self::MAX_SELECTOR && preg_match(self::GLOB, $g) === 1 && substr_count($g, '*') <= self::MAX_STARS) {
                $glob = $g;
            } else {
                $errors[] = 'capture_glob must be a url or path glob of plain characters';
            }
        }
        $max = $a['max_clicks'] ?? self::DEFAULT_MAX_CLICKS;
        $intLike = is_int($max) || (is_string($max) && ctype_digit($max));
        if (!$intLike || (int) $max < 1 || (int) $max > self::MAX_CLICKS) {
            $errors[] = 'max_clicks must be 1 to ' . self::MAX_CLICKS;
        }
        $source = (string) ($a['source'] ?? 'auto');
        if (!in_array($source, self::SOURCES, true)) {
            $errors[] = 'source must be one of ' . implode(', ', self::SOURCES);
        }
        $rate = $a['success_rate'] ?? null;
        if ($rate !== null && (!is_numeric($rate) || (float) $rate < 0 || (float) $rate > 1)) {
            $errors[] = 'success_rate must be 0 to 1';
        }
        if ($errors !== []) {
            throw new \InvalidArgumentException('invalid reveal recipe: ' . implode('; ', $errors));
        }
        return new self($kinds, $click, $waitFor, $glob, (int) $max, $source,
            is_string($a['verified_at'] ?? null) ? $a['verified_at'] : null, $rate === null ? null : (float) $rate);
    }

    /** The recipe, or null when it is not valid. */
    public static function tryFrom(mixed $a, RevealVocabulary $vocabulary): ?self
    {
        if (!is_array($a)) {
            return null;
        }
        try {
            return self::fromArray($a, $vocabulary);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** The same recipe from another source, verified now with $rate. */
    public function verified(string $source, string $at, ?float $rate): self
    {
        return new self($this->kinds, $this->click, $this->waitFor, $this->captureGlob, $this->maxClicks, $source, $at, $rate);
    }

    /** True when the script auto-detects the controls (no clicks named). */
    public function isAuto(): bool
    {
        return $this->click === [];
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return array_filter([
            'kinds' => $this->kinds,
            'click' => $this->click,
            'wait_for' => $this->waitFor,
            'capture_glob' => $this->captureGlob,
            'max_clicks' => $this->maxClicks,
            'source' => $this->source,
            'verified_at' => $this->verifiedAt,
            'success_rate' => $this->successRate,
        ], static fn($v): bool => $v !== null);
    }

    /** What the reveal script takes (data only). @return array<string,mixed> */
    public function scriptConfig(): array
    {
        return ['kinds' => $this->kinds, 'click' => $this->click, 'wait_for' => $this->waitFor, 'capture_glob' => $this->captureGlob,
            'max_clicks' => $this->maxClicks];
    }

    private static function selectorError(mixed $s, RevealVocabulary $vocabulary, bool $deny = true): ?string
    {
        $s = is_string($s) ? trim($s) : '';
        if ($s === '' || strlen($s) > self::MAX_SELECTOR || preg_match(self::SELECTOR, $s) !== 1 || stripos($s, 'javascript') !== false) {
            return 'must be a plain CSS selector of at most ' . self::MAX_SELECTOR . ' characters';
        }
        if ($deny && ($d = $vocabulary->denied($s)) !== null) {
            return "names a denied control ($d)";
        }
        return null;
    }
}
