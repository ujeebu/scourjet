<?php
namespace App\Lib\Local;

/**
 * The first-run setup's state machine and the one local admin's password, in <storage>/meta/setup.json (mode 600), read
 * and changed under an exclusive lock (PrivateFile::update):
 *
 *  - uninitialized: no setup session. Every page sends to /setup. `scourjet setup:token` mints a token (32 random bytes;
 *    only its SHA-256 is stored), which lasts 60 minutes and locks after 5 wrong tries.
 *  - in-progress: the token was redeemed, once, atomically: it is gone and a setup session (its id kept hashed) lasts 60
 *    minutes. Minting a new token revokes it, and the token before (a browser closed mid-setup: a new token resumes).
 *  - initialized: the admin password is saved. complete() does it in one locked step: the hash
 *    (password_hash PASSWORD_ARGON2ID), the state, the end of the setup session and of any token. Nothing reopens setup:
 *    mint() throws SetupClosed, /setup is not found, and recovery is the CLI's `scourjet password` (changePassword).
 *
 * A file that exists but cannot be read throws, so the gate fails closed (503) rather than offering setup again.
 */
final class SetupState
{
    public const UNINITIALIZED = 'uninitialized';
    public const IN_PROGRESS = 'in-progress';
    public const INITIALIZED = 'initialized';

    public const TOKEN_TTL = 3600;
    public const SESSION_TTL = 3600;
    public const MAX_TRIES = 5;
    public const MIN_PASSWORD = 12;
    public const MAX_PASSWORD = 1024;

    public function __construct(private readonly string $metaDir) {}

    public static function app(): self
    {
        return new self(LocalConfig::metaDir());
    }

    public function file(): string
    {
        return $this->metaDir . '/setup.json';
    }

    /** @return array<string,mixed> */
    private function read(): array
    {
        return self::shape(PrivateFile::readJson($this->file()));
    }

    /** @param array<mixed> $d @return array<string,mixed> */
    private static function shape(array $d): array
    {
        return [
            'v' => 1,
            'state' => in_array($d['state'] ?? null, [self::UNINITIALIZED, self::IN_PROGRESS, self::INITIALIZED], true) ? $d['state'] : self::UNINITIALIZED,
            'token' => is_array($d['token'] ?? null) ? $d['token'] : null,
            'setup' => is_array($d['setup'] ?? null) ? $d['setup'] : null,
            'admin' => is_array($d['admin'] ?? null) ? $d['admin'] : null,
            'initialized_at' => $d['initialized_at'] ?? null,
        ];
    }

    /** The stored state (a setup session that ran out still reads in-progress: setupSessionValid() checks its time). */
    public function state(): string
    {
        return $this->read()['state'];
    }

    public function initialized(): bool
    {
        return $this->read()['state'] === self::INITIALIZED;
    }

