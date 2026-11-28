<?php
namespace App\Lib\Harvester\Llm;

use App\Lib\Harvester\Http\HttpResponse;

/**
 * Answers LLM calls from run recordings (LlmRecorder), by key; the model is never reached.
 *
 * - A key recorded several times (the same prompt asked again in the run) is answered in the
 *   order the run got its answers; past the last one, the last answer again (counted as reused).
 * - A recorded failure fails again (LlmReplayedError, same message).
 * - The fallback order is explicit and every answer is counted by how it was found:
 *   1. exact: the call's key (LlmCall::key), the prompt as recorded; then the same key with the
 *      spend and time a prompt carries left aside (LlmCall::volatileKey: a pass summary's credits
 *      and seconds, which a replay cannot give back), counted apart (`answered_volatile`) and
 *      still exact: the same instructions about the same content;
 *   2. content (modes CONTENT and NEAREST): the call's content key (LlmCall::contentKey: purpose,
 *      kind, schema fingerprint and the text that is not the system prompt, a page or a batch of
 *      rows). A prompt edit keeps the recorded answer for the same page reachable, so the replay
 *      is not blinded; the answer may not reflect the new prompt, so each one is counted
 *      (`answered_content`, per purpose) with the prompt key it was asked under (`content_prompts`,
 *      what a canary must have seen: bin/canary.php), and reported;
 *   3. similar (modes CONTENT and NEAREST): the recorded call of the same purpose, kind and schema
 *      fingerprint, not served yet, whose content shares at least SIMILAR of its words with the
 *      call's (a page rendered with a few more words: a link list, an embed's title), and clearly
 *      more than any other recorded call (SIMILAR_MARGIN). Counted apart (`answered_similar`), and
 *      flagged like a content-keyed answer.
 * - A call found neither way is a miss: the call fails (LlmReplayMiss) and is counted per purpose.
 *   A replay never answers from a stand-in. Misses come from changed pages or schemas, or from
 *   calls the run never made; stats() says which purposes missed and which recorded answers went
 *   unused, so you know what to record again.
 * - Mode NEAREST (diagnosis only): a miss is answered with the recorded call of the same purpose,
 *   model and kind whose text is closest (word overlap); it still counts as a miss.
 *
 * A run that stopped on its deadline or its credit limit stopped where no replay can: a replay
 * takes no time and pays nothing for its saved pages, so it goes on past the run's last call.
 * When told so (stoppedOnLimit()), a call missed once every recorded call of its purpose and
 * caller was served (a search: once every recorded search was) is beyond the run's stop, counted
 * apart (`beyond_stop`), not as a hole in the recording. It gets an empty answer: the run read
 * nothing more there (a page's later parts give no entry, the evaluator no query), as the stop
 * left it. Throwing instead would fail the whole page whose first parts the run did read, and
 * lose their rows. A search beyond the stop fails, as a miss does: an empty answer would be a
 * search that found nothing, which the pass summary (and its self-check's prompt) would list.
 *
 * Search-provider answers (SearchCall) are served the same way, by request key and in order; a
 * search the recording does not hold fails (SearchReplayMiss) and is counted per endpoint. So
 * are the page reads the run's saved pages do not hold (a read that failed, or gave a block
 * page: SearchCall::page): each is answered again as the run got it, and every other read is
 * left to the replay's transport (the saved pages). The states the passes started from are read
 * back with states().
 */
final class LlmReplay implements ReplayTape, TimeMarks, RecordedModels
{
    /** Exact keys only. */
    public const EXACT = 'exact';
    /** Exact keys, then content keys (the default of the suite and bin/replay-run.php). */
    public const CONTENT = 'content';
    /** Exact, content, then the nearest recorded call (diagnosis only). */
    public const NEAREST = 'nearest';

    /** The fallback order of each mode, as reported. */
    public const ORDER = [self::EXACT => ['exact'], self::CONTENT => ['exact', 'content', 'similar'], self::NEAREST => ['exact', 'content', 'similar', 'nearest']];

    /** The least share of words (Jaccard, over word sets) a similar recorded call shares with the call. */
    public const SIMILAR = 0.9;
    /** How far ahead of the next recorded call the similar one must be. */
    public const SIMILAR_MARGIN = 0.05;

