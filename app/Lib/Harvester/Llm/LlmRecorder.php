<?php
namespace App\Lib\Harvester\Llm;

use App\Lib\Clock;
use App\Lib\Harvester\Http\{CallTimer, HttpResponse};

/**
 * Records one run (harvester.yml llm.record): every LLM call, every search-provider answer
 * (SearchCall: the request, normalised, and the response parsed, with its credits) and the state
 * each pass started from (host knowledge, steering profile, frontier). One JSON line each
 * (`type` llm, search or state), appended as its own gzip member to <dir>/<dataset>/<run>.jsonl.gz
 * (dir: storage/scourjet/llm-log, which is git-ignored). An LLM line holds the call's key
 * (LlmCall::key), its purpose, model, kind, the messages (the page text as it was: it is the
 * user's own data, on this server only), schema and parameters, and the answer: the model's raw
 * text, the parsed result, usage, its cost and the
 * time. A failed call is kept with its error, so a replay fails it the same way.
 *
 * Never stored: a parameter that looks like a credential or a header (LlmCall::params), and, in
 * what was asked (messages, parameters, a request body), the value of any key, token, secret,
 * password or credential of the process environment and a user:password in a url. What was
 * answered (an LLM answer, a search response) and a pass's start state are kept as they were.
 *
 * Each line names its writer (process and recorder), with its own sequence number: the run's
 * start (the marks interpreted) and its pass may write one file from two processes.
 *
 * Every call's line keeps its timing (`t`, Http\CallTimer::record: when it was asked, how long it took
 * on a monotonic clock, how long it waited for its turn and why, its sends, its answer's size, its
 * outcome), and each page read the saved pages hold gets a short `read` line of its own with its
 * timing (no key: never a call a replay answers, nor one the time marks count). Observation only:
 * bin/pass-timings.php reads them back.
 *
 * A run's file stops at its size cap (llm.max_mb_per_run): one closing line says the recording
 * was cut, and LlmReplay reports it. When a run starts, recordings older than the retention
 * (llm.retention_days) are deleted, then the oldest ones past the total cap (llm.max_total_mb).
 * Writing never fails a pass: an error is kept as lastError(), said once (error_log), and the
 * recording is incomplete(); so is one cut at its size cap (also said once). RunCoordinator then
 * flags the run (summary.recording_incomplete) and says so in its Activity.
 */
final class LlmRecorder implements RunTape, TimeMarks
{
    public const DEFAULT_RETENTION_DAYS = 90;

    private int $bytes;
    private int $seq = 0;
    /** Which process wrote a line: a run's file can have several writers (the run's start, its pass). */
    private string $writer;
    private bool $failed = false;
    private bool $truncated = false;
    private int $dropped = 0;
    private ?string $lastError = null;
    /** @var list<string> */
    private array $secrets;
    /** @var callable(): int */
    private $clock;
    /** Calls (LLM and search) this recorder kept since the pass started (state), for its time marks. */
    private int $passCalls = 0;
    /** @var array<string, int> mark => times asked since the last call */
    private array $markChecks = [];
    /** @var array<string, true> marks the pass has passed */
    private array $marksPassed = [];

    private function __construct(private readonly string $path, private readonly int $maxBytes, ?callable $clock)
    {
        $this->clock = $clock ?? static fn(): int => Clock::now();
        clearstatcache(true, $path);
        $this->bytes = is_file($path) ? (int) filesize($path) : 0;
        $this->secrets = self::secrets();
        $this->writer = (function_exists('getmypid') ? (string) getmypid() : '0') . '-' . bin2hex(random_bytes(3));
    }

    /** A run's recorder; the recordings past the retention or the total cap are deleted first. */
    public static function open(string $dir, string $datasetId, string $runId, int $maxBytes, int $retentionDays, int $maxTotalBytes, ?callable $clock = null): self
    {
        $dir = rtrim($dir, '/');
        self::prune($dir, $retentionDays, $maxTotalBytes, $clock !== null ? (int) $clock() : Clock::now());
        return new self(self::file($dir, $datasetId, $runId), $maxBytes, $clock);
    }

    /** Where a run's recording is. */
    public static function file(string $dir, string $datasetId, string $runId): string
    {
        $safe = static fn(string $s): string => (string) preg_replace('/[^A-Za-z0-9_.-]/', '_', $s);
        return rtrim($dir, '/') . '/' . $safe($datasetId) . '/' . $safe($runId) . '.jsonl.gz';
    }

