<?php
namespace Taphra\Billing;

/**
 * Shared base for all billing providers.
 *
 * Provides:
 *   - Config access helpers
 *   - Logging (appends to app/tmp/Log/billing.log when APP_TMP_PATH is defined)
 *   - cURL wrapper with timeout + error normalisation
 *   - Webhook replay protection: claimWebhookEvent() / releaseWebhookEvent()
 *
 * Concrete providers extend this and implement BillingProviderInterface.
 */
abstract class AbstractBillingProvider implements BillingProviderInterface
{
    protected array $config;

    /** @var \Psr\SimpleCache\CacheInterface|null  Cache for seen webhook event ids (set with setWebhookCache()). */
    private ?object $webhookCache = null;

    /** @var array<string, int>  In-process fallback store for seen webhook event ids: key => expiry time. */
    private array $seenWebhookEvents = [];

    /** @var array<string, array{token: string, expires: int}>  Claims this provider made: key => its token, so release only touches its own. */
    private array $ownWebhookClaims = [];

    /** Keep the provider's config block from billing.yml (secret keys, timeout and so on). */
    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    // ── Webhook replay protection ─────────────────────────────────────────────

    /**
     * Use this PSR-16 cache to remember the webhook event ids already
     * accepted, so a captured webhook request cannot be replayed.
     *
     * Without one, the framework cache is used when the Taphra framework is
     * installed, otherwise ids are remembered in memory for the life of the
     * PHP process only (which does not protect across requests under PHP-FPM).
     */
    public function setWebhookCache(?\Psr\SimpleCache\CacheInterface $cache): static
    {
        $this->webhookCache = $cache;
        return $this;
    }

    /**
     * Record a webhook event id as accepted.
     *
     * Returns false when the same id was already accepted within $ttl
     * seconds (a replay or a duplicate delivery), true otherwise. The claim
     * is one atomic step when the cache implements
     * Taphra\Cache\AddIfAbsentInterface (the framework's cachers and its
     * default adapter do), so of two copies of an event arriving together only
     * one is accepted. With another PSR-16 cache it falls back to get() then
     * set(), which two parallel copies can both pass.
     *
     * Fails closed: when the cache cannot record the claim, the event is not
     * accepted and a \RuntimeException is thrown (not a BillingException, so
     * the webhook endpoint answers 500 and the provider delivers it again).
     * Without any cache, ids are kept in this process only.
     *
     * @throws \RuntimeException When the cache fails.
     */
    public function claimWebhookEvent(string $eventId, int $ttl): bool
    {
        $key   = $this->webhookEventKey($eventId);
        $cache = $this->resolveWebhookCache();
        $now   = time();
        foreach ($this->ownWebhookClaims as $k => $claim) {
            if ($claim['expires'] <= $now) {
                unset($this->ownWebhookClaims[$k]);
            }
        }

        if ($cache !== null) {
            $token = bin2hex(random_bytes(16));
            try {
                $claimed = $cache instanceof \Taphra\Cache\AddIfAbsentInterface
                    ? $cache->add($key, $token, max(1, $ttl))
                    : ($cache->get($key) === null && $cache->set($key, $token, max(1, $ttl)) !== false);
                // add() is also false when the store failed: only a value
                // under the key means another delivery holds the claim.
                if (!$claimed && $cache->get($key) === null) {
                    throw new \RuntimeException('the cache did not store the claim');
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    "Webhook event {$eventId} was not accepted: it could not be recorded as received ("
                    . $e->getMessage() . '). The provider will deliver it again.',
                    0,
                    $e
                );
            }
            if ($claimed) {
                $this->ownWebhookClaims[$key] = ['token' => $token, 'expires' => $now + max(1, $ttl)];
            }
            return $claimed;
        }

        foreach ($this->seenWebhookEvents as $k => $expires) {
            if ($expires <= $now) {
                unset($this->seenWebhookEvents[$k]);
            }
        }
        if (isset($this->seenWebhookEvents[$key])) {
            return false;
        }
        $this->seenWebhookEvents[$key] = $now + $ttl;
        $this->ownWebhookClaims[$key]  = ['token' => '', 'expires' => $now + $ttl];
        return true;
    }

    /**
     * Forget an accepted webhook event id, so the provider's retry of the
     * same event is accepted. Call it when handling the event failed.
     *
     * Only a claim this provider made is released, and only while the cache
     * still holds that claim: a claim that expired and was taken by another
     * delivery is left alone. The check and the delete are one atomic step
     * when the cache implements Taphra\Cache\CompareAndDeleteInterface (the
     * framework's cachers and its default adapter do; a custom cacher that
     * does not override deleteIfEquals() keeps the claim until it expires).
     * With another PSR-16 cache they are a get() then a delete(): a handler
     * that fails after its claim expired could, in the moment between them,
     * remove the claim of a newer delivery of the same event.
     */
    public function releaseWebhookEvent(string $eventId): void
    {
        $key   = $this->webhookEventKey($eventId);
        $claim = $this->ownWebhookClaims[$key] ?? null;
        if ($claim === null) {
            return;
        }
        unset($this->ownWebhookClaims[$key], $this->seenWebhookEvents[$key]);

        $cache = $this->resolveWebhookCache();
        if ($cache !== null && $claim['token'] !== '') {
            try {
                if ($cache instanceof \Taphra\Cache\CompareAndDeleteInterface) {
                    $cache->deleteIfEquals($key, $claim['token']);
                } elseif ($cache->get($key) === $claim['token']) {
                    $cache->delete($key);
                }
            } catch (\Throwable $e) {
                // Nothing more to do: the entry expires on its own.
            }
        }
    }

