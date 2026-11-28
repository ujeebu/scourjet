<?php
namespace App\Lib\Harvester\Corpus;

use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmAnswer, LlmCall, LlmRecorder, LlmReplay, ReplayTape, SearchCall};
use App\Lib\Harvester\Read\PageCache;

/**
 * The offline corpus: what live runs read and were answered, kept in one folder that every live run on this machine appends
 * to (the battery, the head-to-head, the canary, the app's own searches) and that no run ever deletes from, so the engine's
 * logic can be tested offline on real pages (bin/battery.php --replay, docs/regression.md "Frozen replay"). It holds:
 *
 * - pages/: each page text a read saved (PageCache's copies, the head-to-head's pages), with its URL, read mode (PageCache's
 *   mode: markdown, markdown-full, html-text, recipe:<name>, its fetch options) and read time, one copy per URL and mode;
 * - provider/: each search-provider answer (Ujeebu's /serp of every type, /serp/resolve, Serper, the crawl API: SearchCall),
 *   by its request key, with an index by what is searched (provider-q/: LlmReplay::searchQueryKey);
 * - failures/: each page read that failed or gave a block page, with the provider's raw answer (or the transport's error), per
 *   URL, by its request and what it answered (several failures of one request are kept apart: a timeout once, a 403 later);
 * - ai/: each AI answer, by its call's key (LlmCall::key), with indexes by its key with spend and time aside (ai-v/), by its
 *   content (ai-c/: LlmCall::contentKey, the page or the rows it was about) and by its purpose, kind and columns (ai-f/);
 * - searches/<dataset>/: what a replay needs to run a recorded search again: its dataset, its plans, its passes and their
 *   recordings (a battery case's, a canary's).
 *
 * Deduplicated by request: the first answer of a request is kept, a later one is not written (create-if-absent, safe across
 * processes). Writing never fails the caller: an error is swallowed and the entry is simply not kept.
 *
 * The folder is SJ_CORPUS_DIR (the environment: the paid tools and the searches' workers inherit it), else the git-ignored
 * settings file <storage>/settings/corpus.env (a SJ_CORPUS_DIR=... line) for the app's own searches (never under the test
 * suite's no-network guard); neither: no corpus. An offline replay (an active ReplayTape) keeps nothing.
 */
final class Corpus
{
    public const ENV = 'SJ_CORPUS_DIR';
    /** The storage's settings file that names the corpus for the app's own searches. */
    public const SETTINGS_FILE = 'settings/corpus.env';
    /** Longest failed page body kept (a block or error page is short; the rest is cut), as the recorder keeps it. */
    private const FAILURE_BODY_BYTES = 20000;

    private readonly string $dir;

    /** @var array<string, self> */
    private static array $open = [];
    /** @var array<string, ?string> storage => the corpus its settings file names */
    private static array $settings = [];

    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/');
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** The corpus live runs append to, or null: none configured, or an offline replay is playing (it keeps nothing). */
    public static function active(): ?self
    {
        if (ActiveLlmTape::get() instanceof ReplayTape) { return null; }
        $dir = self::configuredDir();
        return $dir === null ? null : (self::$open[$dir] ??= new self($dir));
    }

    /** SJ_CORPUS_DIR (set but empty: off), else the storage's settings file; null when neither names one. */
    public static function configuredDir(): ?string
    {
        $env = getenv(self::ENV);
        if (is_string($env)) { return trim($env) === '' ? null : rtrim(trim($env), '/'); }
        // The test suite (no network) writes to no corpus a settings file names: only to one its test names in the environment.
        if (getenv(\App\Lib\Net\NoNetwork::ENV) === '1') { return null; }
        $storage = rtrim((string) (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 4) . '/storage/scourjet'), '/');
        if (!array_key_exists($storage, self::$settings)) {
            $dir = null;
            foreach (@file("$storage/" . self::SETTINGS_FILE, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (preg_match('/^\s*' . self::ENV . '\s*=\s*"?([^"#]*?)"?\s*$/', (string) $line, $m) === 1 && trim($m[1]) !== '') { $dir = rtrim(trim($m[1]), '/'); }
            }
            self::$settings[$storage] = $dir;
        }
        return self::$settings[$storage];
    }

