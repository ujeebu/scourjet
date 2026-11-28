<?php
namespace App\Test\Eval\Corpus;

use App\Lib\Engine\Access\ReadError;
use App\Lib\Harvester\Corpus\Corpus;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\{AppShell, PageCache, RecipeFieldMapper, TransientFailure, UjeebuPageReader};

/**
 * The scrape layer's failure fixtures (test/fixtures/read-failures/failures.json): every failed page read the offline corpus
 * holds (blocked, timed out, the site did not answer, a block page, 402, 404, a rate limit...), grouped by what the provider
 * answered, one raw answer each with how often it was recorded, and the saved pages that are a JavaScript app's shell (one a
 * host, at most SHELLS); and how this checkout handles each: each fixture's
 * answer served to the real page reader for every request it makes (UjeebuPageReader over UjeebuProvider: its retries and
 * step-ups, with the parked read_retries off and on), and the error it ends with read as a failed read is read (its
 * Engine\Access\ReadError reason, whether it is a fact about the host, whether it is a passing failure: TransientFailure). The
 * reader's failure handling is tested on them by ReadFailureFixturesTest, apart from the battery replay; the replay answers
 * a page whose only recording is a failure with that failure.
 */
final class ReadFailureFixtures
{
    public const FILE = 'test/fixtures/read-failures/failures.json';
    /** At most this many app shells (one a host) join the fixtures. */
    private const SHELLS = 12;

    /** @return array{_note: string, recorded: int, fixtures: list<array<string, mixed>>} */
    public static function fromCorpus(Corpus $corpus): array
    {
        $groups = [];
        $recorded = 0;
        foreach ($corpus->allFailures() as $f) {
            $recorded++;
            $key = self::groupOf($f);
            $host = strtolower((string) parse_url(Corpus::urlOf($f), PHP_URL_HOST));
            if (!isset($groups[$key])) {
                $groups[$key] = ['id' => substr(sha1($key), 0, 12), 'kind' => self::label($f), 'path' => (string) ($f['path'] ?? ''), 'status' => isset($f['response']) ? (int) ($f['response']['status'] ?? 0) : null,
                    'count' => 0, 'hosts' => [], 'url' => Corpus::urlOf($f), 'params' => array_diff_key((array) ($f['params'] ?? []), ['url' => 1])]
                    + (isset($f['response']) ? ['response' => $f['response']] : ['error' => $f['error'] ?? []]);
            }
            $groups[$key]['count']++;
            if ($host !== '' && count($groups[$key]['hosts']) < 5 && !in_array($host, $groups[$key]['hosts'], true)) { $groups[$key]['hosts'][] = $host; }
        }
        // A JavaScript app's shell is a page the read gave (saved, not failed): one of each host's saved copies that is one.
        $shells = [];
        foreach ($corpus->allPages() as $p) {
            $host = strtolower((string) parse_url((string) $p['url'], PHP_URL_HOST));
            if (isset($shells[$host]) || count($shells) >= self::SHELLS || !str_starts_with((string) ($p['mode'] ?? ''), 'markdown') || !AppShell::is((string) $p['body'])) { continue; }
            $shells[$host] = ['id' => substr(sha1('app shell|' . $host), 0, 12), 'kind' => 'app shell', 'path' => '/markdown', 'status' => 200, 'count' => 1, 'hosts' => [$host],
                'url' => (string) $p['url'], 'params' => [], 'response' => ['status' => 200, 'credits' => (int) ($p['credits'] ?? 0), 'parsed' => ['markdown' => (string) $p['body']],
                    'headers' => ['Content-Type' => 'application/json']]];
        }
        $groups += array_combine(array_map(static fn(string $h): string => "shell|$h", array_keys($shells)), array_values($shells)) ?: [];
        $fixtures = array_values($groups);
        usort($fixtures, static fn(array $a, array $b): int => [$b['count'], $a['id']] <=> [$a['count'], $b['id']]);
        foreach ($fixtures as &$x) {
            $x['expect'] = ['read_retries_off' => self::outcome($x, false), 'read_retries_on' => self::outcome($x, true)];
        }
        unset($x);
        return ['_note' => 'Every failed page read the offline corpus held when exported (bin/corpus.php --failure-fixtures), grouped by what the provider answered: one raw answer each, how often it was recorded, and how the reader handled it then (its requests, the reason its error is read as). ReadFailureFixturesTest serves each answer to the reader again; a change to the reader\'s failure handling shows here. Export again to take in new failures.',
            'recorded' => $recorded, 'fixtures' => $fixtures];
    }

    /** What a failed read answered, as a group: its endpoint, its status (or its transport error) and its message, addresses and numbers aside. */
    private static function groupOf(array $f): string
    {
        $msg = self::message($f);
        $msg = (string) preg_replace(['#https?://\S+#', '/\b\d{4,}\b/', '/[0-9a-f]{16,}/'], ['<url>', '<n>', '<id>'], $msg);
        return ($f['path'] ?? '') . '|' . (isset($f['response']) ? (int) ($f['response']['status'] ?? 0) : 'error') . '|' . mb_substr(trim($msg), 0, 120);
    }