    /**
     * Cache key for a webhook event id: scoped to the provider name and hashed, so
     * any event id is safe to use as a key.
     */
    private function webhookEventKey(string $eventId): string
    {
        return 'billing_webhook_' . preg_replace('/[^A-Za-z0-9_.]/', '_', $this->getName())
            . '_' . hash('sha256', $eventId);
    }

    /**
     * @return \Psr\SimpleCache\CacheInterface|null
     */
    private function resolveWebhookCache(): ?object
    {
        if ($this->webhookCache !== null) {
            return $this->webhookCache;
        }
        // Inside the Taphra framework: its cache through the PSR-16 adapter.
        if (class_exists('Taphra\\Auth\\TaphraCacheAdapter') && class_exists('Taphra\\Cache\\Cache')) {
            $this->webhookCache = new \Taphra\Auth\TaphraCacheAdapter();
            return $this->webhookCache;
        }
        return null;
    }

    // ── Config helpers ────────────────────────────────────────────────────────

    protected function cfg(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    // ── HTTP helpers ──────────────────────────────────────────────────────────

    /**
     * Perform a GET request.  Returns decoded JSON array.
     *
     * @throws BillingException
     */
    protected function httpGet(string $url, array $headers = []): array
    {
        return $this->curlRequest('GET', $url, null, $headers);
    }

    /**
     * Perform a POST request with a JSON body.  Returns decoded JSON array.
     *
     * @throws BillingException
     */
    protected function httpPost(string $url, array $body, array $headers = []): array
    {
        return $this->curlRequest('POST', $url, $body, $headers);
    }

    /**
     * Perform a POST request with URL-encoded form data (e.g. Stripe's API style).
     *
     * @throws BillingException
     */
    protected function httpPostForm(string $url, array $body, array $headers = []): array
    {
        return $this->curlRequest('POST_FORM', $url, $body, $headers);
    }

    /**
     * Perform a DELETE request.  Returns decoded JSON array (may be empty).
     *
     * @throws BillingException
     */
    protected function httpDelete(string $url, array $headers = []): array
    {
        return $this->curlRequest('DELETE', $url, null, $headers);
    }

    /**
     * Send one HTTP request and return the decoded JSON body.
     *
     * $method is GET, DELETE, POST (JSON body) or POST_FORM (URL-encoded body).
     * The request carries one Content-Type: the one in $headers when there is
     * one, else application/x-www-form-urlencoded for POST_FORM and
     * application/json for the others. The timeout is the `timeout` config
     * value in seconds (30 by default).
     *
     * @throws BillingException  On a cURL error, a body that is not a JSON object
     *                           or array, or an HTTP status of 400 or more (through
     *                           handleErrorResponse()).
     */
    private function curlRequest(string $method, string $url, ?array $body, array $headers): array
    {
        $ch = curl_init($url);

        $allHeaders = $headers;
        if (!preg_grep('/^\s*content-type\s*:/i', $headers)) {
            $type = $method === 'POST_FORM' ? 'application/x-www-form-urlencoded' : 'application/json';
            array_unshift($allHeaders, 'Content-Type: ' . $type);
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => (int) ($this->config['timeout'] ?? 30),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => $allHeaders,
        ];

        match ($method) {
            'GET'       => $opts[CURLOPT_HTTPGET] = true,
            'DELETE'    => $opts[CURLOPT_CUSTOMREQUEST] = 'DELETE',
            'POST'      => $opts += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body)],
            'POST_FORM' => $opts += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($body ?? [])],
        };

        curl_setopt_array($ch, $opts);

        $responseBody = curl_exec($ch);
        $httpStatus   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError    = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            throw new BillingException("cURL error communicating with billing provider: $curlError");
        }

        $data = json_decode((string) $responseBody, true);
        if (!is_array($data)) {
            throw new BillingException(
                "Invalid JSON response from billing provider (HTTP $httpStatus): $responseBody"
            );
        }

        if ($httpStatus >= 400) {
            $this->handleErrorResponse($httpStatus, $data);
        }

        return $data;
    }

    /**
     * Convert a provider error response into a BillingException.
     * Override in concrete providers for provider-specific error shapes.
     *
     * @throws BillingException
     */
    protected function handleErrorResponse(int $status, array $data): never
    {
        $message = $data['error']['message'] ?? $data['message'] ?? "HTTP $status error from billing provider";
        $code    = $data['error']['code']    ?? $data['code']    ?? null;
        throw new BillingException($message, $code, $data, $status);
    }

    // ── Logging ───────────────────────────────────────────────────────────────

    protected function log(string $action, array $context = []): void
    {
        if (!defined('APP_TMP_PATH')) {
            return;
        }

        $entry = array_merge([
            'time'     => date('Y-m-d H:i:s'),
            'provider' => $this->getName(),
            'action'   => $action,
        ], $context);

        $logFile = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'Log' . DIRECTORY_SEPARATOR . 'billing.log';
        @file_put_contents($logFile, json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
    }

    // ── Default no-op implementations for optional capabilities ──────────────

    public function billingPortalUrl(string $customerId, string $returnUrl = ''): string
    {
        return '';
    }

    /**
     * No hosted checkout by default: returns an empty string. Providers that
     * support one override this.
     */
    public function checkoutUrl(string $customerId, string $planId, array $options = []): string
    {
        return '';
    }
}