    /** @var list<array<string,mixed>> the recorded LLM entries, in run order */
    private array $entries = [];
    /** @var array<string, list<int>> key => entries, in run order */
    private array $byKey = [];
    /** @var array<string, list<int>> volatile key => entries, in run order */
    private array $byVolatile = [];
    /** @var array<string, list<int>> content key => entries, in run order */
    private array $byContent = [];
    /** @var array<int, true> entries served */
    private array $served = [];
    private bool $truncated = false;
    private int $recorded = 0;
    /** @var array<string, mixed> */
    private array $stats = ['calls' => 0, 'answered' => 0, 'answered_exact' => 0, 'answered_volatile' => 0, 'answered_content' => 0, 'answered_similar' => 0, 'misses' => 0, 'reused' => 0, 'nearest' => 0,
        'missed_by_purpose' => [], 'missed_callers' => [], 'content_by_purpose' => [], 'content_prompts' => [], 'missed_closest' => [],
        'beyond_stop' => 0, 'beyond_stop_by_purpose' => [], 'pinned_model' => 0, 'pinned_by_purpose' => []];
    /** @var list<array{purpose:string, model:string, kind:string, caller:string}> */
    private array $missed = [];
    /** @var array<string, list<array<string,mixed>>> search key => recorded answers, in run order */
    private array $searches = [];
    /** @var array<string, int> */
    private array $searchServed = [];
    /** @var array<string, mixed> */
    private array $searchStats = ['calls' => 0, 'answered' => 0, 'answered_exact' => 0, 'answered_query' => 0, 'misses' => 0, 'beyond_stop' => 0, 'reused' => 0, 'missed_by_path' => [], 'missed' => []];

    /** Every recorded search was served (by its exact request or by its words). */
    private function searchesExhausted(): bool
    {
        foreach ($this->searches as $key => $entries) {
            if (($this->searchServed[$key] ?? 0) < count($entries)) {
                $qk = self::searchQueryKey((string) ($entries[0]['path'] ?? ''), (array) ($entries[0]['params'] ?? []), $entries[0]['body'] ?? null);
                if (($this->searchQueryServed[$qk] ?? 0) + ($this->searchServed[$key] ?? 0) < count($entries)) { return false; }
            }
        }
        return true;
    }
    /** @var list<array<string,mixed>> */
    private array $states = [];
    /** @var list<?string> when each recorded pass's start state was written (its line's `at`) */
    private array $stateAt = [];
    /** When the recording's first line was written (its `at`), or null. */
    private ?string $firstAt = null;
    /** @var list<bool> each recorded pass keeps its time marks (a recording made since TimeMarks) */
    private array $keepsMarks = [];
    /** @var list<array<string, array{calls:int, checks:int}>> each recorded pass's marks: where the run passed them */
    private array $marks = [];
    /** The replayed pass running (its start state asked for): -1 before the first. */
    private int $pass = -1;
    /** Recorded calls served since the replayed pass started. */
    private int $passServed = 0;
    /** @var array<string, int> mark => times asked since the last call served */
    private array $markChecks = [];
    /** @var array<string, true> marks the replayed pass has passed */
    private array $marksPassed = [];

    /** @param list<array<string,mixed>> $entries */
    private function __construct(array $entries, private readonly string $mode)
    {
        foreach ($entries as $e) {
            if (!empty($e['truncated'])) { $this->truncated = true; continue; }
            if ($this->firstAt === null && is_string($e['at'] ?? null)) { $this->firstAt = $e['at']; }
            $type = (string) ($e['type'] ?? 'llm');
            if ($type === 'state') {
                $this->states[] = (array) ($e['state'] ?? []);
                $this->stateAt[] = is_string($e['at'] ?? null) ? $e['at'] : null;
                $this->keepsMarks[] = !empty($e['marks']);
                $this->marks[] = [];
                continue;
            }
            if ($type === 'mark') {
                $p = max(0, count($this->states) - 1);
                if (is_string($e['mark'] ?? null) && !isset($this->marks[$p][$e['mark']])) {
                    $this->marks[$p][$e['mark']] = ['calls' => (int) ($e['calls'] ?? 0), 'checks' => (int) ($e['checks'] ?? 1)];
                }
                continue;
            }
            // A saved page read's timing (LlmRecorder: `read`): the saved pages answer it, nothing here does.
            if ($type === 'read' || !is_string($e['key'] ?? null)) { continue; }
            if ($type === 'page') {
                // A page read the run's saved pages do not hold (it failed, or gave a block page): answered again as it was.
                $this->pages[$e['key']][] = $e;
                continue;
            }
            if ($type === 'search') {
                $this->searches[$e['key']][] = $e;
                $this->searchByQuery[self::searchQueryKey((string) ($e['path'] ?? ''), (array) ($e['params'] ?? []), $e['body'] ?? null)][] = $e;
                continue;
            }
            $i = count($this->entries);
            $this->entries[] = $e;
            $this->byKey[$e['key']][] = $i;
            $recorded = self::recordedCall($e);
            $this->byVolatile[$recorded->volatileKey()][] = $i;
            $this->byContent[$recorded->contentKey()][] = $i;
            $this->recorded++;
        }
    }

