<?php
namespace App\Lib\Local;

use App\Lib\Clock;

/**
 * `bin/scourjet`: the self-hosted edition's own commands, for the installer, the container's entrypoint and the person at
 * the terminal. No Docker, systemd or hosted path in here: the host helper runs these inside the container.
 *
 *   env:init                 print a new .env (mode, salt, app key) on stdout; touches no storage
 *   setup:token              make the one-time setup link (60 minutes, used once); revokes the one before; refused once set up
 *   setup:status             where setup stands (no secret)
 *   password                 set a new admin password (recovery), read from the terminal or stdin; ends every session
 *   logout-all               end every signed-in session
 *   maintenance on|off|status   nothing new starts while on (upgrades, backups)
 *   runs:reconcile           at start, before serving: runs a restart killed are marked interrupted now
 *   runs:active              the passes, planners and pass ends running now (an upgrade waits for none)
 *   demo:import              import the bundled demo search, once by its version
 *
 * --json on any command prints one JSON object ({"v": 1, ...}) on stdout; messages go to stderr. Exit codes: 0 done,
 * 1 failed, 2 wrong usage or input, 3 refused by the setup state (setup:token once set up, password before it).
 */
final class Cli
{
    public const OK = 0;
    public const FAILED = 1;
    public const USAGE = 2;
    public const REFUSED = 3;

    /** @var resource */
    private $in;
    /** @var resource */
    private $out;
    /** @var resource */
    private $err;
    private bool $json = false;

    /** @param resource $in @param resource $out @param resource $err */
    public function __construct($in, $out, $err)
    {
        $this->in = $in;
        $this->out = $out;
        $this->err = $err;
    }

    /** @param list<string> $argv */
    public static function main(array $argv, $in, $out, $err): int
    {
        return (new self($in, $out, $err))->run(array_slice($argv, 1));
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        $this->json = in_array('--json', $args, true);
        $args = array_values(array_filter($args, static fn(string $a): bool => $a !== '--json'));
        $cmd = $args[0] ?? '';
        try {
            return match ($cmd) {
                'env:init' => $this->envInit(),
                'setup:token' => $this->setupToken(),
                'setup:status' => $this->setupStatus(),
                'password' => $this->password(),
                'logout-all' => $this->logoutAll(),
                'maintenance' => $this->maintenance($args[1] ?? '', self::option($args, 'note')),
                'runs:reconcile' => $this->reconcile(),
                'runs:active' => $this->active(),
                'demo:import' => $this->demoImport(),
                '', 'help', '--help', '-h' => $this->help($cmd === '' ? self::USAGE : self::OK),
                default => $this->fail(self::USAGE, 'Unknown command: ' . $cmd . '. Run scourjet help.'),
            };
        } catch (\Throwable $e) {
            return $this->fail(self::FAILED, $cmd . ' failed: ' . $e->getMessage());
        }
    }

    private function envInit(): int
    {
        $salt = rtrim(strtr(base64_encode(random_bytes(36)), '+/', '-_'), '=');   // 48 characters
        $key = bin2hex(random_bytes(32));
        $vars = ['SCOURJET_MODE' => 'production', 'SCOURJET_HASH_SALT' => $salt, 'SCOURJET_APP_KEY' => $key];
        if ($this->json) { return $this->say(['env' => $vars]); }
        fwrite($this->out, "# ScourJet settings. Keep this file private (mode 600): it signs the sign-in cookie.\n");
        foreach ($vars as $k => $v) { fwrite($this->out, $k . '=' . $v . "\n"); }
        return self::OK;
    }

    private function setupToken(): int
    {
        $now = Clock::now();
        try {
            $token = SetupState::app()->mint($now);
        } catch (SetupClosed $e) {
            return $this->fail(self::REFUSED, $e->getMessage());
        }
        $url = self::baseUrl() . '/setup#t=' . $token;
        if ($this->json) { return $this->say(['url' => $url, 'token' => $token, 'expires_at' => $now + SetupState::TOKEN_TTL]); }
        fwrite($this->out, "Open this link within 60 minutes to set up ScourJet:\n\n  {$url}\n\n"
            . "It works once. You will need an AI (a key, or a model on your own machine) and a way to read the web (a Ujeebu key, or the page and search APIs you already use). For a new link, run: scourjet setup:token\n");
        return self::OK;
    }

