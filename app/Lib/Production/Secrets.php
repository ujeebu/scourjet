<?php
namespace App\Lib\Production;

/**
 * The salt, read from the environment (SCOURJET_HASH_SALT, set directly or through
 * SCOURJET_ENV_FILE), never from committed config: app.yml's hash_salt is empty. The other
 * secrets are read where they are used, each from its own variable: the key vault key
 * (FileKeyVault, SCOURJET_KEY_VAULT_KEY), the Ujeebu partner credentials (PartnerCredentials,
 * the file named by SCOURJET_UJEEBU_PARTNER_ENV) and ScourJet's AI key (HostedEnvironment,
 * SCOURJET_HOSTED_ANTHROPIC_KEY). docs/launch/beta-launch-plan.md lists every variable.
 */
final class Secrets
{
    public const SALT_ENV = 'SCOURJET_HASH_SALT';

    public static function hashSalt(): string
    {
        return (string) getenv(self::SALT_ENV);
    }

    /**
     * A stored name for a value that must not be read back from the name (a client address, an
     * email): an HMAC under the salt, or plain SHA-256 where no salt is set (dev, self-hosted).
     */
    public static function keyedHash(string $value): string
    {
        $salt = self::hashSalt();
        return $salt !== '' ? hash_hmac('sha256', $value, $salt) : hash('sha256', $value);
    }
}
