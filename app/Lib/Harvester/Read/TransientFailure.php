<?php

declare(strict_types=1);

namespace App\Lib\Harvester\Read;

/**
 * A page read that failed for a passing reason, worth one more try after a short pause (the parked read_retries): the site
 * did not answer the provider's fetch, the provider could not fetch the page and says no more ("The URL could not be
 * fetched" with no reason after it), the site answered 408 or 504, our call timed out, or its connection was reset or
 * answered nothing. Evidence: www.etenders.gov.ie failed in search 52a7da2e03f4deb1 with "the site did not answer" and read
 * with the same options later the same day.
 *
 * Never a failure a second call would only repeat or pay for again: a budget or spend refusal, a rate limit (ours or the
 * site's), a payment or key problem, a page that is not there (404, 410), a block, or our own error (a bad request, an
 * extraction, a test's transport). Read from the error's message, as Engine\Access\ReadError reads it.
 */
final class TransientFailure
{
    /** What is never retried, whatever else the message says. */
    private const NEVER = '/credit cap|does not fit the|spend guard|allowance|worst price|rate limit|\bHTTP (?:401|402|403|404|407|410|429|451)\b'
        . '|answered (?:400|401|402|403|404|407|410|429|451)\b|"error_code"\s*:\s*(?:401|402|403|404|407|410|429|451)\b|payment|insufficient|quota|not enough credits'
        . '|invalid (?:url|api key|key)|bot verification|captcha|blocked|no queued response|extraction failed|llm[_ ](?:budget|extraction)|ai provider error|not found/i';

    /** @var array<string, string> pattern => what it was, in plain words */
    private const PASSING = [
        '/the site did not answer/i' => 'the site did not answer',
        '/answered (?:408|504)\b/i' => 'the site did not answer in time',
        '/timed? ?out|timeout/i' => 'the read timed out',
        '/connection (?:was )?reset|recv failure|empty reply from server|connection refused|failed to connect|could not connect|broken pipe|ssl_error_syscall/i'
            => 'the connection was reset',
        '/could not be fetched(?!\s*:)/i' => 'the page could not be fetched',
    ];

    /** True when the failure is a passing one: one retry after a pause may read the page. */
    public static function is(string $message): bool
    {
        return self::said($message) !== null;
    }

    /** What the passing failure was, in plain words (null: not a passing one). */
    public static function said(string $message): ?string
    {
        // The addresses a message names (the call's, the page's) are no part of what happened.
        $message = (string) preg_replace('#https?://\S+#i', ' ', $message);
        if (trim($message) === '' || preg_match(self::NEVER, $message) === 1) { return null; }
        foreach (self::PASSING as $pattern => $said) {
            if (preg_match($pattern, $message) === 1) { return $said; }
        }
        return null;
    }
}
