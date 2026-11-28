<?php
namespace App\Lib\Net;

require_once __DIR__ . '/NetworkRefused.php';

/**
 * The test suite's network guard: while SJ_NO_NETWORK=1, a call to any host that is not this
 * machine is refused before it leaves the process. Only the phpunit run sets it
 * (App\Test\Support\NoNetwork\Extension), so production, the gate's replays and the paid
 * canary and probe tools never see it; every process a test starts inherits it.
 *
 * Every client that leaves the process asks check() first: the curl transports (Ujeebu, Serper,
 * ScraperAPI, the crawl and partner APIs, webhooks, the AI key check), ScourJet's own AI client,
 * the mailer. install() covers what does not ask: the http, https, ftp and ftps stream wrappers
 * (file_get_contents and fopen of a URL), Taphra's AI clients (Anthropic, OpenAI, Ollama: their
 * curl_exec) and PHPMailer's SMTP socket. The proxy variables the run sets
 * (App\Test\Support\NoNetwork\Guard: a closed local port) stop any other curl, in the run and in its
 * child processes.
 *
 * Local addresses (localhost, 127.0.0.0/8, ::1, 0.0.0.0: the tests' own servers) are allowed, and
 * the hosts a test opted into by name (#[AllowsNetwork], SJ_NO_NETWORK_ALLOW). A refusal throws
 * NetworkRefused naming the test, the host and the caller, and is written to SJ_NO_NETWORK_LOG,
 * where the run reads it: a refusal fails its test even when the code caught the exception.
 */
final class NoNetwork
{
    /** '1': refuse every host that is not this machine. */
    public const ENV = 'SJ_NO_NETWORK';
    /** Comma-separated hosts the running test opted into (#[AllowsNetwork]). */
    public const ALLOW_ENV = 'SJ_NO_NETWORK_ALLOW';
    /** The file each refusal is appended to, one JSON line, for the run to fail its test. */
    public const LOG_ENV = 'SJ_NO_NETWORK_LOG';
    /** The test that runs (Class::method), for the refusal's message. */
    public const TEST_ENV = 'SJ_NO_NETWORK_TEST';

    /** Schemes that never leave the machine. */
    private const LOCAL_SCHEMES = ['file', 'php', 'data', 'glob', 'phar', 'unix', 'udg', 'compress.zlib', 'compress.bzip2', 'zip'];

    private static bool $installed = false;

    /** True while the guard is on; it installs the in-process hooks the first time. */
    public static function active(): bool
    {
        if (getenv(self::ENV) !== '1') { return false; }
        self::install();
        return true;
    }

    /**
     * Refuses $url (NetworkRefused) when the guard is on and its host is neither local nor opted into.
     *
     * @param string $client what is calling, in words ("HTTP transport", "ScourJet's AI client")
     */
    public static function check(string $url, string $client): void
    {
        if (!self::active()) { return; }
        $host = self::host($url);
        if ($host === null || self::allowed($host)) { return; }
        $refusal = self::record($host, $url, $client);
        throw new NetworkRefused(self::message($refusal));
    }

    /** The host $url reaches ('' when unreadable), null when it reaches none (a file, php://, data:). */
    public static function host(string $url): ?string
    {
        $u = trim($url);
        if ($u === '') { return null; }
        if (preg_match('#^([a-z][a-z0-9+.-]*):#i', $u, $m) === 1) {
            if (in_array(strtolower($m[1]), self::LOCAL_SCHEMES, true)) { return null; }
            if (!str_contains($u, '://')) { $u = 'http://' . $u; }   // host:port, as curl reads it
        } else {
            $u = 'http://' . $u;   // curl's default scheme
        }
        $p = parse_url($u);
        if (!is_array($p) || !isset($p['host'])) { return ''; }
        return strtolower(rtrim(trim($p['host'], '[]'), '.'));
    }