    /** A new setup token (revoking the old one and any setup session). @throws SetupClosed once initialized */
    public function mint(int $now): string
    {
        $token = 'sjs_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        PrivateFile::update($this->file(), static function (array $d) use ($token, $now): array {
            $d = self::shape($d);
            if ($d['state'] === self::INITIALIZED) { throw new SetupClosed(); }
            $d['token'] = ['hash' => hash('sha256', $token), 'expires' => $now + self::TOKEN_TTL, 'tries' => 0];
            $d['setup'] = null;
            $d['state'] = self::UNINITIALIZED;
            return $d;
        });
        return $token;
    }

    /**
     * Consumes the token and opens a setup session, atomically: two redemptions at once, one wins.
     * @return array{ok: true, sid: string, expires: int}|array{ok: false, why: string} why: initialized, none, expired,
     *         locked or wrong
     */
    public function redeem(string $token, int $now): array
    {
        $out = ['ok' => false, 'why' => 'none'];
        $sid = SignedCookie::newSid();
        try {
            PrivateFile::update($this->file(), static function (array $d) use ($token, $now, $sid, &$out): array {
                $d = self::shape($d);
                $t = $d['token'];
                if ($d['state'] === self::INITIALIZED) { $out = ['ok' => false, 'why' => 'initialized']; throw new NoChange(); }
                if ($t === null) { $out = ['ok' => false, 'why' => 'none']; throw new NoChange(); }
                if ((int) $t['tries'] >= self::MAX_TRIES) { $out = ['ok' => false, 'why' => 'locked']; throw new NoChange(); }
                if ((int) $t['expires'] <= $now) { $out = ['ok' => false, 'why' => 'expired']; throw new NoChange(); }
                if (!hash_equals((string) $t['hash'], hash('sha256', $token))) {
                    $d['token']['tries'] = (int) $t['tries'] + 1;
                    $out = ['ok' => false, 'why' => $d['token']['tries'] >= self::MAX_TRIES ? 'locked' : 'wrong'];
                    return $d;
                }
                $d['token'] = null;
                $d['setup'] = ['sid' => hash('sha256', $sid), 'expires' => $now + self::SESSION_TTL];
                $d['state'] = self::IN_PROGRESS;
                $out = ['ok' => true, 'sid' => $sid, 'expires' => $now + self::SESSION_TTL];
                return $d;
            });
        } catch (NoChange) {
        }
        return $out;
    }

    public function setupSessionValid(string $sid, int $now): bool
    {
        $d = $this->read();
        return $d['state'] === self::IN_PROGRESS && is_array($d['setup']) && (int) $d['setup']['expires'] > $now
            && hash_equals((string) $d['setup']['sid'], hash('sha256', $sid));
    }

    /** Why $password cannot be the admin's ('too_short', 'too_long'), or null. */
    public static function passwordProblem(string $password): ?string
    {
        if (mb_strlen($password) < self::MIN_PASSWORD) { return 'too_short'; }
        if (strlen($password) > self::MAX_PASSWORD) { return 'too_long'; }
        return null;
    }

    /** The sentence for a passwordProblem() code. */
    public static function passwordWords(string $problem): string
    {
        return $problem === 'too_long' ? 'Use ' . number_format(self::MAX_PASSWORD) . ' characters or fewer.' : 'Use ' . self::MIN_PASSWORD . ' characters or more.';
    }

    /**
     * The last setup step, in one locked step: the password's hash saved, the state initialized, the setup session and any
     * token ended. @return string 'ok', or why not: too_short, too_long, initialized (done already: nothing changed), setup_ended
     */
    public function complete(string $sid, string $password, int $now): string
    {
        if (($p = self::passwordProblem($password)) !== null) { return $p; }
        $hash = self::hash($password);
        $out = 'setup_ended';
        try {
            PrivateFile::update($this->file(), static function (array $d) use ($sid, $hash, $now, &$out): array {
                $d = self::shape($d);
                if ($d['state'] === self::INITIALIZED) { $out = 'initialized'; throw new NoChange(); }
                if ($d['state'] !== self::IN_PROGRESS || !is_array($d['setup']) || (int) $d['setup']['expires'] <= $now
                    || !hash_equals((string) $d['setup']['sid'], hash('sha256', $sid))) {
                    $out = 'setup_ended';
                    throw new NoChange();
                }
                $d['admin'] = ['hash' => $hash, 'set_at' => $now];
                $d['state'] = self::INITIALIZED;
                $d['setup'] = null;
                $d['token'] = null;
                $d['initialized_at'] = $now;
                $out = 'ok';
                return $d;
            });
        } catch (NoChange) {
        }
        return $out;
    }

    public function verifyPassword(string $password): bool
    {
        $hash = (string) ($this->read()['admin']['hash'] ?? '');
        if ($hash === '' || $password === '' || strlen($password) > self::MAX_PASSWORD) { return false; }
        return password_verify($password, $hash);
    }

    /**
     * Sets a new admin password (Settings, or the CLI's `scourjet password` for recovery). The caller ends the sessions.
     * @return string 'ok', or why not: not_initialized, too_short, too_long
     */
    public function changePassword(string $password, int $now): string
    {
        if (($p = self::passwordProblem($password)) !== null) {
            return $this->read()['state'] === self::INITIALIZED ? $p : 'not_initialized';
        }
        $hash = self::hash($password);
        $out = 'not_initialized';
        try {
            PrivateFile::update($this->file(), static function (array $d) use ($hash, $now, &$out): array {
                $d = self::shape($d);
                if ($d['state'] !== self::INITIALIZED) { throw new NoChange(); }
                $d['admin'] = ['hash' => $hash, 'set_at' => $now];
                $out = 'ok';
                return $d;
            });
        } catch (NoChange) {
        }
        return $out;
    }

    /** For `scourjet setup:status`: the state and the token's time and tries left, no secret. @return array<string,mixed> */
    public function status(int $now): array
    {
        $d = $this->read();
        $t = $d['token'];
        $state = $d['state'] === self::IN_PROGRESS && (int) ($d['setup']['expires'] ?? 0) <= $now ? self::UNINITIALIZED : $d['state'];
        return [
            'state' => $state,
            'token' => $state === self::INITIALIZED || $t === null ? null : [
                'expires_in' => max(0, (int) $t['expires'] - $now),
                'tries_left' => max(0, self::MAX_TRIES - (int) $t['tries']),
                'locked' => (int) $t['tries'] >= self::MAX_TRIES,
            ],
            'setup_session' => $state === self::IN_PROGRESS,
        ];
    }

    private static function hash(string $password): string
    {
        return password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    }
}
