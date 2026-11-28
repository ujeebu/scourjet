<?php
namespace App\Lib\Harvester\Provider;

/**
 * A page or search provider's refusal or failure, by kind, as its adapter reads the answer: what a role's fallback chain
 * does with it (FallbackScrapeProvider, FallbackSerpProvider):
 *  - AUTH (the provider refused the key: 401, 403 from its API): that connection is left out for the rest of the pass, the
 *    next one is asked;
 *  - INVALID (the request itself is wrong: 400, 422, a search type it does not serve): final, never sent to another;
 *  - THROTTLED (429 past the transport's bounded retries), SERVER (5xx): the next one is asked;
 *  - TIMEOUT (no answer in time; the request may have been billed): the next one is asked, and the run's log says the first
 *    may have charged it too.
 * The target site's own answers (a page missing, a block) are not provider errors: the escalation reads them
 * (EscalatingScrapeProvider::siteAnswer). The built-in fetcher's own refusals (robots.txt) are Http\FetchRefused: final.
 */
final class ProviderError extends \RuntimeException
{
    public const AUTH = 'auth';
    public const INVALID = 'invalid';
    public const THROTTLED = 'throttled';
    public const SERVER = 'server';
    public const TIMEOUT = 'timeout';

    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }

    /** The kind of an HTTP status a provider's API answered with. */
    public static function ofStatus(int $status, string $message): self
    {
        $kind = match (true) {
            in_array($status, [401, 403], true) => self::AUTH,
            $status === 429 => self::THROTTLED,
            $status >= 500 || $status === 0 => self::SERVER,
            default => self::INVALID,
        };
        return new self($kind, $message);
    }

    /** The kind of any failure a chain member ended on: this class's, a transport's time-out, else null (asked as before). */
    public static function kindOf(\Throwable $e): ?string
    {
        if ($e instanceof self) { return $e->kind; }
        return preg_match('/timed out|timeout/i', $e->getMessage()) === 1 && str_contains($e->getMessage(), 'HTTP') ? self::TIMEOUT : null;
    }
}