    /** This machine: localhost, 127.0.0.0/8, ::1 (also IPv4-mapped) and 0.0.0.0. */
    public static function isLocal(string $host): bool
    {
        $h = strtolower(rtrim(trim($host, '[]'), '.'));
        if ($h === 'localhost' || str_ends_with($h, '.localhost')) { return true; }
        if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) { return str_starts_with($h, '127.') || $h === '0.0.0.0'; }
        if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $bin = (string) inet_pton($h);
            return $bin === inet_pton('::1') || (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff") && ord($bin[12]) === 127);
        }
        return false;
    }

    /** Local, or opted into by the running test. */
    public static function allowed(string $host): bool
    {
        if ($host !== '' && self::isLocal($host)) { return true; }
        $allow = array_filter(array_map(static fn(string $h): string => strtolower(trim($h)), explode(',', (string) getenv(self::ALLOW_ENV))));
        return $host !== '' && in_array($host, $allow, true);
    }

    /**
     * $env with the guard's variables of this process added (none when it is off): for a child
     * process started with an environment of its own (proc_open's $env, `env -i`), which would
     * otherwise run unguarded.
     *
     * @param array<string, string> $env
     * @return array<string, string>
     */
    public static function childEnv(array $env = []): array
    {
        if (getenv(self::ENV) !== '1') { return $env; }
        $guard = [];
        foreach ([self::ENV, self::ALLOW_ENV, self::LOG_ENV, self::TEST_ENV, 'PHP_INI_SCAN_DIR', 'http_proxy', 'https_proxy', 'ftp_proxy', 'all_proxy',
            'HTTP_PROXY', 'HTTPS_PROXY', 'FTP_PROXY', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'] as $k) {
            $v = getenv($k);
            if ($v !== false) { $guard[$k] = $v; }
        }
        return array_merge($env, $guard);
    }

    /** Puts the in-process hooks in place (stream wrappers, Taphra's and PHPMailer's sockets); once per process. */
    public static function install(): void
    {
        if (self::$installed) { return; }
        self::$installed = true;
        require_once __DIR__ . '/NoNetworkStream.php';
        require_once __DIR__ . '/no-network-hooks.php';
        NoNetworkStream::register();
    }

    /** @return array<string, mixed> */
    private static function record(string $host, string $url, string $client): array
    {
        $trail = self::trail();
        $refusal = [
            'test' => (string) getenv(self::TEST_ENV),
            'host' => $host === '' ? '(unreadable address)' : $host,
            'url' => self::withoutSecrets($url),
            'client' => $client,
            'caller' => $trail[0] ?? '',
            'trail' => array_slice($trail, 1, 12),
            'process' => self::process(),
            'pid' => getmypid(),
        ];
        $log = (string) getenv(self::LOG_ENV);
        if ($log !== '') { @file_put_contents($log, json_encode($refusal, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX); }
        return $refusal;
    }

    /** The refusal in words: the test, the host, the client and where it was called from. @param array<string, mixed> $r */
    public static function message(array $r): string
    {
        $lines = ['No network in tests (SJ_NO_NETWORK=1): ' . $r['client'] . ' tried to reach ' . $r['host'] . ' (' . $r['url'] . ')',
            '  test:    ' . ($r['test'] !== '' ? $r['test'] : '(none running)'),
            '  process: ' . $r['process'] . ' (pid ' . $r['pid'] . ')',
            '  caller:  ' . $r['caller']];
        foreach ((array) $r['trail'] as $t) { $lines[] = '           <- ' . $t; }
        $lines[] = '  A test reaches only this machine: give the code a fake transport or model, or opt the test in by name with'
            . " #[AllowsNetwork(hosts: ['" . $r['host'] . "'], reason: '...')].";
        return implode("\n", $lines);
    }

    /** The scheme, host, port and path: never a query or user info (a key travels there). */
    private static function withoutSecrets(string $url): string
    {
        $p = parse_url(str_contains($url, '://') ? $url : 'http://' . $url);
        if (!is_array($p)) { return '(unreadable address)'; }
        return ($p['scheme'] ?? 'http') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? '');
    }

    /** The frames above the guard's own, up to the test: each "function called at file:line". @return list<string> */
    private static function trail(): array
    {
        $root = dirname(__DIR__, 3) . '/';
        $out = [];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $f) {
            $fn = isset($f['class']) ? $f['class'] . '::' . $f['function'] : $f['function'];
            if (str_starts_with($fn, __NAMESPACE__ . '\\') || str_ends_with($fn, '\\sj_no_network_refusal')) { continue; }   // the guard's own
            if (str_starts_with($fn, 'PHPUnit\\')) { break; }   // the test runner, below the test
            $where = isset($f['file']) ? str_replace($root, '', (string) $f['file']) . ':' . (int) ($f['line'] ?? 0) : '';
            $out[] = $fn . ($where !== '' ? ' called at ' . $where : '');
        }
        return $out;
    }

    /** This process, as a person would name it. */
    private static function process(): string
    {
        if (PHP_SAPI === 'cli-server') { return 'php -S, request ' . strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'); }
        $argv = array_slice((array) ($_SERVER['argv'] ?? []), 0, 2);
        $root = dirname(__DIR__, 3) . '/';
        return 'php ' . implode(' ', array_map(static fn($a): string => str_replace($root, '', (string) $a), $argv));
    }
}
