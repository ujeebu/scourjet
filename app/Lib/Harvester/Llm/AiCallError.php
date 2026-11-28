<?php
namespace App\Lib\Harvester\Llm;

/**
 * An AI API's refusal or failure, by kind, as ScourJet's own clients read the answer (AiTransport): what a fallback does
 * with it (Settings\Routing's order, TaphraLlm):
 *  - AUTH (401, 403): the key is refused; that connection is not asked again in this process, the next one is;
 *  - INVALID (400, 404, 413, 422): the request itself is wrong (a model the endpoint lacks, a context too long): asking
 *    another connection the same request is no fix, so none is;
 *  - THROTTLED (429, after the bounded retries honouring Retry-After), SERVER (5xx), NETWORK (no connection): the next
 *    connection is asked;
 *  - TIMEOUT: no answer in time. The request may have reached the model and been billed: the next connection is asked, and
 *    the run log says the first one may have charged it too.
 * It extends Taphra's AiException, so every caller that catches the AI layer's errors catches it.
 */
final class AiCallError extends \Taphra\Ai\AiException
{
    public const AUTH = 'auth';
    public const INVALID = 'invalid';
    public const THROTTLED = 'throttled';
    public const SERVER = 'server';
    public const NETWORK = 'network';
    public const TIMEOUT = 'timeout';

    public function __construct(public readonly string $kind, string $message, public readonly int $status = 0)
    {
        parent::__construct($message);
    }

    /** The kind of an HTTP status an API answered with. */
    public static function kindOf(int $status): string
    {
        return match (true) {
            in_array($status, [401, 403], true) => self::AUTH,
            $status === 429 => self::THROTTLED,
            $status >= 500 => self::SERVER,
            default => self::INVALID,
        };
    }

    /** Whether the next connection of a role is asked after this. */
    public function hops(): bool
    {
        return $this->kind !== self::INVALID;
    }

    /** The kind of any error a call ended on: this class's own, else a transport's (null: an answer the model gave, unreadable). */
    public static function of(\Throwable $e): ?string
    {
        if ($e instanceof self) { return $e->kind; }
        if ($e instanceof \Taphra\Ai\AiRateLimitException) { return self::THROTTLED; }
        $m = $e->getMessage();
        if (str_starts_with($m, 'cURL error')) { return stripos($m, 'timed out') !== false ? self::TIMEOUT : self::NETWORK; }
        return null;
    }
}
