<?php
namespace App\Lib\Harvester\Llm;

use App\Lib\Account\AiRefused;
use Taphra\Ai\{AiException, AiRateLimitException};

/**
 * A failure that is the AI provider's, whatever page was read, and of which kind (kind()):
 * - REFUSED: it refused ScourJet's key, or cannot bill the account behind it (AiRefused; a self-hosted key's refusal, which
 *   Taphra's client says as "AI provider error (HTTP 401): ...", read by the same rule: AiRefused::refuses);
 * - RATE_LIMIT: a rate limit, after the client's own retries (AiRateLimitException);
 * - OUTAGE: it did not answer (an answer of 5xx or 529, one that is no JSON with such a status, overloaded, no connection, a
 *   timeout).
 * A refusal and a rate limit are the provider's for everyone: never counted against the source read. An outage may be the
 * page's own (a long page that always times out, content that makes the provider fail): it is counted against the source
 * once the pass shows the provider served it otherwise (served(): Discoverer::settleAiFailures, Enrich\TargetedReader).
 * Only the AI layer's own failures (AiException, or a replay of one) are looked at: a page fetch's timeout or 503, a search
 * provider's rate limit, are the source's or another provider's, as before.
 */
final class AiProviderFailure
{
    public const REFUSED = 'refused';
    public const RATE_LIMIT = 'rate_limit';
    public const OUTAGE = 'outage';

    /**
     * Words of a source's stored last error that say the AI provider could not serve (matched without regard to case):
     * the error texts ScourJet's AI clients wrote for it before it was told apart (prod, 2026-12-10: "LLM extraction failed
     * after a retry: AI provider error: Your credit balance is too low ...").
     */
    public const SAID = ['AI provider error', 'AI provider refused', 'credit balance is too low', 'Rate limit exceeded'];

    /** How deep the causes of a failure are looked through. */
    private const DEPTH = 8;

    /** The provider-side failures the read paths met in this process (note()), and the last one's words. */
    private static int $noted = 0;
    private static string $lastNoted = '';
    /** The AI calls the provider answered in this process (noteServed()), and their count when the last failure was noted. */
    private static int $served = 0;
    private static int $servedAtLastNote = 0;

    /** The failure among $e and its causes (getPrevious) that is the AI provider's, or null. */
    public static function of(\Throwable $e): ?\Throwable
    {
        for ($x = $e, $i = 0; $x !== null && $i < self::DEPTH; $x = $x->getPrevious(), $i++) {
            if (self::kind($x) !== null) { return $x; }
        }
        return null;
    }

    /** Whether a provider-side failure (of()) is the provider's for everyone, whatever else it served: a refusal or a rate limit. */
    public static function excused(\Throwable $cause): bool
    {
        return in_array(self::kind($cause), [self::REFUSED, self::RATE_LIMIT], true);
    }

    /** Whether a source's stored last error says, in SAID's words, that the AI provider could not serve. */
    public static function said(string $error): bool
    {
        $error = strtolower($error);
        foreach (self::SAID as $w) {
            if (str_contains($error, strtolower($w))) { return true; }
        }
        return false;
    }

    /** The kind of provider-side failure $e is (REFUSED, RATE_LIMIT, OUTAGE), or null when it is none (its causes are not looked at). */
    public static function kind(\Throwable $e): ?string
    {
        if ($e instanceof AiRefused) { return self::REFUSED; }
        if ($e instanceof AiRateLimitException) { return self::RATE_LIMIT; }
        // A replay fails as the run failed: the class it recorded decides, as the live failure's did.
        $class = $e instanceof LlmReplayedError ? $e->recordedClass : $e::class;
        if ($class === '' || !is_a($class, AiException::class, true)) { return null; }
        if (is_a($class, AiRefused::class, true)) { return self::REFUSED; }
        if (is_a($class, AiRateLimitException::class, true)) { return self::RATE_LIMIT; }
        $m = $e->getMessage();
        // Taphra's client (self-hosted) says the provider's answer as "AI provider error (HTTP 401): invalid x-api-key".
        if (preg_match('/^AI provider error \(HTTP (\d{3})\): (.*)$/s', $m, $x)) {
            $status = (int) $x[1];
            if (AiRefused::refuses($status, $x[2])) { return self::REFUSED; }
            return $status >= 500 ? self::OUTAGE : null;
        }
        if (preg_match('/^cURL (error|could not start)|\(status 5\d\d\)|overloaded/i', $m)) { return self::OUTAGE; }
        return AiRefused::saysBilling($m) ? self::REFUSED : null;
    }

    /**
     * A read path met $cause (of()): counted for the process, so a pass tells how often the AI provider failed it against how
     * often it served it (CampaignOrchestrator reads both before and after it: Pass\PassFinalizer). The discovery reads
     * (Discoverer, once per source a pass) and the rows' own pages (Enrich\TargetedReader) note theirs.
     */
    public static function note(\Throwable $cause): void
    {
        self::$noted++;
        self::$lastNoted = mb_substr($cause->getMessage(), 0, 300);
        self::$servedAtLastNote = self::$served;
    }

    /** The AI client answered a call (Llm\TaphraLlm): the provider served this process. */
    public static function noteServed(): void
    {
        self::$served++;
    }

    /** How many provider-side failures were noted in this process. */
    public static function noted(): int
    {
        return self::$noted;
    }

    /** How many AI calls the provider answered in this process. */
    public static function served(): int
    {
        return self::$served;
    }

    /** Whether the provider answered a call since the last failure was noted (since the process began when none was). */
    public static function servedSinceLastFailure(): bool
    {
        return self::$served > self::$servedAtLastNote;
    }

    /** The words of the last noted failure ('' when none). */
    public static function lastNoted(): string
    {
        return self::$lastNoted;
    }

    /** Tests only: the process's counts back to none. */
    public static function reset(): void
    {
        self::$noted = 0;
        self::$lastNoted = '';
        self::$served = 0;
        self::$servedAtLastNote = 0;
    }
}
