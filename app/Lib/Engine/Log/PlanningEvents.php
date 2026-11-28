<?php

declare(strict_types=1);

namespace App\Lib\Engine\Log;

use App\Lib\Clock;
use App\Lib\Harvester\Service\LogRedactor;

/**
 * Engine v2's planning log (the operator's go of 2026-11-23, to train small models on the planner's choices later): an
 * append-only JSON line per event, `{v, type, at, source, search_id, run_id, ...}`, in
 * <storage>/planning-log/<YYYY-MM>/events-<YYYY-MM-DD>.jsonl (UTC), appended under the file's lock as the codebase's other
 * append-only files are; the days before yesterday are gzipped (events-<day>.jsonl.gz) when a day's file is started. The
 * event types (PassRecorder, PlanningFacts, Labels): search, plan, decision, action, reconsider, pass_end, label.
 *
 * What a line holds is its source's (EventFields: a customer's holds no request, column name, row kind, query, address,
 * value or reason; only tools, hosts, languages, place countries, column types and every number). Every line has its
 * secrets hidden as the run log hides them (LogRedactor), its strings cut (max_string_chars) and its size capped
 * (max_line_bytes: its longest lists halved until it fits, `truncated` said).
 *
 * Writing never fails or stops the work it records: an error is counted, and at most error_lines_per_pass of them reach
 * the PHP log for one log (one pass, one planning, one review). It writes only into the storage it is given (the pass's:
 * a test's or a replay's own), and only when LogSwitch says so.
 */
final class PlanningEvents
{
    public const VERSION = 1;
    public const DIR = 'planning-log';

    private int $errors = 0;
    private int $errorLines = 0;
    private int $lines = 0;
    /** @var array<string, string> an action id => its pseudonym in this log (customer) */
    private array $pseudonyms = [];
    /** @var array<string, string> a string => as redacted (a search's words come back in every decision) */
    private array $redacted = [];
    private ?LogRedactor $redactor = null;

    public function __construct(
        private readonly string $storageDir,
        private readonly string $source,
        private readonly EventFields $fields,
    ) {}

    /**
     * The log of work in $storageDir for a workspace's search (null: the log is off, or no storage). Never fails.
     */
    public static function open(?string $storageDir, ?string $workspaceId, ?string $datasetId = null): ?self
    {
        try {
            if ($storageDir === null || trim($storageDir) === '' || !LogSwitch::on()) { return null; }
            return new self(rtrim($storageDir, '/'), LogSource::of($workspaceId, $datasetId), EventFields::installed());
        } catch (\Throwable $e) {
            error_log('SJ planning log: not opened (' . $e::class . ': ' . $e->getMessage() . ')');
            return null;
        }
    }

    public function source(): string { return $this->source; }

    public function fields(): EventFields { return $this->fields; }

    public function errors(): int { return $this->errors; }

    public function lines(): int { return $this->lines; }

    /** The folder the log's files are in. */
    public static function dirIn(string $storageDir): string
    {
        return rtrim($storageDir, '/') . '/' . self::DIR;
    }

    /** The file a line written at $at (unix seconds, UTC) goes to. */
    public static function fileFor(string $storageDir, int $at): string
    {
        return self::dirIn($storageDir) . '/' . gmdate('Y-m', $at) . '/events-' . gmdate('Y-m-d', $at) . '.jsonl';
    }

