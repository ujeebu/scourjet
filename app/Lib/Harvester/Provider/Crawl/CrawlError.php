<?php
namespace App\Lib\Harvester\Provider\Crawl;

/**
 * A crawl call that did not give what was asked, by kind:
 *
 * - NO_ACCESS: the account cannot use crawl jobs (403 from the gateway, or a plain 404 on the
 *   account's own routes). Recorded once (CrawlAccess) and never sent again within its recheck time.
 * - BUSY: 429, the account already runs its 2 crawl jobs, or the API's rate limit. `retryAfter`
 *   is the server's Retry-After (seconds). Nothing was started; the same request may be sent later.
 * - REFUSED: 400, the body was refused (an unknown field, a limit out of range). The same body
 *   always gets the same answer, so it is never retried.
 * - GONE: 404 on a job's own route: the job is unknown to this account or past its retention.
 * - EXPIRED: a page's content link is past its time (content_expired, or the signed link refused).
 * - UNAVAILABLE: no answer, a 5xx, or an answer that is not the documented shape. Transient.
 *
 * Messages name the route and the API's own error text only, never a key or a signed link.
 */
final class CrawlError extends \RuntimeException
{
    public const NO_ACCESS = 'no_access';
    public const BUSY = 'busy';
    public const REFUSED = 'refused';
    public const GONE = 'gone';
    public const EXPIRED = 'expired';
    public const UNAVAILABLE = 'unavailable';

    public function __construct(
        public readonly string $kind,
        string $message,
        public readonly int $httpStatus = 0,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }
}