    /** A recorded line as the call it answered (its key fields). */
    private static function recordedCall(array $e): LlmCall
    {
        return new LlmCall((string) ($e['purpose'] ?? ''), (string) ($e['model'] ?? ''), (string) ($e['kind'] ?? ''),
            (array) ($e['messages'] ?? []), is_array($e['schema'] ?? null) ? $e['schema'] : null, (array) ($e['params'] ?? []));
    }

    /** @var array<string, int> recording file => the lines read before it turned out corrupt */
    private array $corrupt = [];

    /** @param list<string> $files recordings, in run order */
    public static function fromFiles(array $files, string $mode = self::EXACT): self
    {
        $entries = [];
        $corrupt = [];
        foreach ($files as $f) {
            [$lines, $after] = self::readChecked($f);
            array_push($entries, ...$lines);
            if ($after !== null) { $corrupt[basename($f)] = $after; }
        }
        $replay = new self($entries, isset(self::ORDER[$mode]) ? $mode : self::EXACT);
        $replay->corrupt = $corrupt;
        return $replay;
    }

    /** A recording's lines (every gzip member), up to where it is corrupt. @return list<array<string,mixed>> */
    public static function read(string $file): array
    {
        return self::readChecked($file)[0];
    }

    /**
     * A recording's lines, and the number read before it turned out corrupt (a gzip member that
     * fails to decompress, a line that is not JSON, a last line cut short), or null when whole.
     *
     * @return array{0: list<array<string,mixed>>, 1: ?int}
     */
    public static function readChecked(string $file): array
    {
        $h = @gzopen($file, 'rb');
        if ($h === false) {
            throw new \RuntimeException("cannot read the LLM recording $file");
        }
        $out = [];
        $buf = '';
        $broken = false;
        while (!$broken && !@gzeof($h)) {
            $chunk = @gzread($h, 1 << 20);
            if ($chunk === false || $chunk === '') { $broken = !@gzeof($h) || $chunk === false; break; }
            $buf .= $chunk;
            while (($nl = strpos($buf, "\n")) !== false) {
                $line = substr($buf, 0, $nl);
                $buf = (string) substr($buf, $nl + 1);
                $e = json_decode($line, true);
                if (!is_array($e)) { $broken = true; break; }
                $out[] = $e;
            }
        }
        @gzclose($h);
        // Every line ends with a newline: anything left over is a line cut short.
        if (!$broken && trim($buf) !== '') { $broken = true; }
        return [$out, $broken ? count($out) : null];
    }

    public function play(LlmCall $call, callable $live): LlmAnswer
    {
        $this->pendingRead = null;
        $this->stats['calls']++;
        $exact = $this->byKey[$call->key()] ?? [];
        if ($exact !== []) {
            $this->stats['answered_exact']++;
            return $this->serve($exact, $call);
        }
        if (($volatile = $this->byVolatile[$call->volatileKey()] ?? []) !== []) {
            // The prompt as recorded, its spend and time aside (a replay pays nothing): still exact.
            $this->stats['answered_exact']++;
            $this->stats['answered_volatile']++;
            return $this->serve($volatile, $call);
        }
        if ($this->mode !== self::EXACT && ($content = $this->byContent[$call->contentKey()] ?? []) !== []) {
            // The same content asked under other instructions: the recorded answer, flagged.
            $this->stats['answered_content']++;
            $this->stats['content_by_purpose'][$call->purpose] = ($this->stats['content_by_purpose'][$call->purpose] ?? 0) + 1;
            $this->stats['content_prompts'][$call->purpose . ':' . $call->promptKey()] = true;
            return $this->serve($content, $call);
        }
        if ($this->mode !== self::EXACT && ($similar = $this->similar($call)) !== null) {
            $this->stats['answered_similar']++;
            $this->stats['content_by_purpose'][$call->purpose] = ($this->stats['content_by_purpose'][$call->purpose] ?? 0) + 1;
            $this->stats['content_prompts'][$call->purpose . ':' . $call->promptKey()] = true;
            return $this->serve([$similar], $call);
        }
        if ($this->stoppedOnLimit && $this->exhausted($call->purpose, $call->caller)) {
            $this->stats['beyond_stop']++;
            $this->stats['beyond_stop_by_purpose'][$call->purpose] = ($this->stats['beyond_stop_by_purpose'][$call->purpose] ?? 0) + 1;
            $empty = self::emptyOf($call->schema);
            return new LlmAnswer($empty === null ? '' : (string) json_encode($empty), $empty, 0, 0, true);
        }
        $this->stats['misses']++;
        $this->stats['missed_by_purpose'][$call->purpose] = ($this->stats['missed_by_purpose'][$call->purpose] ?? 0) + 1;
        if ($call->caller !== '') {
            $this->stats['missed_callers'][$call->purpose . ' (' . $call->caller . ')'] = true;
        }
        $this->missed[] = ['purpose' => $call->purpose, 'model' => $call->model, 'kind' => $call->kind, 'caller' => $call->caller];
        // For diagnosis (missedCalls()): the call as asked, and the recorded call closest to it.
        [$near, $nearShare] = $this->closest($call, false);
        if (count($this->missedCalls) < self::MISSED_KEPT) {
            $this->missedCalls[] = ['purpose' => $call->purpose, 'caller' => $call->caller, 'model' => $call->model, 'kind' => $call->kind,
                'messages' => $call->normalisedMessages(), 'schema' => $call->schema, 'params' => $call->params(),
                'closest' => $near === null ? null : ['share' => round($nearShare, 4), 'model' => $this->entries[$near]['model'] ?? null,
                    'messages' => $this->entries[$near]['messages'] ?? [], 'schema' => $this->entries[$near]['schema'] ?? null, 'params' => $this->entries[$near]['params'] ?? []]];
        }
        if ($this->mode !== self::EXACT) {
            // How close the recording came: a page whose text changed a little, or another page.
            $share = $nearShare;
            $band = $share >= self::SIMILAR ? '90-100%' : ($share >= 0.7 ? '70-90%' : ($share >= 0.4 ? '40-70%' : 'under 40%'));
            $this->stats['missed_closest'][$call->purpose][$band] = ($this->stats['missed_closest'][$call->purpose][$band] ?? 0) + 1;
        }
        if ($this->mode === self::NEAREST && ($near = $this->nearest($call)) !== null) {
            $this->stats['nearest']++;
            return LlmAnswer::fromArray((array) $near['answer']);
        }
        throw new LlmReplayMiss("the LLM recording holds no answer for this {$call->purpose} call ({$call->kind}, {$call->model}"
            . ($call->caller !== '' ? ", asked by {$call->caller}" : '') . '): its prompt, schema, model or parameters changed, or the run never made it');
    }