    /** The provider's own words in a failed read's answer (its error, its message, the start of its body), or its transport error. */
    public static function message(array $f): string
    {
        if (!isset($f['response'])) { return (string) ($f['error']['message'] ?? ''); }
        $p = $f['response']['parsed'] ?? null;
        if (is_array($p)) {
            foreach (['error', 'message'] as $k) { if (is_string($p[$k] ?? null) && $p[$k] !== '') { return $p[$k]; } }
            foreach (['markdown', 'fit_markdown'] as $k) { if (array_key_exists($k, $p)) { return 'a ' . $k . ' answer of ' . mb_strlen(trim((string) $p[$k])) . ' characters'; } }
            return (string) json_encode($p);
        }
        return 'a body of ' . strlen((string) ($f['response']['raw'] ?? '')) . ' bytes' . (PageCache::looksBlocked((string) ($f['response']['raw'] ?? '')) ? ' (a block page)' : '');
    }

    private static function label(array $f): string
    {
        $m = mb_strtolower(self::message($f));
        $s = isset($f['response']) ? (int) ($f['response']['status'] ?? 0) : null;
        return match (true) {
            $s === null => 'transport error',
            str_contains($m, 'bot verification') => 'bot verification page',
            str_contains($m, 'rate limit') || $s === 429 => 'rate limit',
            str_contains($m, 'did not answer') => 'the site did not answer',
            str_contains($m, 'block page') => 'block page',
            $s === 200 => 'empty page',
            (bool) preg_match('/answered (\d{3})|status code from url: (\d{3})/', $m, $x) => 'the site answered ' . (($x[1] ?? '') !== '' ? $x[1] : ($x[2] ?? '')),
            str_contains($m, 'could not be fetched') || str_contains($m, 'could not fetch') => 'could not be fetched',
            $s >= 500 => 'provider error',
            default => 'other',
        };
    }

    /**
     * How this checkout handles a fixture's answer: served for every request the real reader makes for the page, the
     * requests it made (their options: js, the proxy tier, a wait) and the error it ended with, read as a failed read is.
     * The fixtures were exported with fail_fast_reads off (on as committed since 1.0, tested apart: FailFastReadsTest),
     * so it stays off here.
     *
     * @param array<string, mixed> $x a fixture
     * @return array{requests: list<string>, read: bool, error: ?string, reason: ?string, host_fact: ?bool, transient: ?bool, app_shell: ?bool}
     */
    public static function outcome(array $x, bool $retries): array
    {
        $was = getenv(\App\Lib\Harvester\Parked::ENV);
        $wasOff = getenv(\App\Lib\Harvester\Parked::OFF_ENV);
        putenv(\App\Lib\Harvester\Parked::ENV . ($retries ? '=read_retries' : ''));
        putenv(\App\Lib\Harvester\Parked::OFF_ENV . ($retries ? '=fail_fast_reads' : '=read_retries,fail_fast_reads'));
        try {
            $http = new FixtureAnswer($x);
            $uj = new UjeebuProvider($http, new CostMeter(), 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
            $error = null;
            $read = false;
            if ($x['path'] === '/scrape') {
                try { $uj->fetch((string) $x['url'], array_intersect_key((array) $x['params'], ['js' => 1, 'proxy_type' => 1])); $read = true; } catch (\Throwable $e) { $error = $e->getMessage(); }
            } else {
                $llm = new FakeLlm();
                for ($i = 0; $i < 8; $i++) { $llm->pushExtract(['rows' => []]); }
                $reader = new UjeebuPageReader($uj, null, new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null));
                $reader->usePause(static function (int $ms): void {});
                try { $reader->read((string) $x['url'], [new Field('name')], 'listing'); $read = true; } catch (\Throwable $e) { $error = $e->getMessage(); }
            }
            $r = $error !== null ? ReadError::of($error) : null;
            $body = (string) ($x['response']['parsed']['markdown'] ?? $x['response']['raw'] ?? '');
            return ['requests' => $http->requests, 'read' => $read, 'error' => $error === null ? null : mb_substr((string) preg_replace('#https?://\S+#', '<url>', $error), 0, 160),
                'reason' => $r?->reason, 'host_fact' => $r?->hostFact(), 'transient' => $error === null ? null : TransientFailure::is($error),
                'app_shell' => ($x['status'] ?? null) === 200 ? AppShell::is($body) : null];
        } finally {
            putenv($was === false ? \App\Lib\Harvester\Parked::ENV : \App\Lib\Harvester\Parked::ENV . "=$was");
            putenv($wasOff === false ? \App\Lib\Harvester\Parked::OFF_ENV : \App\Lib\Harvester\Parked::OFF_ENV . "=$wasOff");
        }
    }
}
