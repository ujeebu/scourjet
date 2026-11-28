<?php
namespace Taphra;

/**
 * Per-request correlation ID holder.
 *
 * A unique ID is generated lazily on first access and remains stable for the
 * entire PHP request lifecycle. `RequestIdMiddleware` overrides it with the
 * value from the incoming `X-Request-ID` header (when present) so that IDs
 * propagated by upstream proxies or API gateways are preserved end-to-end.
 *
 * The ID is automatically included in every log entry written through
 * `AbstractLogger::prepareLine()` as the `rid` field, so all log lines for
 * one request share the same value regardless of which service emitted them.
 *
 * ## Without middleware (FrontController / CLI)
 *
 *   // A 16-hex-character ID is auto-generated on first log write.
 *   // No configuration needed.
 *   $this->log('Starting import');   // rid: "a3f1b2c4d5e6f7a8"
 *
 * ## With RequestIdMiddleware (PSR-15 pipeline)
 *
 *   // Incoming X-Request-ID header is adopted, or a fresh one is generated.
 *   // The same ID is echoed back in the response header.
 *   $pipeline->pipe(new RequestIdMiddleware());
 *
 * ## Reading the current ID
 *
 *   $id = RequestId::get();   // safe to call from anywhere
 *
 * ## Resetting between requests (FrankenPHP worker mode)
 *
 *   RequestId::reset();   // call at the top of the worker's per-request loop
 */
class RequestId
{
    /** @var string  Current request ID; empty = not yet generated. */
    private static $id = '';

    /**
     * Return the current request ID, generating one if none has been set.
     *
     * The generated ID is a 16-character lowercase hex string (8 random bytes),
     * short enough to include in every log line without bloating output.
     *
     * @return string
     */
    public static function get(): string
    {
        if (self::$id === '') {
            self::$id = bin2hex(random_bytes(8));
        }
        return self::$id;
    }

    /**
     * Set the request ID explicitly.
     *
     * Called by `RequestIdMiddleware` to adopt an upstream-provided ID or to
     * record a freshly generated one before the request begins processing.
     *
     * @param string $id
     */
    public static function set(string $id): void
    {
        self::$id = $id;
    }

    /**
     * Clear the stored ID.
     *
     * Required when running under FrankenPHP worker mode so that each request
     * starts with a fresh ID rather than inheriting the previous one.
     * Call `RequestId::reset()` at the top of the per-request loop in
     * `app/Static/frankenphp-worker.php`.
     */
    public static function reset(): void
    {
        self::$id = '';
    }
}