    /**
     * The next entry of $candidates not served yet, in run order; past the last one, the last
     * again (counted as reused: the replay asked more often than the run did).
     *
     * @param list<int> $candidates
     */
    private function serve(array $candidates, ?LlmCall $call = null): LlmAnswer
    {
        $pick = null;
        foreach ($candidates as $i) {
            if (!isset($this->served[$i])) { $pick = $i; break; }
        }
        if ($pick === null) {
            $this->stats['reused']++;
            $pick = $candidates[count($candidates) - 1];
            if ($call !== null && count($this->reusedCalls) < self::MISSED_KEPT) {
                $content = implode("\n", array_column(array_filter($call->normalisedMessages(), static fn(array $m): bool => $m['role'] !== 'system'), 'content'));
                $this->reusedCalls[] = ['purpose' => $call->purpose, 'caller' => $call->caller, 'content' => mb_substr($content, 0, 300), 'recorded' => count($candidates)];
            }
        }
        $this->served[$pick] = true;
        $this->stats['answered']++;
        $this->reached();
        return LlmAnswer::fromArray((array) $this->entries[$pick]['answer']);
    }

    private bool $stoppedOnLimit = false;

    /** The run stopped on its deadline or credit limit: misses past its last recorded calls are beyond its stop. */
    public function stoppedOnLimit(bool $stopped = true): void
    {
        $this->stoppedOnLimit = $stopped;
    }

    /**
     * An answer of the schema's shape that says nothing: every property empty (no rows, no query).
     * Null for a completion (no schema): its empty text.
     *
     * @return array<string, mixed>|null
     */
    public static function emptyOf(?array $schema): ?array
    {
        if ($schema === null) { return null; }
        $out = [];
        foreach ((array) ($schema['properties'] ?? []) as $name => $p) {
            $out[$name] = match ($p['type'] ?? 'string') {
                'array', 'object' => [], 'boolean' => false, 'number', 'integer' => 0, default => '',
            };
        }
        return $out;
    }

    /** Every recorded call of this purpose and caller was served (none left the run could still give). */
    private function exhausted(string $purpose, string $caller): bool
    {
        foreach ($this->entries as $i => $e) {
            if (!isset($this->served[$i]) && ($e['purpose'] ?? '') === $purpose && ($caller === '' || ($e['caller'] ?? '') === $caller)) { return false; }
        }
        return true;
    }

    /** @var list<array<string, mixed>> calls asked more often than the run asked them (their last answer reused) */
    private array $reusedCalls = [];

