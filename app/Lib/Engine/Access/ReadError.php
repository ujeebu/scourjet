<?php

declare(strict_types=1);

namespace App\Lib\Engine\Access;

/**
 * A failed read, as plain technical facts (the planner's phase 1, step 2): why it failed, with which tool and in which access
 * context, read from the error the read left (a cursor's last error, a pass's last error per host). Nothing of the address or
 * the page is kept. A failure is the host's (it refused the read, it said the address does not exist, it throttled, it
 * failed, it timed out, it needs a login, its document cannot be read) or ours (our extraction failed, the pass's credit or
 * AI cap refused the read): only the host's are facts about the host (hostFact).
 */
final class ReadError
{
    public const BLOCKED = 'blocked';
    public const LOGIN_WALL = 'login_wall';
    public const NOT_FOUND = 'not_found';
    public const RATE_LIMITED = 'rate_limited';
    public const SERVER_ERROR = 'server_error';
    public const TIMEOUT = 'timeout';
    public const UNSUPPORTED = 'unsupported';
    /** The provider could not fetch the address and says no more (no status of the host's). */
    public const UNFETCHABLE = 'unfetchable';
    /**
     * The page is a JavaScript app that did not show its content: its read gave the app's chrome only (a language picker, a
     * cookie banner), also when read again with a wait (Harvester\Read\AppShell; the parked read_retries).
     */
    public const APP_SHELL = 'app_shell';
    /** A tool asked wrongly (a site search without a parameter it requires): ours. */
    public const BAD_REQUEST = 'bad_request';
    public const EXTRACTION_FAILED = 'extraction_failed';
    /**
     * An offline replay's frozen web holds no copy of the page (Test\Eval\Battery\Replay: no live read was recorded for it):
     * ours, never a fact about the host. The replay counts these reads apart.
     */
    public const NOT_HELD = 'not_held';
    /** The words a replay's refusal of a page it holds no copy of carries (FrozenTransport's answer). */
    public const NOT_HELD_SAID = 'not held: the frozen web of this offline replay holds no copy of this page';
    public const CREDIT_CAP = 'credit_cap';
    public const AI_BUDGET = 'ai_budget';
    public const OTHER = 'other';

    /** The reasons that say something about the host (the rest are ours: a bug, a cap). */
    public const HOST_REASONS = [self::BLOCKED, self::LOGIN_WALL, self::NOT_FOUND, self::RATE_LIMITED, self::SERVER_ERROR, self::TIMEOUT, self::UNSUPPORTED, self::UNFETCHABLE,
        self::APP_SHELL];

    /** The words the reader's error starts its app shell failure with (Harvester\Read\UjeebuPageReader). */
    public const APP_SHELL_SAID = 'app shell: the page is a JavaScript app that did not show its content';

    /**
     * @param string $reason one of the constants
     * @param string $tool markdown, scrape, recipe (a site recipe read the page), serp, or '' when the error does not say
     * @param string $access default, or advanced (the higher proxy tier was tried too)
     * @param ?int $status the HTTP status the host answered, when the error names one
     */
    private function __construct(
        public readonly string $reason,
        public readonly string $tool,
        public readonly string $access,
        public readonly ?int $status,
    ) {}

    /** The error's facts; null for an empty error (no failure). */
    public static function of(?string $error): ?self
    {
        $e = trim((string) $error);
        if ($e === '') { return null; }
        $l = mb_strtolower($e);
        // A walk that ended because its pages repeated is no failed read.
        if (str_contains($l, 'added nothing new')) { return null; }
        $status = null;
        if (preg_match('/(?:site answered|answered|status|http)\D{0,3}([1-5]\d\d)\b/', $l, $m) === 1) { $status = (int) $m[1]; }
        // The host's own answer comes first in the provider's error (the provider itself answers 400 for "could not be fetched").
        if (preg_match('/(?:site answered |"error_code":)(\d{3})/', $l, $m) === 1) { $status = (int) $m[1]; }
        $reason = match (true) {
            str_contains($l, 'property keys should match') || str_contains($l, 'extraction failed') => self::EXTRACTION_FAILED,
            str_contains($l, 'credit cap') || str_contains($l, 'does not fit the') => self::CREDIT_CAP,
            str_contains($l, 'ai budget') || str_contains($l, 'llm_budget') => self::AI_BUDGET,
            str_contains($l, 'missing required search param') => self::BAD_REQUEST,
            str_contains($l, 'app shell:') || str_contains($l, 'javascript app that did not show its content') => self::APP_SHELL,
            str_contains($l, self::NOT_HELD_SAID) => self::NOT_HELD,
            str_starts_with($l, 'not found') || $status === 404 || $status === 410 => self::NOT_FOUND,
            $status === 429 || str_contains($l, 'rate limit') => self::RATE_LIMITED,
            $status === 401 || str_contains($l, 'login') || str_contains($l, 'sign in') => self::LOGIN_WALL,
            $status === 403 || str_contains($l, 'blocked the read') || str_contains($l, 'anti-bot') || str_contains($l, 'captcha') || str_contains($l, 'access denied')
                || str_contains($l, 'bot verification') => self::BLOCKED,
            $status === 408 || str_contains($l, 'timed out') || str_contains($l, 'timeout') || str_contains($l, 'did not answer') => self::TIMEOUT,
            ($status !== null && $status >= 500) || str_contains($l, 'failed to fetch') => self::SERVER_ERROR,
            str_contains($l, 'unsupported') || str_contains($l, 'content type') => self::UNSUPPORTED,
            str_contains($l, 'could not be fetched') => self::UNFETCHABLE,
            default => self::OTHER,
        };
        $tool = match (true) {
            str_contains($l, 'recipe') => 'recipe',
            str_contains($l, '/scrape') => 'scrape',
            str_contains($l, '/markdown') => 'markdown',
            str_contains($l, '/serp') => 'serp',
            default => '',
        };
        $access = str_contains($l, 'higher proxy tier') || str_contains($l, 'proxy_type') || str_contains($l, 'advanced') ? 'advanced' : 'default';
        return new self($reason, $tool, $access, $status);
    }

    /** A reason in plain words, for the planner and the Log: its own name, but an app shell said as what it is. */
    public static function label(string $reason): string
    {
        return $reason === self::APP_SHELL ? 'a JavaScript app that did not show its content' : str_replace('_', ' ', $reason);
    }

    /** True when the failure is the host's (it refused, throttled, failed or has nothing there), not ours. */
    public function hostFact(): bool
    {
        return in_array($this->reason, self::HOST_REASONS, true);
    }
}