    public function path(): string
    {
        return $this->path;
    }

    public function play(LlmCall $call, callable $live): LlmAnswer
    {
        [$wall, $t0, $frame] = [Clock::micro(), CallTimer::mono(), CallTimer::open()];
        try {
            $answer = $live();
        } finally {
            $timing = CallTimer::close($frame);
        }
        $error = is_array($answer->error) ? (string) ($answer->error['class'] ?? '') : null;
        $outcome = $error === null ? 'ok' : 'error:' . substr($error, (int) strrpos('\\' . $error, '\\'));
        $this->write($call, $answer, CallTimer::record($wall, CallTimer::mono() - $t0, $timing, strlen($answer->content), $outcome, false));
        return $answer;
    }

    public function search(SearchCall $call, callable $live): HttpResponse
    {
        $at = gmdate('Y-m-d\TH:i:s\Z', ($this->clock)());
        $record = ['type' => 'search', 'key' => $call->key(), 'provider' => $call->provider, 'method' => strtoupper($call->method),
            'path' => $call->endpoint, 'params' => $call->params(), 'body' => $call->body()];
        [$wall, $t0, $frame] = [Clock::micro(), CallTimer::mono(), CallTimer::open()];
        try {
            $response = $live();
        } catch (\Throwable $e) {
            $t = CallTimer::record($wall, CallTimer::mono() - $t0, CallTimer::close($frame), 0, CallTimer::outcome($e));
            $this->called();
            $this->append($record + ['error' => ['class' => $e::class, 'message' => $e->getMessage()], 'at' => $at, 't' => $t]);
            throw $e;
        }
        $t = CallTimer::record($wall, CallTimer::mono() - $t0, CallTimer::close($frame), strlen($response->body), CallTimer::outcome($response));
        $this->called();
        $this->append($record + ['response' => SearchCall::response($response), 'at' => $at, 't' => $t]);
        return $response;
    }

    /** Longest body of a page read kept (a block or error page is short; the rest is cut). */
    private const PAGE_BODY_BYTES = 20000;

    /**
     * A page read's answer; a read the saved pages hold is kept as a short `read` line (its request's key as `call`, its
     * path, its page and its timing: no key, so a replay never takes it for a call to answer, and no call for the time marks).
     */
    public function page(SearchCall $call, callable $live): HttpResponse
    {
        $at = gmdate('Y-m-d\TH:i:s\Z', ($this->clock)());
        $record = ['type' => 'page', 'key' => $call->key(), 'provider' => $call->provider, 'method' => strtoupper($call->method),
            'path' => $call->endpoint, 'params' => $call->params(), 'body' => $call->body()];
        // A read sent side by side was timed where it was sent (RetryingTransport::getEach): its answer is already in.
        $measured = CallTimer::takeMeasured();
        [$wall, $t0, $frame] = [Clock::micro(), CallTimer::mono(), CallTimer::open()];
        try {
            $response = $live();
        } catch (\Throwable $e) {
            $timing = CallTimer::close($frame);
            $t = $measured ?? CallTimer::record($wall, CallTimer::mono() - $t0, $timing, 0, CallTimer::outcome($e));
            $this->called();
            $this->append($record + ['error' => ['class' => $e::class, 'message' => $e->getMessage()], 'at' => $at, 't' => $t]);
            throw $e;
        }
        $timing = CallTimer::close($frame);
        $t = $measured ?? CallTimer::record($wall, CallTimer::mono() - $t0, $timing, strlen($response->body), CallTimer::outcome($response));
        // A page the search's saved pages hold is served from them in a replay: only the others are kept, the rest as a timing.
        if (!SearchCall::unsaved($response)) {
            $q = $call->params + (is_array($call->body()) ? $call->body() : []);
            $this->append(['type' => 'read', 'call' => $call->key(), 'provider' => $call->provider, 'method' => strtoupper($call->method), 'path' => $call->endpoint,
                'url' => $this->redact(is_string($q['url'] ?? null) ? $q['url'] : ''), 'at' => $at, 't' => $t]);
            return $response;
        }
        $this->called();
        $kept = SearchCall::response($response);
        if (isset($kept['raw']) && strlen((string) $kept['raw']) > self::PAGE_BODY_BYTES) {
            // A long HTML body (a block page's scripts) is kept cut: what the engine reads of it is that it holds no page.
            $kept['raw'] = mb_strcut((string) $kept['raw'], 0, self::PAGE_BODY_BYTES);
        }
        $this->append($record + ['response' => $kept, 'at' => $at, 't' => $t]);
        return $response;
    }

