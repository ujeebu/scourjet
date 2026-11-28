<?php
namespace App\Lib\Edition;

/** The process's environment, changed as one list says: a value is set, false unset (KeyResolver::serverEnvironment). */
final class ProcessEnv
{
    /** @param array<string, string|false> $env */
    public static function apply(array $env): void
    {
        foreach ($env as $k => $v) {
            if ($v === false) { putenv($k); unset($_ENV[$k], $_SERVER[$k]); }
            else { putenv($k . '=' . $v); }
        }
    }
}