    // ── Pages ──

    /** Keeps a page text read live (not a block page), by its URL and read mode; true when it was new. */
    public function keepPage(string $url, string $mode, string $body, int $credits, int $readAt, string $source = ''): bool
    {
        try {
            if (trim($url) === '' || PageCache::looksBlocked($body)) { return false; }
            $data = gzencode((string) json_encode(['url' => trim($url), 'mode' => $mode, 'read_at' => $readAt, 'credits' => $credits, 'source' => $source, 'body' => $body],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 6);
            return $data !== false && $this->create($this->urlDir('pages', $url) . '/' . substr(sha1($mode), 0, 16) . '.json.gz', $data);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Every copy of a page the corpus holds, in any read mode.
     *
     * @return list<array{url: string, mode: string, body: string, credits: int, read_at: int, source: string}>
     */
    public function pageCopies(string $url): array
    {
        $out = [];
        foreach (glob($this->urlDir('pages', $url) . '/*.json.gz') ?: [] as $f) {
            $e = self::readGz($f);
            if (is_array($e) && is_string($e['body'] ?? null)) {
                $out[] = ['url' => (string) ($e['url'] ?? $url), 'mode' => (string) ($e['mode'] ?? ''), 'body' => $e['body'], 'credits' => (int) ($e['credits'] ?? 0),
                    'read_at' => (int) ($e['read_at'] ?? 0), 'source' => (string) ($e['source'] ?? '')];
            }
        }
        usort($out, static fn(array $a, array $b): int => [$a['read_at'], $a['mode']] <=> [$b['read_at'], $b['mode']]);
        return $out;
    }

    /** Every page copy the corpus holds. @return \Generator<array<string, mixed>> */
    public function allPages(): \Generator
    {
        foreach (glob($this->dir . '/pages/*/*/*.json.gz') ?: [] as $f) {
            $e = self::readGz($f);
            if (is_array($e) && is_string($e['body'] ?? null)) { yield $e; }
        }
    }

    // ── Provider answers ──

    /** Keeps a search-provider answer the provider gave live (SearchCall). */
    public function keepProviderAnswer(SearchCall $call, HttpResponse $response): bool
    {
        return $this->keepProvider(['key' => $call->key(), 'provider' => $call->provider, 'method' => strtoupper($call->method), 'path' => $call->endpoint,
            'params' => $call->params(), 'body' => $call->body(), 'response' => SearchCall::response($response), 'at' => self::now()]);
    }

    /**
     * Keeps a recorded provider answer (a recording's `search` line: key, provider, method, path, params, body, response). A
     * failure is not kept (a thrown error, a 5xx, a 429: the provider's passing trouble, not its answer).
     *
     * @param array<string, mixed> $r
     */
    public function keepProvider(array $r, string $source = ''): bool
    {
        try {
            $key = (string) ($r['key'] ?? '');
            $status = (int) ($r['response']['status'] ?? 0);
            if (preg_match('/^[0-9a-f]{64}$/', $key) !== 1 || !is_array($r['response'] ?? null) || $status >= 500 || $status === 429 || $status === 0) { return false; }
            $qk = LlmReplay::searchQueryKey((string) ($r['path'] ?? ''), (array) ($r['params'] ?? []), $r['body'] ?? null);
            $rec = ['key' => $key, 'query_key' => $qk, 'provider' => (string) ($r['provider'] ?? ''), 'method' => (string) ($r['method'] ?? 'GET'), 'path' => (string) ($r['path'] ?? ''),
                'params' => LlmRecorder::redacted((array) ($r['params'] ?? [])), 'body' => LlmRecorder::redacted($r['body'] ?? null), 'response' => $r['response'],
                'at' => (string) ($r['at'] ?? self::now()), 'source' => $source];
            $new = $this->create($this->keyPath('provider', $key) . '.json.gz', (string) gzencode((string) json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 6));
            $this->create($this->keyPath('provider-q', $qk), $key);
            return $new;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The answer kept for a provider request (its key), or null. @return ?array<string, mixed> */
    public function provider(string $key): ?array
    {
        return preg_match('/^[0-9a-f]{64}$/', $key) === 1 ? self::readGz($this->keyPath('provider', $key) . '.json.gz') : null;
    }

    /** The answer kept for the same search asked another way (LlmReplay::searchQueryKey), or null. @return ?array<string, mixed> */
    public function providerByQuery(string $queryKey): ?array
    {
        $key = preg_match('/^[0-9a-f]{64}$/', $queryKey) === 1 ? @file_get_contents($this->keyPath('provider-q', $queryKey)) : false;
        return is_string($key) ? $this->provider(trim($key)) : null;
    }

    // ── Failed page reads ──

    /** Keeps a page read that failed live, or gave a page the cache never saves (SearchCall::unsaved), with its raw answer. */
    public function keepReadFailure(SearchCall $call, ?HttpResponse $response, ?\Throwable $error = null): bool
    {
        $kept = null;
        if ($response !== null) {
            $kept = SearchCall::response($response);
            if (isset($kept['raw']) && strlen((string) $kept['raw']) > self::FAILURE_BODY_BYTES) { $kept['raw'] = mb_strcut((string) $kept['raw'], 0, self::FAILURE_BODY_BYTES); }
        }
        return $this->keepFailure(['key' => $call->key(), 'provider' => $call->provider, 'method' => strtoupper($call->method), 'path' => $call->endpoint, 'params' => $call->params(),
            'body' => $call->body(), 'at' => self::now()] + ($kept !== null ? ['response' => $kept] : ['error' => ['class' => $error !== null ? $error::class : '', 'message' => $error?->getMessage() ?? '']]));
    }

    /**
     * Keeps a recorded failed page read (a recording's `page` line: key, provider, method, path, params, body, and response or
     * error), under its URL; the same request with the same answer once.
     *
     * @param array<string, mixed> $r
     */
    public function keepFailure(array $r, string $source = ''): bool
    {
        try {
            $key = (string) ($r['key'] ?? '');
            $url = self::urlOf($r);
            if (preg_match('/^[0-9a-f]{64}$/', $key) !== 1 || $url === '' || (!is_array($r['response'] ?? null) && !is_array($r['error'] ?? null))) { return false; }
            $answer = is_array($r['response'] ?? null) ? ['response' => $r['response']] : ['error' => $r['error']];
            $id = substr(hash('sha256', $key . "\0" . json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 24);
            $rec = ['key' => $key, 'url' => $url, 'provider' => (string) ($r['provider'] ?? ''), 'method' => (string) ($r['method'] ?? 'GET'), 'path' => (string) ($r['path'] ?? ''),
                'params' => LlmRecorder::redacted((array) ($r['params'] ?? [])), 'body' => LlmRecorder::redacted($r['body'] ?? null)] + $answer
                + ['at' => (string) ($r['at'] ?? self::now()), 'source' => $source];
            return $this->create($this->urlDir('failures', $url) . "/$id.json.gz", (string) gzencode((string) json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 6));
        } catch (\Throwable) {
            return false;
        }
    }

    /** The failed reads kept for a page (every request of it), oldest first. @return list<array<string, mixed>> */
    public function failures(string $url): array
    {
        $out = [];
        foreach (glob($this->urlDir('failures', $url) . '/*.json.gz') ?: [] as $f) {
            $e = self::readGz($f);
            if (is_array($e)) { $out[] = $e; }
        }
        usort($out, static fn(array $a, array $b): int => [(string) ($a['at'] ?? ''), (string) ($a['key'] ?? '')] <=> [(string) ($b['at'] ?? ''), (string) ($b['key'] ?? '')]);
        return $out;
    }

    /** Every failed read the corpus holds. @return \Generator<array<string, mixed>> */
    public function allFailures(): \Generator
    {
        foreach (glob($this->dir . '/failures/*/*/*.json.gz') ?: [] as $f) {
            $e = self::readGz($f);
            if (is_array($e)) { yield $e; }
        }
    }

    /** The page a read is of: its url parameter, or its JSON body's. @param array<string, mixed> $r */
    public static function urlOf(array $r): string
    {
        $p = (array) ($r['params'] ?? []);
        $b = $r['body'] ?? null;
        return trim((string) ($p['url'] ?? (is_array($b) ? ($b['url'] ?? '') : '')));
    }

    // ── AI answers ──

    /** Keeps an AI answer a model gave live (not a failed call). */
    public function keepAnswer(LlmCall $call, LlmAnswer $answer): bool
    {
        if ($answer->error !== null || $answer->thrown !== null) { return false; }
        return $this->keepAi(['key' => $call->key(), 'purpose' => $call->purpose, 'caller' => $call->caller, 'model' => $call->model, 'kind' => $call->kind,
            'messages' => $call->normalisedMessages(), 'schema' => $call->schema, 'params' => $call->params(), 'answer' => $answer->toArray($call->model), 'at' => self::now()]);
    }

    /**
     * Keeps a recorded AI answer (a recording's `llm` line: key, purpose, caller, model, kind, messages, schema, params,
     * answer), by its key, with its indexes; a failed call is not kept.
     *
     * @param array<string, mixed> $e
     */
    public function keepAi(array $e, string $source = ''): bool
    {
        try {
            $key = (string) ($e['key'] ?? '');
            if (preg_match('/^[0-9a-f]{64}$/', $key) !== 1 || !is_array($e['answer'] ?? null) || is_array($e['answer']['error'] ?? null)) { return false; }
            $e = ['messages' => LlmRecorder::redacted((array) ($e['messages'] ?? [])), 'params' => LlmRecorder::redacted((array) ($e['params'] ?? []))] + $e;
            $call = self::callOf($e);
            $rec = ['key' => $key, 'purpose' => $call->purpose, 'caller' => (string) ($e['caller'] ?? ''), 'model' => $call->model, 'kind' => $call->kind,
                'messages' => $call->normalisedMessages(), 'schema' => $call->schema, 'params' => $call->params(), 'answer' => $e['answer'],
                'at' => (string) ($e['at'] ?? self::now()), 'source' => $source];
            $new = $this->create($this->keyPath('ai', $key) . '.json.gz', (string) gzencode((string) json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 6));
            $this->create($this->keyPath('ai-v', $call->volatileKey()), $key);
            $this->create($this->keyPath('ai-c', $call->contentKey()), $key);
            $this->create($this->dir . '/ai-f/' . self::shapeKey($call->purpose, $call->kind, LlmCall::schemaFingerprint($call->schema)) . "/$key", '');
            return $new;
        } catch (\Throwable) {
            return false;
        }
    }

    /** A kept AI entry as the call it answered. @param array<string, mixed> $e */
    public static function callOf(array $e): LlmCall
    {
        return new LlmCall((string) ($e['purpose'] ?? ''), (string) ($e['model'] ?? ''), (string) ($e['kind'] ?? ''), (array) ($e['messages'] ?? []),
            is_array($e['schema'] ?? null) ? $e['schema'] : null, (array) ($e['params'] ?? []), (string) ($e['caller'] ?? ''));
    }

    /** The AI entry kept under a call key, or null. @return ?array<string, mixed> */
    public function ai(string $key): ?array
    {
        return preg_match('/^[0-9a-f]{64}$/', $key) === 1 ? self::readGz($this->keyPath('ai', $key) . '.json.gz') : null;
    }

    /** The AI entry of the same call with spend and time aside (LlmCall::volatileKey), or null. @return ?array<string, mixed> */
    public function aiByVolatile(string $volatileKey): ?array
    {
        return $this->aiByIndex('ai-v', $volatileKey);
    }

    /** The AI entry of the same content asked under other instructions (LlmCall::contentKey), or null. @return ?array<string, mixed> */
    public function aiByContent(string $contentKey): ?array
    {
        return $this->aiByIndex('ai-c', $contentKey);
    }

    /** The keys of the AI entries of one purpose, kind and columns (LlmCall::schemaFingerprint), sorted. @return list<string> */
    public function aiKeysOfShape(string $purpose, string $kind, string $fingerprint): array
    {
        $out = array_map('basename', glob($this->dir . '/ai-f/' . self::shapeKey($purpose, $kind, $fingerprint) . '/*') ?: []);
        sort($out);
        return $out;
    }

    private function aiByIndex(string $index, string $k): ?array
    {
        $key = preg_match('/^[0-9a-f]{64}$/', $k) === 1 ? @file_get_contents($this->keyPath($index, $k)) : false;
        return is_string($key) ? $this->ai(trim($key)) : null;
    }

    private static function shapeKey(string $purpose, string $kind, string $fingerprint): string
    {
        return substr(sha1($purpose . "\0" . $kind . "\0" . $fingerprint), 0, 20);
    }

    // ── Recorded searches ──

    /**
     * Keeps what a replay needs to run a search again, from the storage it ran in: its dataset, its plans, its passes and
     * their recordings (a battery case's, a canary's). Kept again whole when it is kept again (its latest state).
     */
    public function keepSearch(string $storage, string $datasetId, string $source = ''): bool
    {
        try {
            $s = rtrim($storage, '/');
            if (preg_match('/^[0-9a-f]{8,32}$/', $datasetId) !== 1 || !is_file("$s/datasets/$datasetId.json")) { return false; }
            $to = "$this->dir/searches/$datasetId";
            self::copy("$s/datasets/$datasetId.json", "$to/dataset.json");
            foreach (glob("$s/plans/$datasetId/*.json") ?: [] as $f) { self::copy($f, "$to/plans/" . basename($f)); }
            foreach (glob("$s/runs/*.json") ?: [] as $f) {
                $r = json_decode((string) file_get_contents($f), true);
                if (is_array($r) && ($r['datasetId'] ?? null) === $datasetId) { self::copy($f, "$to/runs/" . basename($f)); }
            }
            foreach (glob("$s/llm-log/$datasetId/*.jsonl.gz") ?: [] as $f) { self::copy($f, "$to/llm-log/" . basename($f)); }
            if (is_file("$s/engine-v2/$datasetId.json")) { self::copy("$s/engine-v2/$datasetId.json", "$to/engine-v2.json"); }
            \App\Lib\Harvester\Repository\File\AtomicFile::write("$to/source.json", (string) json_encode(['source' => $source, 'storage' => $s, 'kept_at' => self::now()],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The folder of a kept search (dataset.json, plans/, runs/, llm-log/), or null. */
    public function search(string $datasetId): ?string
    {
        $d = "$this->dir/searches/$datasetId";
        return preg_match('/^[0-9a-f]{8,32}$/', $datasetId) === 1 && is_file("$d/dataset.json") ? $d : null;
    }

    // ── Seeding from what runs left ──

    /**
     * Takes in what a storage's searches recorded and saved: their passes' recordings (AI answers, provider answers, failed
     * reads), their saved pages and, for each, what a replay needs to run it again. $datasets: only these searches (a run
     * still going: only its finished ones); null: every search of the storage.
     *
     * @param ?list<string> $datasets
     * @return array{searches: int, pages: int, provider: int, failures: int, ai: int}
     */
    public function seedStorage(string $storage, string $source, ?array $datasets = null): array
    {
        $s = rtrim($storage, '/');
        $ids = $datasets ?? array_values(array_map(static fn(string $f): string => basename($f, '.json'), glob("$s/datasets/*.json") ?: []));
        $n = ['searches' => 0, 'pages' => 0, 'provider' => 0, 'failures' => 0, 'ai' => 0];
        foreach ($ids as $id) {
            foreach (glob("$s/llm-log/$id/*.jsonl.gz") ?: [] as $f) {
                foreach (LlmReplay::read($f) as $e) {
                    $t = (string) ($e['type'] ?? 'llm');
                    if ($t === 'llm' && $this->keepAi($e, "$source/$id")) { $n['ai']++; }
                    elseif ($t === 'search' && $this->keepProvider($e, "$source/$id")) { $n['provider']++; }
                    elseif ($t === 'page' && $this->keepFailure($e, "$source/$id")) { $n['failures']++; }
                }
            }
            foreach (glob("$s/cache/$id/*.json.gz") ?: [] as $f) {
                $e = self::readGz($f);
                if (is_array($e) && is_string($e['url'] ?? null) && is_string($e['body'] ?? null)
                    && $this->keepPage($e['url'], (string) ($e['mode'] ?? ''), $e['body'], (int) ($e['credits'] ?? 0), (int) ($e['fetched_at'] ?? 0), "$source/$id")) {
                    $n['pages']++;
                }
            }
            if ($this->keepSearch($s, $id, $source)) { $n['searches']++; }
        }
        return $n;
    }

    /** Takes in the pages a head-to-head run read (its pages/*.json: the URL, whether it loaded, its markdown). @return int pages new */
    public function seedHeadToHead(string $runDir): int
    {
        $n = 0;
        foreach (glob(rtrim($runDir, '/') . '/pages/*.json') ?: [] as $f) {
            $p = json_decode((string) file_get_contents($f), true);
            if (!is_array($p) || empty($p['ok']) || !is_string($p['url'] ?? null) || !is_string($p['markdown'] ?? null)) { continue; }
            $at = strtotime((string) ($p['read_at'] ?? ''), \App\Lib\Clock::now());
            if ($this->keepPage($p['url'], 'markdown', $p['markdown'], (int) ($p['credits'] ?? 0), $at === false ? 0 : $at, 'head-to-head:' . basename(rtrim($runDir, '/')) . '/' . ($p['arm'] ?? ''))) { $n++; }
        }
        return $n;
    }

    /** What the corpus holds. @return array{pages: int, page_urls: int, provider: int, failures: int, ai: int, searches: int, mb: float} */
    public function size(): array
    {
        $count = fn(string $pattern): int => count(glob($this->dir . '/' . $pattern) ?: []);
        $bytes = 0;
        foreach (['pages', 'provider', 'failures', 'ai', 'searches'] as $d) {
            if (is_dir("$this->dir/$d")) { $bytes += (int) trim((string) shell_exec('du -sb ' . escapeshellarg("$this->dir/$d") . ' 2>/dev/null | cut -f1')); }
        }
        return ['pages' => $count('pages/*/*/*.json.gz'), 'page_urls' => $count('pages/*/*'), 'provider' => $count('provider/*/*.json.gz'), 'failures' => $count('failures/*/*/*.json.gz'),
            'ai' => $count('ai/*/*.json.gz'), 'searches' => $count('searches/*/dataset.json'), 'mb' => round($bytes / 1048576, 1)];
    }

    // ── Files ──

    /** The time now, as the corpus keeps it (the engine's clock). */
    private static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now());
    }

    private function urlDir(string $kind, string $url): string
    {
        $u = sha1(trim($url));
        return "$this->dir/$kind/" . substr($u, 0, 2) . "/$u";
    }

    private function keyPath(string $kind, string $key): string
    {
        return "$this->dir/$kind/" . substr($key, 0, 2) . "/$key";
    }

    /** Writes $data at $path unless a file is there already (first wins, across processes); true when it wrote. */
    private function create(string $path, string $data): bool
    {
        if (is_file($path)) { return false; }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) { return false; }
        $tmp = $dir . '/.' . basename($path) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $data) !== strlen($data)) { @unlink($tmp); return false; }
        // A hard link fails when the name is taken: the first writer's copy stays.
        $ok = @link($tmp, $path);
        @unlink($tmp);
        return $ok;
    }

    private static function copy(string $from, string $to): void
    {
        if (!is_dir(dirname($to)) && !@mkdir(dirname($to), 0775, true) && !is_dir(dirname($to))) { throw new \RuntimeException('cannot make ' . dirname($to)); }
        $tmp = dirname($to) . '/.' . basename($to) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!@copy($from, $tmp) || !@rename($tmp, $to)) { @unlink($tmp); throw new \RuntimeException("cannot copy $from"); }
    }

    /** @return ?array<string, mixed> */
    private static function readGz(string $file): ?array
    {
        $raw = is_file($file) ? @file_get_contents($file) : false;
        $json = is_string($raw) ? @gzdecode($raw) : false;
        $e = is_string($json) ? json_decode($json, true) : null;
        return is_array($e) ? $e : null;
    }
}
