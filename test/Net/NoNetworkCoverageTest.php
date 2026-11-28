<?php
namespace Test\Net;

use PHPUnit\Framework\TestCase;

/**
 * What keeps the suite's network guard (App\Lib\Net\NoNetwork) whole as the code grows: every curl
 * the app and its scripts make asks it first; no app code opens a socket of its own; every
 * process started with an environment of its own carries the guard's (NoNetwork::childEnv), so a
 * worker, a bin script or a server a test starts that way is guarded too; and only the phpunit
 * run turns the guard on.
 */
final class NoNetworkCoverageTest extends TestCase
{
    public function test_every_curl_of_the_app_and_its_scripts_asks_the_guard_first(): void
    {
        $unguarded = [];
        foreach (self::files(['app', 'bin']) as $rel => $src) {
            $lines = explode("\n", $src);
            foreach ($lines as $i => $line) {
                if (!preg_match('/\bcurl_init\s*\(/', $line)) { continue; }
                $above = implode("\n", array_slice($lines, max(0, $i - 3), 4));
                if (!str_contains($above, 'NoNetwork::check(')) { $unguarded[] = "$rel:" . ($i + 1); }
            }
        }
        $this->assertSame([], $unguarded, 'a curl_init without NoNetwork::check($url, ...) in the 3 lines above it');
    }

    public function test_the_app_opens_no_socket_of_its_own(): void
    {
        $found = [];
        foreach (self::files(['app']) as $rel => $src) {
            if (str_starts_with($rel, 'app/Lib/Net/')) { continue; }
            if (preg_match_all('/\b(fsockopen|pfsockopen|stream_socket_client|socket_connect|mail)\s*\(/', self::code($src), $m)) {
                $found[] = $rel . ': ' . implode(', ', array_unique($m[1]));
            }
        }
        $this->assertSame([], $found, 'a client of its own: give it NoNetwork::check, then list it here');
    }

    public function test_every_process_started_with_an_environment_of_its_own_carries_the_guard(): void
    {
        $bare = [];
        foreach (self::files(['app', 'bin', 'test']) as $rel => $src) {
            if (str_starts_with($rel, 'test/fixtures/') || str_starts_with($rel, 'test/Net/')) { continue; }   // the guard's own tests start processes without it on purpose
            $tokens = token_get_all($src);
            foreach ($tokens as $i => $t) {
                if (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) && preg_match('/\benv\s+-i\b/', $t[1])) {
                    $bare[] = "$rel:{$t[2]}: env -i";
                }
                if (!is_array($t) || $t[0] !== T_STRING || strtolower($t[1]) !== 'proc_open') { continue; }
                $args = self::arguments($tokens, $i);
                if (count($args) >= 5 && strtolower(trim($args[4])) !== 'null' && !str_contains($args[4], 'NoNetwork::childEnv(')) {
                    $bare[] = "$rel:{$t[2]}: " . trim((string) preg_replace('/\s+/', ' ', $args[4]));
                }
            }
        }
        $this->assertSame([], $bare, 'a process given an environment of its own runs unguarded: wrap it in \App\Lib\Net\NoNetwork::childEnv()');
    }

    public function test_only_the_phpunit_run_turns_the_guard_on(): void
    {
        $on = [];
        foreach (self::files(['app', 'bin', 'test']) as $rel => $src) {
            if (str_starts_with($rel, 'app/Lib/Net/') || str_starts_with($rel, 'test/Support/NoNetwork/') || str_starts_with($rel, 'test/Net/')) { continue; }
            $code = self::code($src, false);
            if (preg_match('/putenv\(\s*([\'"]SJ_NO_NETWORK|[\\\\\w]*NoNetwork::)|([\'"]SJ_NO_NETWORK\w*[\'"]|NoNetwork::\w*ENV)\s*=>|unset\([^;]*(SJ_NO_NETWORK|NoNetwork::\w*ENV)/', $code)) { $on[] = $rel; }
        }
        $this->assertSame([], $on, 'the guard is the phpunit run\'s (test/Support/NoNetwork): nothing else sets or clears it');
        $this->assertStringContainsString('<bootstrap class="App\Test\Support\NoNetwork\Extension"/>', (string) file_get_contents(dirname(__DIR__, 2) . '/phpunit.xml'));
    }

    /** @return array<string, string> relative path => source, of the PHP files under $dirs */
    private static function files(array $dirs): array
    {
        $root = dirname(__DIR__, 2);
        $out = [];
        foreach ($dirs as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $rel = substr((string) $f, strlen($root) + 1);
                if (!str_ends_with($rel, '.php') || str_starts_with($rel, 'app/tmp/')) { continue; }
                $out[$rel] = (string) file_get_contents((string) $f);
            }
        }
        ksort($out);
        return $out;
    }

    /** $src without its comments (and its strings, unless $strings is false). */
    private static function code(string $src, bool $strings = true): string
    {
        $skip = $strings ? [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML] : [T_COMMENT, T_DOC_COMMENT];
        $code = '';
        foreach (token_get_all($src) as $t) {
            if (is_array($t) && in_array($t[0], $skip, true)) { continue; }
            $code .= is_array($t) ? $t[1] : $t;
        }
        return $code;
    }

    /**
     * The source of each argument of the call whose name is $tokens[$at].
     *
     * @param list<array{0:int,1:string,2:int}|string> $tokens
     * @return list<string>
     */
    private static function arguments(array $tokens, int $at): array
    {
        $n = count($tokens);
        $j = $at + 1;
        while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) { $j++; }
        if (($tokens[$j] ?? null) !== '(') { return []; }
        $depth = 0;
        $args = [''];
        for ($k = $j; $k < $n; $k++) {
            $s = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            $opens = in_array($s, ['(', '[', '{'], true) || (is_array($tokens[$k]) && in_array($tokens[$k][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true));
            if ($opens) {
                $depth++;
                if ($depth === 1) { continue; }
            } elseif (in_array($s, [')', ']', '}'], true)) {
                $depth--;
                if ($depth === 0) { break; }
            } elseif ($depth === 1 && $s === ',') {
                $args[] = '';
                continue;
            }
            $args[count($args) - 1] .= $s;
        }
        return $args;
    }
}