    /** The calls asked more often than the run asked them, with the start of their content. @return list<array<string, mixed>> */
    public function reusedCalls(): array
    {
        return $this->reusedCalls;
    }

    /** At most this many missed calls are kept for diagnosis. */
    private const MISSED_KEPT = 50;
    /** @var list<array<string, mixed>> the missed calls, as asked, each with the closest recorded call of its purpose */
    private array $missedCalls = [];

    /**
     * The calls the recording could not answer (at most MISSED_KEPT), as asked, each with the
     * recorded call of the same purpose, kind and columns whose content is closest: what to diff
     * to see why a replay misses (bin/replay-run.php --misses=FILE).
     *
     * @return list<array<string, mixed>>
     */
    public function missedCalls(): array
    {
        return $this->missedCalls;
    }

    /**
     * The recorded LLM calls no call of the replay asked for: what the run read that the replay
     * did not (a page it could not open, a call it never made), each with the start of its content.
     *
     * @return list<array{purpose: string, caller: string, content: string}>
     */
    public function unusedCalls(): array
    {
        $out = [];
        foreach ($this->entries as $i => $e) {
            if (isset($this->served[$i])) { continue; }
            $content = implode("\n", array_map(static fn(array $m): string => (string) ($m['content'] ?? ''),
                array_filter((array) ($e['messages'] ?? []), static fn(array $m): bool => ($m['role'] ?? '') !== 'system')));
            $out[] = ['purpose' => (string) ($e['purpose'] ?? ''), 'caller' => (string) ($e['caller'] ?? ''), 'content' => mb_substr($content, 0, 300)];
        }
        return $out;
    }

    /** @var array<int, array<string, true>> entry => the words of its content (built on first use) */
    private array $contentWords = [];

    /** The recorded entry not served yet whose content is clearly the most like the call's, above SIMILAR; or null. */
    private function similar(LlmCall $call): ?int
    {
        [$best, $bestScore, $second] = $this->closest($call, true);
        return $best !== null && $bestScore >= self::SIMILAR && $bestScore - $second >= self::SIMILAR_MARGIN ? $best : null;
    }

    /**
     * The recorded entry of the same purpose, kind and schema fingerprint whose content shares the
     * most words with the call's, its share and the next best share.
     *
     * @return array{0: ?int, 1: float, 2: float}
     */
    private function closest(LlmCall $call, bool $unservedOnly): array
    {
        $fp = LlmCall::schemaFingerprint($call->schema);
        $content = static fn(array $messages): string => implode("\n", array_map(static fn(array $m): string => (string) ($m['content'] ?? ''),
            array_filter($messages, static fn(array $m): bool => ($m['role'] ?? '') !== 'system')));
        $words = self::words($content($call->normalisedMessages()));
        if ($words === []) { return [null, 0.0, 0.0]; }
        $best = null;
        $bestScore = 0.0;
        $second = 0.0;
        foreach ($this->entries as $i => $e) {
            if (($unservedOnly && isset($this->served[$i])) || ($e['purpose'] ?? '') !== $call->purpose || ($e['kind'] ?? '') !== $call->kind
                || LlmCall::schemaFingerprint(is_array($e['schema'] ?? null) ? $e['schema'] : null) !== $fp) { continue; }
            $other = $this->contentWords[$i] ??= self::words($content((array) ($e['messages'] ?? [])));
            $union = count($words + $other);
            $score = $union === 0 ? 0.0 : count(array_intersect_key($words, $other)) / $union;
            if ($score > $bestScore) { [$second, $bestScore, $best] = [$bestScore, $score, $i]; } elseif ($score > $second) { $second = $score; }
        }
        return [$best, $bestScore, $second];
    }

    /** @var array<string, list<array<string,mixed>>> search query key => recorded answers, in run order */
    private array $searchByQuery = [];
    /** @var array<string, int> */
    private array $searchQueryServed = [];

