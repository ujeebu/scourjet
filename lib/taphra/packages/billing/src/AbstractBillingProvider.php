<?php
namespace Taphra\Billing;

/**
 * Shared base for all billing providers.
 *
 * Provides:
 *   - Config access helpers
 *   - Logging (appends to app/tmp/Log/billing.log when APP_TMP_PATH is defined)
 *   - cURL wrapper with timeout + error normalisation
 *
 * Concrete providers extend this and implement BillingProviderInterface.
 */
abstract class AbstractBillingProvider implements BillingProviderInterface
{
    protected array $config;

    public function __construct(array $config = [])
    {
        $this->config = $config;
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

    private function curlRequest(string $method, string $url, ?array $body, array $headers): array
    {
        $ch = curl_init($url);

        $defaultHeaders = ['Content-Type: application/json'];
        $allHeaders     = array_merge($defaultHeaders, $headers);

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

    public function checkoutUrl(string $customerId, string $planId, array $options = []): string
    {
        return '';
    }
}
