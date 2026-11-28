<?php
namespace App\Test\Eval;

/**
 * Measures another checkout's matcher (bin/match-eval.php, bin/regression.php --code): its app/
 * classes win over this checkout's, libraries still come from this checkout's vendor/ and the
 * measuring code (App\Test\...) from this one. A class the measured code lacks never falls back
 * to this checkout's copy: that would mix two matchers.
 */
final class CodeTree
{
    /**
     * @param list<string> $fromRoot classes that always load from this checkout (the recording
     *        replay: two engines compared must be replayed the same way, bin/effect.php)
     */
    public static function use(string $code, string $root, array $fromRoot = []): void
    {
        if ($code === $root) { return; }
        spl_autoload_register(static function (string $class) use ($code, $root, $fromRoot): void {
            if (!str_starts_with($class, 'App\\') || str_starts_with($class, 'App\\Test\\')) { return; }
            if (in_array($class, $fromRoot, true)) {
                require $root . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
                return;
            }
            $rel = '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($code . $rel)) { require $code . $rel; return; }
            if (is_file($root . $rel)) { throw new \LogicException("$class is not in $code"); }
        }, true, true);
    }
}