    private function setupStatus(): int
    {
        $st = SetupState::app()->status(Clock::now());
        if ($this->json) { return $this->say($st); }
        $line = match ($st['state']) {
            SetupState::INITIALIZED => 'Setup is finished. Sign in at ' . self::baseUrl() . '/login',
            SetupState::IN_PROGRESS => 'Setup is open in a browser. For a new link, run: scourjet setup:token',
            default => $st['token'] === null ? 'Setup has not started. Make the link with: scourjet setup:token'
                : ($st['token']['locked'] ? 'The setup link is locked (too many wrong tries). Make a new one with: scourjet setup:token'
                : ($st['token']['expires_in'] > 0 ? 'A setup link is waiting, for ' . (int) ceil($st['token']['expires_in'] / 60) . ' more minutes.'
                : 'The setup link has expired. Make a new one with: scourjet setup:token')),
        };
        fwrite($this->out, $line . "\n");
        return self::OK;
    }

    private function password(): int
    {
        $state = SetupState::app();
        if (!$state->initialized()) { return $this->fail(self::REFUSED, 'Setup is not finished: open the setup link instead (scourjet setup:token makes one).'); }
        $tty = function_exists('posix_isatty') && @posix_isatty($this->in);
        $pw = $this->readSecret($tty ? 'New admin password: ' : '', $tty);
        if ($tty && !hash_equals($pw, $this->readSecret('Again: ', true))) { return $this->fail(self::USAGE, 'The two passwords are not the same. Nothing changed.'); }
        if (($p = SetupState::passwordProblem($pw)) !== null) { return $this->fail(self::USAGE, SetupState::passwordWords($p) . ' Nothing changed.'); }
        $now = Clock::now();
        if ($state->changePassword($pw, $now) !== 'ok') { return $this->fail(self::FAILED, 'The password could not be saved.'); }
        $ended = SessionList::app()->clear($now);
        if ($this->json) { return $this->say(['changed' => true, 'sessions_ended' => $ended]); }
        fwrite($this->out, 'Password changed. ' . ($ended === 1 ? '1 browser was' : $ended . ' browsers were') . " signed out.\n");
        return self::OK;
    }

    private function logoutAll(): int
    {
        $n = SessionList::app()->clear(Clock::now());
        if ($this->json) { return $this->say(['sessions_ended' => $n]); }
        fwrite($this->out, ($n === 1 ? '1 browser was' : $n . ' browsers were') . " signed out.\n");
        return self::OK;
    }

    private function maintenance(string $what, string $note): int
    {
        $m = Maintenance::app();
        if ($what === 'on' || $what === 'off') { $m->set($what === 'on', Clock::now(), $note); }
        elseif ($what !== 'status') { return $this->fail(self::USAGE, 'Usage: scourjet maintenance on|off|status [--note=...]'); }
        $st = $m->status();
        if ($this->json) { return $this->say($st); }
        fwrite($this->out, $st['on'] ? "Maintenance is on: nothing new starts. Turn it off with: scourjet maintenance off\n" : "Maintenance is off.\n");
        return self::OK;
    }

    private function reconcile(): int
    {
        $storage = LocalConfig::storage();
        $svc = \App\Lib\Harvester\Service\RunServiceProvider::resolve();
        $reaped = 0;
        $checked = 0;
        foreach (glob($storage . '/datasets/*.json') ?: [] as $f) {
            $id = basename($f, '.json');
            $checked++;
            try {
                $reaped += $svc->reapDeadWorkers($id);
            } catch (\Throwable $e) {
                fwrite($this->err, 'runs:reconcile: ' . $id . ': ' . $e->getMessage() . "\n");
            }
        }
        if ($this->json) { return $this->say(['searches' => $checked, 'interrupted' => $reaped]); }
        fwrite($this->out, $reaped === 0 ? "No run was left running.\n" : $reaped . ' run' . ($reaped === 1 ? ' was' : 's were') . " left running by a restart: marked interrupted.\n");
        return self::OK;
    }

