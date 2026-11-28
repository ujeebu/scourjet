<?php
namespace App\Test\Support\GoSocket;

/**
 * A fake Go transport on a real unix socket (fake-go-socket.php in a process of its own), for the PHP side's tests: the
 * test scripts its answers by path and reads back what PHP asked. Nothing leaves the machine (the suite's network guard
 * has nothing to refuse: a unix socket is local), nothing is paid.
 */
final class FakeGoSocket
{
    /** @var resource */
    private $proc;
    private string $script;
    private string $log;

    private function __construct(private readonly string $path)
    {
        $base = substr($path, 0, -5);
        $this->script = $base . '.script.json';
        $this->log = $base . '.log';
    }

    /** @param array<string, mixed> $script path => answers (fake-go-socket.php) */
    public static function start(array $script = []): self
    {
        $f = new self(rtrim(sys_get_temp_dir(), '/') . '/sjg' . bin2hex(random_bytes(4)) . '.sock');
        $f->script($script);
        touch($f->log);
        $f->proc = proc_open([PHP_BINARY, __DIR__ . '/fake-go-socket.php', $f->path, $f->script, $f->log],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 200 && !file_exists($f->path); $i++) { usleep(10_000); }
        if (!file_exists($f->path)) { throw new \RuntimeException('the fake Go socket did not start'); }
        return $f;
    }

    public function path(): string { return $this->path; }

    /** @param array<string, mixed> $script */
    public function script(array $script): void
    {
        $tmp = $this->script . '.tmp';
        file_put_contents($tmp, json_encode($script));
        rename($tmp, $this->script);
    }

    /** What PHP asked, in order (only of $path when named). @return list<array<string, mixed>> */
    public function requests(?string $path = null): array
    {
        $out = [];
        foreach (file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $r = json_decode($line, true);
            if (is_array($r) && ($path === null || $r['path'] === $path)) { $out[] = $r; }
        }
        return $out;
    }

    public function stop(): void
    {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc);
            proc_close($this->proc);
        }
        foreach ([$this->path, $this->script, $this->log] as $f) { @unlink($f); }
    }

    public function __destruct()
    {
        $this->stop();
    }

    /** The health answer of a transport that sends to $hosts. @param list<string> $hosts @return array<string, mixed> */
    public static function healthy(array $hosts = ['api.ujeebu.com']): array
    {
        return ['status' => 200, 'json' => ['ok' => true, 'version' => 'sjtransport/1', 'hosts' => $hosts]];
    }

    /**
     * A call's answer: Ujeebu answered $status with $body (its credits in Ujb-Credits, as the transport sets it).
     *
     * @param array<string, mixed> $meta more of the call's meta (sends, waits, notices)
     * @return array<string, mixed>
     */
    public static function answered(int $status, string $body, int $credits = 0, array $meta = []): array
    {
        return ['status' => 200, 'body' => $body, 'meta' => $meta + ['state' => 'answered', 'status' => $status, 'credits' => $credits, 'unknown_liability' => 0,
            'headers' => ['Content-Type' => 'application/json', 'Ujb-Credits' => (string) $credits],
            'sends' => [['n' => 1, 'state' => 'confirmed', 'status' => $status, 'credits' => $credits, 'ms' => 12.5, 'wait_ms' => 0]], 'wait_ms' => 0, 'retry_wait_ms' => 0, 'ms' => 13]];
    }

    /** A call that got no answer: its send's error (class, message) and state. @return array<string, mixed> */
    public static function failed(string $class, string $message, string $sendState = 'unknown', int $worst = 10): array
    {
        return ['status' => 200, 'body' => '', 'meta' => ['state' => 'failed', 'credits' => 0, 'unknown_liability' => $sendState === 'unknown' ? $worst : 0,
            'error' => ['class' => $class, 'message' => $message, 'after_ms' => 45005, 'bytes' => 0],
            'sends' => [['n' => 1, 'state' => $sendState, 'credits' => 0, 'ms' => 45005, 'wait_ms' => 0]], 'wait_ms' => 0, 'retry_wait_ms' => 0, 'ms' => 45006]];
    }

    /** A call not sent, and why. @return array<string, mixed> */
    public static function notSent(string $why, int $status = 0, string $body = ''): array
    {
        return ['status' => 200, 'body' => $body, 'meta' => ['state' => 'not_sent', 'not_sent' => $why, 'credits' => 0, 'unknown_liability' => 0, 'sends' => []]
            + ($status > 0 ? ['status' => $status, 'headers' => ['Content-Type' => 'application/json']] : [])];
    }
}