    public function state(array $state): void
    {
        // A pass starts: its time marks count its own calls from here (TimeMarks), and the line says they are kept.
        $this->passCalls = 0;
        $this->markChecks = [];
        $this->marksPassed = [];
        $this->append(['type' => 'state', 'state' => $state, 'marks' => true, 'at' => gmdate('Y-m-d\TH:i:s\Z', ($this->clock)())]);
    }

    /** The clock says; the first time it says a mark is passed, where the pass was is kept (a `mark` line). */
    public function passed(string $mark, bool $onClock): bool
    {
        if (isset($this->marksPassed[$mark])) { return true; }
        $this->markChecks[$mark] = ($this->markChecks[$mark] ?? 0) + 1;
        if (!$onClock) { return false; }
        $this->marksPassed[$mark] = true;
        $this->append(['type' => 'mark', 'mark' => $mark, 'calls' => $this->passCalls, 'checks' => $this->markChecks[$mark],
            'at' => gmdate('Y-m-d\TH:i:s\Z', ($this->clock)())]);
        return true;
    }

    /** A call was made: the marks count their checks from it. */
    private function called(): void
    {
        $this->passCalls++;
        $this->markChecks = [];
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /** True when something was not recorded: a write failed, or the size cap was reached. */
    public function incomplete(): bool
    {
        return $this->failed || $this->truncated;
    }

    /** A write failed: said once (error_log), and the recording is incomplete. */
    private function fail(string $error): void
    {
        $this->lastError = $error;
        if (!$this->failed) {
            error_log("SJ LLM recording {$this->path}: $error; this run's recording is incomplete and its replay will miss");
        }
        $this->failed = true;
    }

    /** Calls past the cap, not recorded. */
    public function dropped(): int
    {
        return $this->dropped;
    }

    /** @param array<string, mixed> $t the call's timing (CallTimer::record) */
    private function write(LlmCall $call, LlmAnswer $answer, array $t): void
    {
        $this->called();
        $this->append([
            'type' => 'llm',
            'key' => $call->key(),
            'purpose' => $call->purpose,
            'caller' => $call->caller,
            'model' => $call->model,
            'kind' => $call->kind,
            'messages' => $call->normalisedMessages(),
            'schema' => $call->schema,
            'params' => $call->params(),
            'answer' => $answer->toArray($call->model),
            'at' => gmdate('Y-m-d\TH:i:s\Z', ($this->clock)()),
            't' => $t,
        ]);
    }

    /** One line, redacted, within the cap. @param array<string,mixed> $record */
    private function append(array $record): void
    {
        if ($this->truncated) {
            $this->dropped++;
            return;
        }
        try {
            $at = (string) ($record['at'] ?? gmdate('Y-m-d\TH:i:s\Z', ($this->clock)()));
            // Credentials are taken out of what was asked, never out of what was answered.
            foreach (['messages', 'params', 'body', 'schema'] as $k) {
                if (array_key_exists($k, $record)) { $record[$k] = $this->redact($record[$k]); }
            }
            $record = ['seq' => ++$this->seq, 'writer' => $this->writer] + $record;
            $gz = (string) gzencode(self::line($record), 6);
            $dir = dirname($this->path);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                $this->fail('cannot create ' . $dir);
                return;
            }
            if ($this->bytes + strlen($gz) > $this->maxBytes) {
                // The cap: one closing line says the recording stops here.
                $this->truncated = true;
                $this->dropped++;
                error_log("SJ LLM recording {$this->path}: reached its size cap (llm.max_mb_per_run); the rest of this run is not recorded and its replay will miss");
                $gz = (string) gzencode(self::line(['truncated' => true, 'seq' => $this->seq, 'writer' => $this->writer, 'at' => $at]), 6);
            }
            if (@file_put_contents($this->path, $gz, FILE_APPEND | LOCK_EX) === false) {
                $this->fail('cannot write ' . $this->path);
                return;
            }
            $this->bytes += strlen($gz);
        } catch (\Throwable $e) {
            $this->fail($e->getMessage());
        }
    }