    /**
     * A search's fallback key: the endpoint and what is searched (its words, its type, its page),
     * without the other parameters (a device, a language or a location written another way). A
     * resolve is keyed by its body only. Used when the exact request misses, and counted apart.
     */
    public static function searchQueryKey(string $endpoint, array $params, mixed $body): string
    {
        $q = [];
        foreach (['search', 'q', 'query', 'search_type', 'type', 'page'] as $k) {
            if (isset($params[$k]) && is_scalar($params[$k]) && (string) $params[$k] !== '') { $q[$k] = mb_strtolower(trim((string) $params[$k])); }
        }
        if (isset($q['page']) && $q['page'] === '1') { unset($q['page']); }
        if (($q['search_type'] ?? '') === 'search') { unset($q['search_type']); }
        return hash('sha256', (string) json_encode([$endpoint, $q, $q === [] ? LlmCall::canonical($body) : null], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public function search(SearchCall $call, callable $live): HttpResponse
    {
        $this->pendingRead = null;
        $this->searchStats['calls']++;
        $key = $call->key();
        $entries = $this->searches[$key] ?? [];
        if ($entries === [] && $this->mode !== self::EXACT) {
            $qk = self::searchQueryKey($call->endpoint, $call->params(), $call->body());
            $byQuery = $this->searchByQuery[$qk] ?? [];
            if ($byQuery !== []) {
                $i = $this->searchQueryServed[$qk] ?? 0;
                if ($i >= count($byQuery)) { $this->searchStats['reused']++; }
                $this->searchQueryServed[$qk] = $i + 1;
                $this->searchStats['answered']++;
                $this->searchStats['answered_query']++;
                $this->reached();
                return self::searchAnswer($byQuery[min($i, count($byQuery) - 1)]);
            }
        }
        if ($entries === [] && $this->stoppedOnLimit && $this->searchesExhausted()) {
            $this->searchStats['beyond_stop']++;
            throw new SearchReplayMiss("the run stopped on its deadline or credit limit before this search ({$call->endpoint}): the replay went further than the run");
        }
        if ($entries === []) {
            $this->searchStats['misses']++;
            $this->searchStats['missed_by_path'][$call->endpoint] = ($this->searchStats['missed_by_path'][$call->endpoint] ?? 0) + 1;
            $q = $call->params()['search'] ?? null;
            $this->searchStats['missed'][] = trim($call->endpoint . ' ' . (is_scalar($q) ? (string) $q : '') . ' ' . (string) ($call->params()['search_type'] ?? ''));
            throw new SearchReplayMiss("the run's recording holds no answer for this search ({$call->method} {$call->endpoint}"
                . (is_scalar($q) ? ", \"$q\"" : '') . '): its request changed, or the run never made it');
        }
        $i = $this->searchServed[$key] ?? 0;
        if ($i >= count($entries)) { $this->searchStats['reused']++; }
        $this->searchServed[$key] = $i + 1;
        $this->searchStats['answered']++;
        $this->searchStats['answered_exact']++;
        $this->reached();
        return self::searchAnswer($entries[min($i, count($entries) - 1)]);
    }

    /** @var array<string, list<array<string,mixed>>> page read key => the run's recorded reads of it that its saved pages do not hold, in run order */
    private array $pages = [];
    /** @var array<string, int> */
    private array $pageServed = [];
    /** @var array{answered: int} */
    private array $pageStats = ['answered' => 0];

    /**
     * A page read the run made and its saved pages do not hold (a failure, a block page) is
     * answered as the run got it, in order: its status, body and credits, or its error again, so
     * the engine steps up, pauses a host or reports it blocked as the run did. Any other read goes
     * to $live() (the replay's transport: the saved page, or a refusal). A recording made before
     * page reads were kept holds none, and every read goes to $live() as before.
     */
    public function page(SearchCall $call, callable $live): HttpResponse
    {
        $key = $call->key();
        // One read of a page is its calls one after the other (a plain call, then with js, then on a higher proxy tier):
        // the saved copy it ended with carries the credits of all of them (Read\UjeebuPageReader meters the whole read).
        $read = $call->endpoint . ' ' . (string) ($call->params()['url'] ?? (is_array($call->body()) ? ($call->body()['url'] ?? '') : ''));
        if (($this->pendingRead['read'] ?? null) !== $read) { $this->pendingRead = null; }
        $entries = $this->pages[$key] ?? [];
        if ($entries === [] && ($bare = self::withoutCountry($call)) !== null && isset($this->pages[$bare->key()])) {
            // A read the run made before page reads carried their country (Read\PageCountry) is kept without it.
            $key = $bare->key();
            $entries = $this->pages[$key];
        }
        $i = $this->pageServed[$key] ?? 0;
        if ($i < count($entries)) {
            $this->pageServed[$key] = $i + 1;
            $this->pageStats['answered']++;
            $this->reached();
            $credits = (float) ($entries[$i]['response']['credits'] ?? 0);
            $this->pendingRead = ['read' => $read, 'credits' => (float) ($this->pendingRead['credits'] ?? 0) + $credits];
            return self::searchAnswer($entries[$i]);
        }
        $owed = (float) ($this->pendingRead['credits'] ?? 0);
        $this->pendingRead = null;
        $resp = $live();
        // The saved copy this read ended with already counts its failed calls, now answered with their own credits: what is left is its own.
        $billed = $resp->header('Ujb-credits');
        if ($owed > 0 && $resp->ok() && $billed !== null && is_numeric($billed)) {
            return new HttpResponse($resp->status, $resp->body, array_filter(['Content-Type' => $resp->header('Content-Type'),
                'Ujb-credits' => (string) max(0, (int) round((float) $billed - $owed))], static fn($v): bool => $v !== null));
        }
        return $resp;
    }

    /** $call without the country it is read from (its parameter, or its JSON body's field), null when it carries none. */
    private static function withoutCountry(SearchCall $call): ?SearchCall
    {
        $p = \App\Lib\Harvester\Read\PageCountry::PARAM;
        $body = $call->body();
        $inBody = is_array($body) && array_key_exists($p, $body);
        if (!array_key_exists($p, $call->params) && !$inBody) { return null; }
        return new SearchCall($call->provider, $call->method, $call->endpoint, array_diff_key($call->params, [$p => true]),
            $inBody ? (string) json_encode(array_diff_key($body, [$p => true]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $call->body);
    }

    /** @var ?array{read: string, credits: float} the page read whose failed calls were just answered, and their credits */
    private ?array $pendingRead = null;

    /** A recorded search's answer: its response, or its failure again. */
    private static function searchAnswer(array $e): HttpResponse
    {
        if (is_array($e['error'] ?? null)) {
            throw new LlmReplayedError((string) ($e['error']['message'] ?? ''), (string) ($e['error']['class'] ?? ''));
        }
        return SearchCall::fromRecord((array) ($e['response'] ?? []));
    }

    /** A replay keeps no state: a pass starts (its time marks count its served calls from here). */
    public function state(array $state): void
    {
        $this->pass = min($this->pass + 1, max(0, count($this->states) - 1));
        $this->passServed = 0;
        $this->markChecks = [];
        $this->marksPassed = [];
    }

    /**
     * Passed where the run passed it: once as many of the pass's recorded calls were served as the
     * run had made, and the mark asked as often since the last of them. A mark the run's pass never
     * passed is never passed here; a pass recorded before marks were kept reads the clock ($onClock).
     */
    public function passed(string $mark, bool $onClock): bool
    {
        if ($this->pass < 0 || !($this->keepsMarks[$this->pass] ?? false)) { return $onClock; }
        if (isset($this->marksPassed[$mark])) { return true; }
        $this->markChecks[$mark] = ($this->markChecks[$mark] ?? 0) + 1;
        $at = $this->marks[$this->pass][$mark] ?? null;
        if ($at === null) { return false; }
        if ($this->passServed > $at['calls'] || ($this->passServed === $at['calls'] && $this->markChecks[$mark] >= $at['checks'])) {
            $this->marksPassed[$mark] = true;
            return true;
        }
        return false;
    }

    /** A recorded call was served: the marks count their checks from it. */
    private function reached(): void
    {
        $this->passServed++;
        $this->markChecks = [];
    }

    /** The purposes the recorded LLM calls were made under (a call that failed included), sorted. @return list<string> */
    /** @var array<string, array{model: string, answered: ?string}|false>|null by purpose and caller (and purpose alone: "*"), false: more than one */
    private ?array $models = null;

    /**
     * The model the recorded calls of $purpose asked by $caller were made with, and the one that answered them (RecordedModels):
     * a replay asks it, whatever model the engine names now. A caller the recording does not name: its purpose's.
     */
    public function recordedModel(string $purpose, string $caller, ?string $named = null): ?array
    {
        if ($this->models === null) {
            $this->models = [];
            foreach ($this->entries as $e) {
                if (!is_string($e['model'] ?? null) || $e['model'] === '') { continue; }
                $pair = ['model' => $e['model'], 'answered' => is_string($e['answer']['model'] ?? null) && $e['answer']['model'] !== '' ? $e['answer']['model'] : null];
                foreach ([(string) ($e['purpose'] ?? '') . "\0" . (string) ($e['caller'] ?? ''), (string) ($e['purpose'] ?? '') . "\0*"] as $k) {
                    $this->models[$k] = !array_key_exists($k, $this->models) ? $pair : ($this->models[$k] === $pair ? $pair : false);
                }
            }
        }
        $hit = $this->models[$purpose . "\0" . $caller] ?? $this->models[$purpose . "\0*"] ?? null;
        if (!is_array($hit)) { return null; }
        // A call the engine names another model for, asked on the recording's (stats: pinned_model, by purpose).
        if ($named !== null && $named !== $hit['model']) {
            $this->stats['pinned_model']++;
            $this->stats['pinned_by_purpose'][$purpose] = ($this->stats['pinned_by_purpose'][$purpose] ?? 0) + 1;
        }
        return $hit;
    }

    public function purposes(): array
    {
        $out = array_values(array_unique(array_map(static fn(array $e): string => (string) ($e['purpose'] ?? ''), $this->entries)));
        sort($out);
        return $out;
    }

    /** The states the recorded passes started from, in order. @return list<array<string,mixed>> */
    public function states(): array
    {
        return $this->states;
    }

    /**
     * When the recorded pass $pass started, by its recording: the clock its start state kept
     * (`clock`, unix seconds), else, for a recording made before the state kept it, the time its
     * start state was written (that line's `at`), else the time of the recording's first line;
     * null when the recording holds no time. A replay runs its clock from it (App\Lib\Clock::runFrom),
     * so what the pass resolved against now resolves the same, whatever day the replay runs.
     *
     * @return array{at: int, from: string}|null
     */
    public function startedAt(int $pass = 0): ?array
    {
        $clock = $this->states[$pass]['clock'] ?? null;
        if (is_int($clock) && $clock > 0) { return ['at' => $clock, 'from' => "its start state's clock"]; }
        foreach ([[$this->stateAt[$pass] ?? null, 'the time its start state was recorded'], [$pass === 0 ? $this->firstAt : null, 'the time of its first line']] as [$iso, $from]) {
            // The recorder's times are UTC to the second (2026-11-17T00:21:53Z): read on no clock.
            if (is_string($iso) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $iso) === 1 && ($t = strtotime($iso, 0)) !== false) {
                return ['at' => $t, 'from' => $from];
            }
        }
        return null;
    }

    /**
     * What the replay did: calls, answered, misses (per purpose, and the callers that missed),
     * reused answers, nearest answers, the recorded calls and those never asked for (per purpose),
     * and whether the recording was cut at its size cap.
     *
     * @return array<string, mixed>
     */
    public function stats(): array
    {
        $unused = [];
        foreach ($this->entries as $i => $e) {
            if (isset($this->served[$i])) { continue; }
            $p = (string) ($e['purpose'] ?? '?');
            $unused[$p] = ($unused[$p] ?? 0) + 1;
        }
        ksort($unused);
        $s = $this->stats;
        ksort($s['missed_by_purpose']);
        ksort($s['content_by_purpose']);
        ksort($s['pinned_by_purpose']);
        $s['missed_callers'] = array_keys($s['missed_callers']);
        sort($s['missed_callers']);
        $s['content_prompts'] = array_keys($s['content_prompts']);
        sort($s['content_prompts']);
        $s['order'] = self::ORDER[$this->mode];
        // The share of the calls answered from content keys (an answer to other instructions).
        $s['content_share'] = $s['calls'] > 0 ? round(($s['answered_content'] + $s['answered_similar']) / $s['calls'], 4) : 0.0;
        $search = $this->searchStats;
        $search['recorded'] = (int) array_sum(array_map('count', $this->searches));
        $search['unused_by_path'] = [];
        foreach ($this->searches as $key => $entries) {
            $left = count($entries) - min(count($entries), $this->searchServed[$key] ?? 0);
            if ($left > 0) {
                $p = (string) ($entries[0]['path'] ?? '?');
                $search['unused_by_path'][$p] = ($search['unused_by_path'][$p] ?? 0) + $left;
            }
        }
        ksort($search['unused_by_path']);
        ksort($search['missed_by_path']);
        $pageRecorded = (int) array_sum(array_map('count', $this->pages));
        $pages = ['recorded' => $pageRecorded, 'answered' => $this->pageStats['answered'],
            'unused' => $pageRecorded - (int) array_sum(array_map(fn(string $k): int => min(count($this->pages[$k]), $this->pageServed[$k] ?? 0), array_keys($this->pages)))];
        return $s + ['recorded' => $this->recorded, 'unused_by_purpose' => $unused, 'truncated' => $this->truncated, 'mode' => $this->mode,
            'search' => $search, 'pages' => $pages, 'states' => count($this->states), 'corrupt' => $this->corrupt];
    }

    /** The recorded call of the same purpose, model and kind with the most words in common. */
    private function nearest(LlmCall $call): ?array
    {
        $words = self::words($call->text());
        $best = null;
        $bestScore = -1.0;
        foreach ($this->byKey as $idx) {
            $e = $this->entries[$idx[0]];
            if (($e['purpose'] ?? '') !== $call->purpose || ($e['model'] ?? '') !== $call->model || ($e['kind'] ?? '') !== $call->kind) { continue; }
            $other = self::words(implode("\n", array_column((array) ($e['messages'] ?? []), 'content')));
            $union = count($words + $other);
            $score = $union === 0 ? 0.0 : count(array_intersect_key($words, $other)) / $union;
            if ($score > $bestScore) { $bestScore = $score; $best = $e; }
        }
        return $best;
    }

    /** @return array<string, true> */
    private static function words(string $s): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($s), $m);
        return array_fill_keys($m[0], true);
    }
}