    /** The workers alive in this process table (in the container, every one: one process namespace). */
    private function active(): int
    {
        $n = (new Container\Workers(dirname(__DIR__, 3) . '/bin'))->counts();
        if ($this->json) { return $this->say(['passes' => $n['pass'], 'planning' => $n['plan'], 'pass_ends' => $n['pass-end'] + $n['record']]); }
        $parts = [];
        foreach (['pass' => ['pass', 'passes'], 'plan' => ['search planning', 'searches planning'], 'pass-end' => ['pass end', 'pass ends']] as $k => [$one, $many]) {
            $c = $n[$k] + ($k === 'pass-end' ? $n['record'] : 0);
            if ($c > 0) { $parts[] = $c . ' ' . ($c === 1 ? $one : $many); }
        }
        fwrite($this->out, $parts === [] ? "Nothing is running.\n" : 'Running now: ' . implode(', ', $parts) . ".\n");
        return self::OK;
    }

    private function demoImport(): int
    {
        $r = DemoSearch::app()->importOnce();
        if ($this->json) { return $this->say($r); }
        fwrite($this->out, $r['imported'] ? "Demo search imported.\n" : ($r['dataset'] !== '' ? "The demo search is already there.\n" : "The demo search was deleted: it stays deleted.\n"));
        return self::OK;
    }

    private function help(int $code): int
    {
        fwrite($code === self::OK ? $this->out : $this->err, "Usage: scourjet <command> [--json]\n\n"
            . "  env:init                  print a new .env (mode, salt, app key)\n"
            . "  setup:token               make the one-time setup link\n"
            . "  setup:status              where setup stands\n"
            . "  password                  set a new admin password; signs every browser out\n"
            . "  logout-all                sign every browser out\n"
            . "  maintenance on|off|status nothing new starts while on\n"
            . "  runs:reconcile            mark runs a restart killed as interrupted\n"
            . "  runs:active               the passes and planners running now\n"
            . "  demo:import               import the bundled demo search once\n");
        return $code;
    }

    /** The address the person opens: SCOURJET_PUBLIC_URL, else http://localhost:<SCOURJET_PORT or 8080>. */
    public static function baseUrl(): string
    {
        $pub = LocalConfig::publicUrl();
        return $pub !== '' ? $pub : 'http://localhost:' . (LocalConfig::port() ?? 8080);
    }

    private function readSecret(string $prompt, bool $tty): string
    {
        if ($prompt !== '') { fwrite($this->err, $prompt); }
        if ($tty) { @shell_exec('stty -echo 2>/dev/null'); }
        $line = fgets($this->in);
        if ($tty) { @shell_exec('stty echo 2>/dev/null'); fwrite($this->err, "\n"); }
        return rtrim(is_string($line) ? $line : '', "\r\n");
    }

    /** @param list<string> $args */
    private static function option(array $args, string $name): string
    {
        foreach ($args as $a) {
            if (str_starts_with($a, '--' . $name . '=')) { return substr($a, strlen($name) + 3); }
        }
        return '';
    }

    /** @param array<string,mixed> $data */
    private function say(array $data): int
    {
        fwrite($this->out, json_encode(['v' => 1] + $data, JSON_UNESCAPED_SLASHES) . "\n");
        return self::OK;
    }

    private function fail(int $code, string $message): int
    {
        if ($this->json) { fwrite($this->out, json_encode(['v' => 1, 'error' => $message, 'code' => $code], JSON_UNESCAPED_SLASHES) . "\n"); }
        fwrite($this->err, $message . "\n");
        return $code;
    }
}
