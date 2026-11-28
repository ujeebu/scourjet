<?php
namespace App\Lib\Production;

use App\Lib\Account\Edition;

/**
 * Production refuses to serve until it is configured (and any mode refuses when the env file
 * SCOURJET_ENV_FILE names could not be loaded, since it may be what names production): problems() names each missing or
 * placeholder setting in one plain sentence (never a value), and refuse() writes each to the error
 * log ("SJ startup refused: ...") and answers 503 to every request until they are fixed.
 *
 * Every production: the mode is one AppMode knows; SCOURJET_HASH_SALT is set, at least 32
 * characters and not a placeholder. Hosted production as well: the key vault key
 * (SCOURJET_KEY_VAULT_KEY, base64 of 32 bytes); the account provider is Ujeebu, not the dev
 * stand-in; the partner credentials file named by SCOURJET_UJEEBU_PARTNER_ENV exists, is
 * readable by its owner only and holds a secret; public_url is set and https; the AI key is not a
 * placeholder. Dev: nothing is checked.
 */
final class StartupCheck
{
    /** Words that mark a value copied from an example rather than made. */
    private const PLACEHOLDER = '/change[-_ ]?me|set[-_ ]a[-_ ]strong|placeholder|example|replace[-_ ]?me|\.\.\.|^(todo|x+|secret|salt|changeit|password|test)$/i';

    /** @return list<string> one sentence per problem, [] when fit (or not production) */
    public static function problems(?array $env = null): array
    {
        $live = $env === null;
        $env ??= getenv() ?: [];
        // A broken env file may be what would have named production: refused in every mode.
        if ($live && ($why = EnvFile::problem()) !== null) { return [$why]; }
        if (AppMode::fromEnvironment($env) === AppMode::DEV) { return []; }
        $p = [];
        if (($v = AppMode::unknownValue($env)) !== null) {
            $p[] = 'SCOURJET_MODE (or APP_ENV) has a value ScourJet does not know (' . mb_substr(preg_replace('/[^\w.-]/', '?', $v), 0, 20)
                . '): use production, staging or development.';
        }
        $salt = (string) ($env['SCOURJET_HASH_SALT'] ?? '');
        if ($salt === '') { $p[] = 'SCOURJET_HASH_SALT is not set.'; }
        elseif (self::isPlaceholder($salt)) { $p[] = 'SCOURJET_HASH_SALT is a placeholder: set a random value.'; }
        elseif (strlen($salt) < 32) { $p[] = 'SCOURJET_HASH_SALT is shorter than 32 characters.'; }

        if (!self::hosted($env)) { return $p; }
        // The hosted edition's own reasons (the key vault, the partner credentials, the public address): the overlay's.
        $ops = \App\Lib\Edition\Extensions::ofOverlay('operations');
        if (!$ops instanceof \App\Lib\Edition\Operations) {
            $p[] = 'SCOURJET_EDITION says hosted, but this tree has no hosted overlay (hosted/).';
            return $p;
        }
        return [...$p, ...$ops->startupProblems($env)];
    }

    /** What a self-hosted install in production mode answers until it is configured (it names no value). */
    public const SELF_HOSTED_HINT = "It runs in production mode (SCOURJET_MODE) and is not configured yet: the server's error log says what is"
        . " missing, on lines that start with \"SJ startup refused\". SCOURJET_HASH_SALT must be a random value of 32 characters or"
        . " more, for example the output of: openssl rand -hex 32\n";

    /**
     * In production with problems: logs each, answers 503 and returns true (the caller stops). Self-hosted, the answer
     * also says where to look and how to make the salt (SELF_HOSTED_HINT): the person who installed it reads it.
     * Otherwise returns false and sends nothing.
     */
    public static function refuse(?array $env = null): bool
    {
        $problems = self::problems($env);
        if ($problems === []) { return false; }
        foreach ($problems as $line) { error_log('SJ startup refused: ' . $line); }
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            header('Retry-After: 300');
        }
        echo "ScourJet is not available right now.\n";
        if (!self::hosted($env ?? (getenv() ?: []))) { echo self::SELF_HOSTED_HINT; }
        return true;
    }

    public static function isPlaceholder(string $v): bool
    {
        return (bool) preg_match(self::PLACEHOLDER, trim($v));
    }

    /** @param array<string,string> $env */
    private static function hosted(array $env): bool
    {
        $e = (string) (($env['SCOURJET_EDITION'] ?? '') ?: Edition::get('edition', 'self-hosted'));
        return in_array(strtolower(trim($e)), ['hosted', 'cloud'], true);
    }
}
