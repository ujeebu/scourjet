<?php
namespace App\Lib\Harvester\Reveal;

/**
 * A page after its reveal: the page (HTML, carrying the script's results in #sj-reveal for the
 * reader), what was clicked or skipped and why, the same-origin JSON responses captured, the
 * credits and seconds spent, and the flags: `possible_premium_relay` (surcharge wording near a
 * clicked control or in what it revealed) and `barrier` (captcha, login, barrier_text: the
 * reveal stopped there).
 */
final class RevealResult
{
    /** The barriers a reveal stops at, whichever driver ran it. */
    public const BARRIERS = ['captcha', 'login', 'barrier_text'];

    /**
     * @param list<array<string,mixed>> $log per control: label, path, kind, decision (clicked|skipped|stopped), reason, changed, surcharge,
     *        f (the control's features for the training log: Training\ControlRecords)
     * @param list<array<string,mixed>> $captured per response: url, status, json|text, truncated
     * @param bool $complete the reveal ran to its end (its results came back with the page)
     */
    public function __construct(
        public readonly string $html,
        public readonly array $log,
        public readonly array $captured,
        public readonly int $credits,
        public readonly float $seconds,
        public readonly bool $possiblePremiumRelay,
        public readonly ?string $barrier,
        public readonly bool $complete,
        public readonly string $driver,
        /** The page came back without this reveal's marker: a click left it (navigated). It is not the row's page. */
        public readonly bool $left = false,
        /** The reveal's nonce (its marker's), when the driver used one. */
        public readonly ?string $nonce = null,
        /**
         * The controls the reveal considered but did not decide on, as the script described them
         * (candidates left at its end: invisible, disabled, max_clicks, timeout, barrier; other
         * clickable controls: unmatched), for the training log.
         *
         * @var list<array<string,mixed>>
         */
        public readonly array $others = [],
    ) {}

    /**
     * A page the reveal script ran in (custom_js, either way it was waited for), read through its
     * marker of $nonce (RevealScript::results): done is complete, there but not done is read but
     * not complete, none at all is a page a click left.
     */
    public static function ofScript(string $html, string $nonce, int $credits, float $seconds, string $driver): self
    {
        $r = RevealScript::results($html, $nonce);
        $flags = (array) ($r['flags'] ?? []);
        return new self($html, $r['log'] ?? [], $r['captured'] ?? [], $credits, $seconds,
            !empty($flags['possible_premium_relay']), is_string($flags['barrier'] ?? null) ? $flags['barrier'] : null,
            ($r['state'] ?? '') === 'done', $driver, $r === null, $nonce, $r['others'] ?? []);
    }

    /** This result with an earlier call's credits and seconds added (the page was tried another way first). */
    public function after(int $credits, float $seconds): self
    {
        return new self($this->html, $this->log, $this->captured, $this->credits + $credits, $this->seconds + $seconds, $this->possiblePremiumRelay,
            $this->barrier, $this->complete, $this->driver, $this->left, $this->nonce, $this->others);
    }

    /** Controls clicked that changed the page (or brought a response). */
    public function changed(): int
    {
        return count(array_filter($this->log, static fn(array $e): bool => ($e['decision'] ?? '') === 'clicked' && !empty($e['changed'])));
    }

    /** Controls clicked. */
    public function clicked(): int
    {
        return count(array_filter($this->log, static fn(array $e): bool => ($e['decision'] ?? '') === 'clicked'));
    }

    /**
     * The controls clicked that changed the page, as recipe clicks (a learned recipe repeats
     * them): each its short path with the phrase its label matched, or its path alone when that
     * names an id or an attribute; a control known by neither is left out.
     *
     * @return list<array{selector: string, text_pattern?: string}>
     */
    public function clickedControls(): array
    {
        $out = [];
        foreach ($this->log as $e) {
            if (($e['decision'] ?? '') !== 'clicked' || empty($e['changed']) || !is_string($e['path'] ?? null) || $e['path'] === '') {
                continue;
            }
            $phrase = is_string($e['phrase'] ?? null) && trim($e['phrase']) !== '' ? trim($e['phrase']) : null;
            if ($phrase !== null) {
                $out[$e['path'] . "\n" . $phrase] = ['selector' => $e['path'], 'text_pattern' => $phrase];
            } elseif (preg_match('/[#\[]/', $e['path']) === 1) {
                $out[$e['path']] = ['selector' => $e['path']];
            }
        }
        return array_values($out);
    }

    /** The text surcharge wording was found with, per clicked control that had some. @return list<string> */
    public function surchargeTexts(): array
    {
        $out = [];
        foreach ($this->log as $e) {
            if (!empty($e['surcharge']) && is_string($e['surcharge_text'] ?? null) && $e['surcharge_text'] !== '') {
                $out[] = $e['surcharge_text'];
            }
        }
        return $out;
    }

    /** What a run's notices and the report keep of it (no page). @return array<string,mixed> */
    public function summary(): array
    {
        return ['driver' => $this->driver, 'clicked' => $this->clicked(), 'changed' => $this->changed(), 'captured' => count($this->captured),
            'credits' => $this->credits, 'seconds' => round($this->seconds, 1), 'possible_premium_relay' => $this->possiblePremiumRelay,
            'barrier' => $this->barrier, 'complete' => $this->complete, 'left' => $this->left, 'surcharge_texts' => $this->surchargeTexts()];
    }
}