    private static function line(array $record): string
    {
        return json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    }

    /** Every credential of the environment, and a user:password in a url, replaced. */
    private function redact(mixed $v): mixed
    {
        return self::redactWith($v, $this->secrets);
    }

    /**
     * What was asked as a recording keeps it: every credential of the process environment and a user:password in a url
     * replaced (the offline corpus keeps what it is given this way: Corpus).
     */
    public static function redacted(mixed $v): mixed
    {
        static $secrets = null;
        $secrets ??= self::secrets();
        return self::redactWith($v, $secrets);
    }

    /** @param list<string> $secrets */
    private static function redactWith(mixed $v, array $secrets): mixed
    {
        if (is_string($v)) {
            $v = $secrets === [] ? $v : str_replace($secrets, '[redacted]', $v);
            return (string) preg_replace('#\b([a-z][a-z0-9+.-]*://)[^\s/@:]+:[^\s/@]+@#i', '$1[redacted]@', $v);
        }
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) { $out[is_string($k) ? self::redactWith($k, $secrets) : $k] = self::redactWith($x, $secrets); }
            return $out;
        }
        return $v;
    }

    /** The values of the environment's keys, tokens, secrets, passwords and credentials (8 characters or more). @return list<string> */
    private static function secrets(): array
    {
        $out = [];
        foreach ((array) getenv() as $name => $value) {
            if (is_string($value) && strlen($value) >= 8 && preg_match('/(KEY|TOKEN|SECRET|PASSWORD|PASSWD|PASS|CREDENTIALS?|AUTH)$/i', (string) $name) === 1) {
                $out[] = $value;
            }
        }
        // Longest first, so a key never leaves a part of a longer one behind.
        usort($out, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        return array_values(array_unique($out));
    }

    /**
     * The retention sweep's part (Service\Retention\RetentionSweep, daily, whether or not a run starts): every recording last
     * written more than $retentionDays ago is deleted, and a search's folder left empty with it. $dryRun: only counted.
     *
     * @param list<string> $skip the searches whose folders are not looked at
     * @return array{files: int, bytes: int} what was deleted (or would be)
     */
    public static function deleteExpired(string $dir, int $retentionDays, int $now, bool $dryRun = false, array $skip = []): array
    {
        $dir = rtrim($dir, '/');
        $cut = $now - max(1, $retentionDays) * 86400;
        $out = ['files' => 0, 'bytes' => 0];
        $skip = array_flip($skip);
        foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', basename($d)) !== 1 || is_link($d) || isset($skip[basename($d)])) { continue; }
            foreach (glob($d . '/*.jsonl.gz') ?: [] as $f) {
                $at = @filemtime($f);
                if ($at === false || $at >= $cut) { continue; }
                $size = (int) @filesize($f);
                if ($dryRun || @unlink($f)) { $out['files']++; $out['bytes'] += $size; }
            }
            if (!$dryRun && (scandir($d) ?: []) === ['.', '..']) { @rmdir($d); }
        }
        return $out;
    }

    /** Deletes recordings past the retention, then the oldest past the total cap. @return int files deleted */
    public static function prune(string $dir, int $retentionDays, int $maxTotalBytes, ?int $now = null): int
    {
        $now ??= Clock::now();
        $files = [];
        foreach (glob($dir . '/*/*.jsonl.gz') ?: [] as $f) {
            $files[$f] = ['mtime' => (int) @filemtime($f), 'size' => (int) @filesize($f)];
        }
        $n = 0;
        $cut = $now - max(1, $retentionDays) * 86400;
        foreach ($files as $f => $s) {
            if ($s['mtime'] < $cut && @unlink($f)) { unset($files[$f]); $n++; }
        }
        $total = array_sum(array_column($files, 'size'));
        if ($total > $maxTotalBytes) {
            uasort($files, static fn(array $a, array $b): int => $a['mtime'] <=> $b['mtime']);
            foreach ($files as $f => $s) {
                if ($total <= $maxTotalBytes) { break; }
                if (@unlink($f)) { $total -= $s['size']; $n++; }
            }
        }
        foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            if ((glob($d . '/*') ?: []) === []) { @rmdir($d); }
        }
        return $n;
    }
}
