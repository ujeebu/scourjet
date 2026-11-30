<?php
namespace Taphra\Auth;

use Taphra\TaphraException;

/**
 * Stateless JWT authentication driver.
 *
 * Reads the Bearer token from the Authorization header on each request.
 * User data is encoded in the JWT payload — no server-side session is required.
 *
 * Requires firebase/php-jwt:
 *   composer require firebase/php-jwt
 *
 * Configuration:
 *   new JwtAuth([
 *       'secret'  => 'your-signing-secret',   // required
 *       'algo'    => 'HS256',                  // default HS256
 *       'ttl'     => 3600,                     // seconds, default 3600
 *       'header'  => 'Authorization',          // HTTP header name
 *   ])
 *
 * Only access tokens authenticate: a token whose token_use claim is not
 * "access" (a refresh token) is refused, as in JwtMiddleware.
 *
 * Issuing a token after credential verification:
 *   $driver = new JwtAuth(['secret' => $secret]);
 *   Auth::setDriver($driver);
 *   $token = $driver->issue(['id' => 42, 'role' => 'admin']);
 *   // Return $token to the client; client sends it as: Authorization: Bearer <token>
 *
 * ## OAuth / SAML
 *
 * After verifying an OAuth access token or SAML assertion externally,
 * call Auth::login() with the resolved user array — JwtAuth will issue
 * an internal JWT for the session, keeping the rest of your app unaware
 * of the upstream identity provider.
 */
class JwtAuth implements AuthInterface
{
    /** @var string Signing secret */
    private $secret;
    /** @var string JWT algorithm */
    private $algo;
    /** @var int Token lifetime in seconds */
    private $ttl;
    /** @var string HTTP header that carries the Bearer token */
    private $header;

    /** @var array|null Decoded user payload for the current request */
    private $currentUser = null;
    /** @var bool Whether the current token has been decoded */
    private $resolved = false;

    /**
     * @param array $config Keys: secret (required), algo, ttl, header.
     * @throws TaphraException If firebase/php-jwt is not installed.
     */
    public function __construct(array $config = [])
    {
        if (!class_exists('\\Firebase\\JWT\\JWT')) {
            throw new TaphraException(
                'JwtAuth requires firebase/php-jwt, which is not installed. Run: composer require firebase/php-jwt'
                . ' (or use Taphra\\Auth\\JwtMiddleware, which needs no extra package).'
            );
        }
        if (empty($config['secret'])) {
            throw new TaphraException('JwtAuth requires a signing secret (config key: secret).');
        }
        $this->secret = $config['secret'];
        $this->algo   = $config['algo']   ?? 'HS256';
        if (is_string($this->secret) && str_starts_with(strtoupper((string) $this->algo), 'HS')
            && strlen($this->secret) < Jwt::MIN_SECRET_BYTES) {
            throw new TaphraException(
                'JwtAuth: the ' . $this->algo . ' secret must be at least ' . Jwt::MIN_SECRET_BYTES . ' bytes long.'
            );
        }
        $this->ttl    = $config['ttl']    ?? 3600;
        $this->header = $config['header'] ?? 'Authorization';
    }

    /**
     * {@inheritdoc}
     *
     * Stores the user in the current request's resolved payload; does not
     * issue a token — call issue() explicitly to get a token string to
     * return to the client.
     */
    public function login(array $user): void
    {
        $this->currentUser = $user;
        $this->resolved    = true;
    }

    /**
     * {@inheritdoc}
     *
     * Revokes the current token via JwtRevocation so it cannot be reused after
     * logout, even before its natural expiry. Requires the token to have been
     * decoded for the current request (i.e. the user was authenticated).
     *
     * If no token has been decoded yet (e.g. logout called on an unauthenticated
     * request), the call is a safe no-op.
     */
    public function logout(): void
    {
        // Auto-revoke before clearing state so we still have jti + exp.
        $user = $this->user();
        if (!empty($user['jti']) && !empty($user['exp'])) {
            $ttl = max(0, (int) $user['exp'] - time());
            JwtRevocation::revoke($user['jti'], $ttl);
        }

        $this->currentUser = null;
        $this->resolved    = false;
    }

    /**
     * Forget the token decoded for the previous request. A long-running worker
     * keeps this driver between requests; without this, a request with no
     * token would still see the last request's user.
     */
    public function resetRequestState(): void
    {
        $this->currentUser = null;
        $this->resolved    = false;
    }

    /**
     * {@inheritdoc}
     */
    public function check(): bool
    {
        return $this->resolve() !== null;
    }

    /**
     * {@inheritdoc}
     */
    public function user(?string $field = null)
    {
        $data = $this->resolve();
        if ($data === null) {
            return null;
        }
        return $field !== null ? ($data[$field] ?? null) : $data;
    }

    /**
     * Issue a signed access token for $user and return the token string.
     *
     * The token carries token_use "access" unless $user sets token_use; only
     * access tokens authenticate (see Jwt::isAccessToken()).
     *
     * @param  array $user User payload to encode.
     * @return string      Signed JWT.
     */
    public function issue(array $user): string
    {
        $now     = time();
        $payload = array_merge([Jwt::USE_CLAIM => Jwt::ACCESS], $user, [
            'jti' => bin2hex(random_bytes(16)), // unique token ID — use for revocation blacklists
            'iat' => $now,
            'exp' => $now + $this->ttl,
        ]);
        return \Firebase\JWT\JWT::encode($payload, $this->secret, $this->algo);
    }

    // -------------------------------------------------------------------------

    /**
     * Decode and cache the Bearer token from the current request.
     *
     * @return array|null Decoded user payload or null on failure.
     */
    private function resolve(): ?array
    {
        if ($this->resolved) {
            return $this->currentUser;
        }
        $this->resolved = true;

        $token = $this->extractToken();
        if ($token === null) {
            return null;
        }

        try {
            $decoded = \Firebase\JWT\JWT::decode(
                $token,
                new \Firebase\JWT\Key($this->secret, $this->algo)
            );
            $payload = (array) $decoded;

            // A refresh token is only good at the refresh endpoint.
            if (!Jwt::isAccessToken($payload)) {
                $this->currentUser = null;
                return null;
            }

            // Reject revoked tokens (jti in revocation list)
            if (!empty($payload['jti']) && JwtRevocation::isRevoked($payload['jti'])) {
                $this->currentUser = null;
                return null;
            }

            // Remove time claims that are internal to the JWT spec.
            // 'jti' is kept so Auth::user('jti') is available for revocation calls.
            // 'exp' is kept so callers can compute the remaining TTL for revokeToken().
            unset($payload['iat'], $payload['nbf']);
            $this->currentUser = $payload;
        } catch (\Throwable $e) {
            $this->currentUser = null;
        }

        return $this->currentUser;
    }

    /**
     * Extract the raw token string from the Authorization header.
     *
     * @return string|null
     */
    private function extractToken(): ?string
    {
        $headerKey = 'HTTP_' . str_replace('-', '_', strtoupper($this->header));
        $value     = $_SERVER[$headerKey] ?? '';
        if (stripos($value, 'Bearer ') === 0) {
            return trim(substr($value, 7));
        }
        return null;
    }
}