    /**
     * Appends one event. Never throws: false when it was not written (counted).
     *
     * @param array<string, mixed> $fields
     */
    public function write(string $type, array $fields, ?string $searchId = null, ?string $runId = null): bool
    {
        try {
            $at = Clock::micro();
            $line = ['v' => self::VERSION, 'type' => $type, 'at' => self::iso($at), 'source' => $this->source,
                'search_id' => $searchId !== '' ? $searchId : null, 'run_id' => $runId !== '' ? $runId : null] + $fields;
            $line = $this->clean($this->fields->filter($line, $this->source, $this->pseudonym(...)));
            $file = self::fileFor($this->storageDir, (int) floor($at));
            $dir = dirname($file);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException('cannot make the folder ' . self::DIR . '/' . basename($dir));
            }
            $newDay = !is_file($file);
            if (@file_put_contents($file, $this->encode($line) . "\n", FILE_APPEND | LOCK_EX) === false) {
                throw new \RuntimeException('cannot append to ' . self::DIR . '/' . basename($dir) . '/' . basename($file));
            }
            $this->lines++;
            if ($newDay) { $this->compressClosedDays((int) floor($at)); }
            return true;
        } catch (\Throwable $e) {
            $this->failed($e);
            return false;
        }
    }

    /**
     * When a day's file is started: the days before yesterday (no line is written to them any more: each line goes to its
     * own day's file) are gzipped, events-<day>.jsonl.gz written whole then the plain file removed. A failure leaves the
     * plain file as it is (counted), and the reader reads either.
     */
    private function compressClosedDays(int $now): void
    {
        $before = gmdate('Y-m-d', $now - 86400);
        foreach (glob(self::dirIn($this->storageDir) . '/*/events-*.jsonl') ?: [] as $plain) {
            if (preg_match('/events-(\d{4}-\d{2}-\d{2})\.jsonl$/', $plain, $m) !== 1 || $m[1] >= $before) { continue; }
            try {
                $tmp = $plain . '.gz.' . bin2hex(random_bytes(4)) . '.tmp';
                $in = @fopen($plain, 'rb');
                $out = @gzopen($tmp, 'wb6');
                if ($in === false || $out === false) { throw new \RuntimeException('cannot gzip ' . basename($plain)); }
                try {
                    while (!feof($in)) {
                        $chunk = fread($in, 1 << 20);
                        if ($chunk === false || ($chunk !== '' && gzwrite($out, $chunk) === false)) { throw new \RuntimeException('cannot gzip ' . basename($plain)); }
                    }
                } finally {
                    fclose($in);
                    gzclose($out);
                }
                if (!@rename($tmp, $plain . '.gz')) { throw new \RuntimeException('cannot gzip ' . basename($plain)); }
                @unlink($plain);
            } catch (\Throwable $e) {
                if (isset($tmp) && is_file($tmp)) { @unlink($tmp); }
                $this->failed($e);
            }
        }
    }

    /** A failure of the log, counted; the first ones (error_lines_per_pass) said in the PHP log. Never throws. */
    public function failed(\Throwable $e): void
    {
        $this->errors++;
        try {
            if ($this->errorLines >= $this->fields->errorLinesPerPass()) { return; }
            $this->errorLines++;
            error_log('SJ planning log: a line was not written (' . $e::class . ': ' . mb_substr($e->getMessage(), 0, 200)
                . '); the work goes on, and later failures of this log are only counted');
        } catch (\Throwable) {
        }
    }

    /** An action id as this log writes it for a customer: the pass's own (a1, a2...), never derived from its words. */
    public function pseudonym(string $id): string
    {
        return $this->pseudonyms[$id] ??= 'a' . (count($this->pseudonyms) + 1);
    }

    /** A failure's kind as a word: its class's short name (never its message, which may quote a request or a page). */
    public static function errorType(\Throwable $e): string
    {
        $class = explode("\0", $e::class)[0];   // an anonymous class's name holds a NUL and a path after it
        $name = (string) preg_replace('/[^A-Za-z0-9_]/', '', substr($class, (int) strrpos('\\' . $class, '\\')));
        return $name !== '' ? $name : 'error';
    }

    public static function iso(float $at): string
    {
        $s = (int) floor($at);
        return gmdate('Y-m-d\TH:i:s', $s) . sprintf('.%03dZ', min(999, (int) floor(($at - $s) * 1000)));
    }

    /**
     * Its strings with their secrets hidden and cut, its numbers finite.
     *
     * @param array<array-key, mixed> $a
     * @return array<array-key, mixed>
     */
    private function clean(array $a): array
    {
        foreach ($a as $k => $v) {
            if (is_array($v)) { $a[$k] = $this->clean($v); }
            elseif (is_string($v)) { $a[$k] = $this->text($v); }
            elseif (is_float($v) && !is_finite($v)) { $a[$k] = null; }
            elseif (!is_scalar($v) && $v !== null) { $a[$k] = null; }
        }
        return $a;
    }

    private function text(string $s): string
    {
        if ($s === '') { return ''; }
        if (!isset($this->redacted[$s])) {
            if (count($this->redacted) >= 4096) { $this->redacted = []; }
            $this->redactor ??= new LogRedactor(false, '', LogRedactor::environmentSecrets());
            $r = $this->redactor->line($s);
            $max = $this->fields->maxStringChars();
            $this->redacted[$s] = mb_strlen($r) > $max ? mb_substr($r, 0, $max) : $r;
        }
        return $this->redacted[$s];
    }

    /** The line as JSON, within max_line_bytes: its longest lists halved until it fits (`truncated`), else its scalars alone. */
    private function encode(array $line): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;
        $max = $this->fields->maxLineBytes();
        $json = json_encode($line, $flags);
        for ($i = 0; strlen($json) > $max && $i < 24; $i++) {
            if (!self::halveLongest($line)) { break; }
            $line['truncated'] = true;
            $json = json_encode($line, $flags);
        }
        if (strlen($json) > $max) {
            $line = array_filter($line, static fn($v): bool => !is_array($v)) + ['truncated' => true];
            $json = json_encode($line, $flags);
        }
        return $json;
    }

    /**
     * Halves the list that weighs most in $a (at any depth). False when there is none to halve.
     *
     * @param array<array-key, mixed> $a
     */
    private static function halveLongest(array &$a): bool
    {
        $best = null;
        $size = 0;
        $find = static function (array &$node, array $path) use (&$find, &$best, &$size): void {
            foreach ($node as $k => &$v) {
                if (!is_array($v)) { continue; }
                if (array_is_list($v) && count($v) > 1) {
                    $n = strlen((string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                    if ($n > $size) { $size = $n; $best = [...$path, $k]; }
                }
                $find($v, [...$path, $k]);
            }
        };
        $find($a, []);
        if ($best === null) { return false; }
        $ref = &$a;
        foreach ($best as $k) { $ref = &$ref[$k]; }
        $ref = array_slice($ref, 0, intdiv(count($ref), 2));
        return true;
    }
}
