<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

use App\Lib\Harvester\Campaign\PassEvents;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\SearchCall;

/**
 * The generic data API tool of a pass (the parked data_apis; docs/data-apis.md): each data API action of the approved plan (its
 * `data_apis`: an API and its checked filters, SourcePlan::toBody) is a root action of its own (a DATA_API cursor, the family
 * api:<id>, ranked with the plan's other actions), read one page of records a step:
 * - the request is built from the description (ApiDescription::request: its filters as the API's query, a POST body or a GET's
 *   params), paged as the description says (page numbers, an offset, or the token the previous answer gave, kept on the action)
 *   until the records end, the API's own limit, or the pass's rows, credits or time stop it (the action loop's rules);
 * - a page's records are completed with the description's details the search's columns take (a second call by their ids, or
 *   one a record: detailed()), and only then mapped;
 * - an API's key is added only as a call leaves, to its own host (ApiDescription::withKey): the recording, the notices and the
 *   errors never hold it; a plan's action on an API whose key this server does not hold is not read;
 * - each record becomes a candidate row (RecordMapper: values only from the record, the record as each value's source, its
 *   own page the row's link) and goes through the pass's usual checks (kind, place, ranges, duplicates: the page pipeline);
 *   a record this action already gave (a page that shifted) is not given twice;
 * - a call goes through the run's recording (Llm\SearchCall, provider data_api:<id>), so a replay answers it as the run got it;
 *   one that fails with a status the description retries on (429, 5xx) or no answer is tried once more after its backoff (the
 *   answer's Retry-After when it says, within max_wait_seconds); calls are spaced by min_interval_ms; a failure that stays is a
 *   notice and the action waits for the next pass (blocked after Cursor::MAX_FAILURES in a row); a request the API refuses
 *   (another 4xx) ends the action with its words in a notice.
 * The tool spends what the edition prices a call at for the pass's account (DataApiPrices, at the rate the pass read once:
 * DataApiPrice: self-hosted the provider's own cost, a free API nothing; hosted credits a call, a detail call too, and a record
 * for one paid by the record, a paid API's at the customer's own price per credit) on the pass's meter, under data_api:<id>; a
 * call that costs credits is said as an event of its own (type data_api), so the spend's parts say what the data APIs took
 * (app/Config/spend-parts.json). Only the APIs the edition offers are read (DataApis::forEdition): an action on one turned off
 * since its plan was made is not, nor one on a paid API the pass's account rate could not price.
 */
final class DataApiTool
{
    /** A cursor's param naming its API (and making it a data API action). */
    public const PARAM = 'data_api';

    /** @var array<string, array{calls: int, records: int, candidates: int, rows: int, failures: int, total: ?int, details?: int}> api id => what it gave (details: its detail calls, among its calls) */
    private array $trace = [];
    private float $lastCall = 0.0;
    /** @var array<string, true> "<api>:<detail>" details an API refused this pass (not asked again) */
    private array $refused = [];
    /** @var array<string, array<mixed>> "<api>|<address>" => a detail answer this pass read ([]: the API has none for it) */
    private array $details = [];
    /** What each call costs the pass's search, at its account's rate read once a pass. */
    private readonly DataApiPrices $prices;

    /**
     * @param list<array{api: string, filters: array<string, mixed>, label: string, why: string}> $planned the plan's data API actions, checked
     * @param list<mixed> $schema the search's columns
     * @param ?\Closure(float): void $sleep waits a number of seconds (a test's: none)
     * @param ?\Closure(): float $clock the time in seconds (a test's own)
     */
    public function __construct(
        private readonly DataApis $apis,
        private readonly array $planned,
        private readonly HttpTransport $http,
        private readonly array $schema,
        private readonly string $language = 'en',
        private readonly ?CostMeter $meter = null,
        private readonly ?\Closure $sleep = null,
        private readonly ?\Closure $clock = null,
        private readonly ?DataUse $use = null,
        ?DataApiPrices $prices = null,
    ) {
        $this->prices = $prices ?? DataApiPrices::forSearch(null);
    }

    /**
     * The pass's tool for the plan's data API actions, with the switch on; null when off or the plan asks for none.
     *
     * @param array<string, mixed> $planBody the approved plan's body
     * @param list<mixed> $schema
     * @param array<string, mixed> $sources the search's sources (its language)
     * @param ?DataUse $use the search's ask as the pass starts (data_api_terms): an action on an API whose terms it no longer fits is not read
     * @param ?DataApiPrices $prices what a call costs the pass's search, at its account's rate read once a pass (null: no rate, so
     *        a paid API is not read; a free one costs what the edition says)
     */
    public static function forPass(array $planBody, HttpTransport $http, array $schema, array $sources, ?CostMeter $meter = null, ?DataApis $apis = null,
        ?\Closure $sleep = null, ?\Closure $clock = null, ?DataUse $use = null, ?DataApiPrices $prices = null): ?self
    {
        if (!DataApis::on()) { return null; }
        $apis ??= DataApis::forEdition();
        $prices ??= DataApiPrices::forSearch(null);
        $planned = self::planned($planBody, $apis, $use, $prices);
        return $planned === [] ? null : new self($apis, $planned, $http, $schema, self::language($sources), $meter, $sleep, $clock, $use, $prices);
    }

    /**
     * The data API actions a plan body asks for (its `data_apis`), each checked again against its description (a plan saved
     * before a description changed keeps only what it still takes): none with the switch off. Only an API the edition offers
     * (DataApis::forEdition: one turned off since the plan was made is not read). With the search's ask given, an action on an
     * API whose terms it does not fit (DataApis::conflict: the edition's, and with data_api_terms on the API's own; an ask
     * changed since the plan) is not read either; with its prices given, an action on an API they cannot price (hosted, a paid
     * API whose account's rate cannot be read: DataApiPrices) is not read nor estimated.
     *
     * @param array<string, mixed> $body
     * @return list<array{api: string, filters: array<string, mixed>, label: string, why: string}>
     */
    public static function planned(array $body, ?DataApis $apis = null, ?DataUse $use = null, ?DataApiPrices $prices = null): array
    {
        if (!DataApis::on()) { return []; }
        $apis ??= DataApis::forEdition();
        $out = [];
        foreach ((array) ($body['data_apis'] ?? []) as $a) {
            // An API whose key this server no longer holds is read by no pass (a plan made while it held one).
            if (!is_array($a) || ($api = $apis->get((string) ($a['api'] ?? ''))) === null || !$api->available()) { continue; }
            if ($use !== null && $apis->conflict($api, $use) !== null) { continue; }
            // Never priced on a guessed rate: a paid API the account's rate could not price is not read.
            if ($prices !== null && !$prices->offers($api)) { continue; }
            [$filters] = Filters::check($api, is_array($a['filters'] ?? null) ? $a['filters'] : []);
            if ($filters === [] || !Filters::enough($api, $filters)) { continue; }
            $out[] = ['api' => $api->id(), 'filters' => $filters, 'label' => Filters::label($api, $filters), 'why' => is_scalar($a['why'] ?? null) ? (string) $a['why'] : ''];
        }
        return $out;
    }

    /** The search's language (ISO 639-1): its request's, else its search's, else English. @param array<string, mixed> $sources */
    public static function language(array $sources): string
    {
        foreach (['request_language', 'serp_lang'] as $k) {
            $l = $sources[$k] ?? null;
            $l = is_array($l) ? (reset($l) ?: null) : $l;
            // "en", "eng", "en-GB": its language's code.
            if (is_string($l) && ($two = IsoCodes::language((string) (preg_split('/[-_]/', strtolower(trim($l)))[0] ?? ''))) !== null) { return $two; }
        }
        return 'en';
    }

    /** True for a data API action. */
    public static function isApi(Cursor $c): bool
    {
        return $c->kind === Cursor::DATA_API && is_string($c->params[self::PARAM] ?? null);
    }

    /** The action of one API and its checked filters: its value is their label (the Log's "search: TED: ..."). @param array<string, mixed> $filters */
    public static function cursor(ApiDescription $api, array $filters): Cursor
    {
        return new Cursor(Cursor::DATA_API, Filters::label($api, $filters), '', [self::PARAM => $api->id(), 'filters' => $filters], Cursor::FROM_PLAN);
    }

    /** The key a data API action is planned and ranked by (Run\PlanPriors): its API and its filters. @param array<string, mixed> $filters */
    public static function actionKey(string $api, array $filters): string
    {
        return 'api:' . strtolower($api) . ':' . Filters::hash($filters);
    }

    /** @return list<Cursor> the plan's data API actions as root actions (joined to the frontier with the plan's other roots) */
    public function roots(): array
    {
        $out = [];
        foreach ($this->planned as $p) {
            $api = $this->apis->get($p['api']);
            if ($api !== null) { $out[] = self::cursor($api, $p['filters']); }
        }
        return $out;
    }

    /**
     * One step of a data API action: up to $pages pages of its records, each page's candidates handed to $deliver (the page
     * pipeline), its paging and failures kept on the cursor. Never a new cursor.
     *
     * @param callable(list<array{data: array, provenance: array}>, array<string, mixed>): int $deliver
     * @param ?callable(): bool $stop the pass's stop (its caps, its deadline): no further page once it says so
     * @return list<Cursor>
     */
    public function step(Cursor $c, int $pages, callable $deliver, PassEvents $events, ?callable $stop = null): array
    {
        $api = $this->apis->get((string) ($c->params[self::PARAM] ?? ''));
        if ($api === null) {
            $c->close(Cursor::BLOCKED, 'no such data API');
            return [];
        }
        $filters = is_array($c->params['filters'] ?? null) ? $c->params['filters'] : [];
        if (!Filters::enough($api, $filters)) {
            $c->close(Cursor::BLOCKED, 'its filters are not enough for ' . $api->name());
            return [];
        }
        $t = &$this->trace[$api->id()];
        $t ??= ['calls' => 0, 'records' => 0, 'candidates' => 0, 'rows' => 0, 'failures' => 0, 'total' => null];
        $mapper = new RecordMapper($api, $this->schema, $this->language, $this->use);
        $token = $api->pagingStyle() === 'token';
        $whole = $api->pagingStyle() === 'none';
        for ($i = 0; $i < max(1, $pages) && $c->isOpen(); $i++) {
            if ($i > 0 && $stop !== null && $stop()) { break; }
            $page = max(1, $c->page);
            // Token paging: a page after the first is the one the previous answer named (kept on the action).
            if ($token && $page > 1 && ($c->next === null || $c->next === '')) { $c->close(Cursor::EXHAUSTED); break; }
            $req = $api->request($filters, $page, $token && $page > 1 ? $c->next : null);
            \App\Lib\Harvester\Campaign\StepStarted::say('Asking ' . $api->name() . ' for page ' . $page . ' of its records');
            [$r, $error] = $this->send($api, $req);
            $t['calls']++;
            $answer = $r !== null ? $api->decode($r->body) : null;
            $answered = $r !== null && $r->ok() && $answer !== null;
            $records = $answered ? $api->records($answer) : [];
            // A call is billed once it answered (a failure costs nothing): its credits, and a record's for an API paid by the record.
            $price = $this->price($api);
            $this->spend($api, 'records', $answered ? $price->creditsFor(count($records)) : 0, $answered ? $price->usdFor(count($records)) : 0.0, $events, $page);
            if (!$answered) {
                $t['failures']++;
                $this->failed($api, $c, $r, $answer, $error, $page, $events);
                break;
            }
            $c->succeeded();
            $total = $api->total($answer);
            $t['total'] = $total ?? $t['total'];
            $t['records'] += count($records);
            $c->pagesRead++;
            $c->page = $page + 1;
            $next = $token ? $api->nextToken($answer) : null;
            if ($token) { $c->next = $next; }
            // The page's records completed with the details the search's columns take (a channel's subscribers, a repository's latest release).
            $records = $this->detailed($api, $mapper, $records, $page, $events, $t);
            $candidates = [];
            foreach ($records as $rec) {
                // A record its description drops (a masked person, a unit that opposes prospecting) is no row: counted, said at the end.
                if (($why = $mapper->dropped($rec)) !== null) { $t['dropped'][$why] = ($t['dropped'][$why] ?? 0) + 1; continue; }
                $row = $mapper->candidate($rec, $c->value, $page);
                // A record this action gave already (a later page shifted by a new notice) is not given twice.
                if ($row === null || !$c->remember(substr(sha1($api->id() . '|' . (string) $row['provenance']['record_id']), 0, 12))) { continue; }
                $candidates[] = $row;
            }
            $t['candidates'] += count($candidates);
            if ($candidates !== []) {
                $t['rows'] += (int) $deliver($candidates, ['source' => 'data_api', 'api' => $api->id(), 'query' => $c->value, 'page' => $page, 'url' => $req['url']]);
            }
            $reach = $api->maxRecords() > 0 ? min($total ?? PHP_INT_MAX, $api->maxRecords()) : ($total ?? PHP_INT_MAX);
            // Its records end with a short page (token paging: with no next token; an answer that holds them all: its first), or where
            // the API's own limit is reached.
            $ended = $whole || ($token ? $next === null : count($records) < $api->pageSize());
            if ($ended || $page * $api->pageSize() >= $reach) {
                $c->close(Cursor::EXHAUSTED);
                $dropped = array_map(static fn(string $why, int $n): string => number_format($n) . ' left out (' . $why . ')', array_keys((array) ($t['dropped'] ?? [])), array_values((array) ($t['dropped'] ?? [])));
                $events->notice($api->name() . ' gave ' . number_format($t['records']) . ($total !== null ? ' of its ' . number_format($total) : '') . ' records for '
                    . substr($c->value, strlen($api->name()) + 2) . ', free and structured, each checked as any row' . ($dropped !== [] ? '; ' . implode('; ', $dropped) : ''));
            }
        }
        unset($t);
        return [];
    }

    /**
     * One call, spaced from the last, through the run's recording; tried once more after its backoff when its status is one the
     * description retries on or no answer came. [the answer or null, what failed].
     *
     * A GET is recorded by its address and params, a POST by its address and body; never with the key, which is added only as the
     * call leaves (ApiDescription::withKey) and taken out of any error it repeats.
     *
     * @param array{method: string, url: string, endpoint?: string, params?: array<string, string>, headers: array<string, string>, body: string, query: string} $req
     * @return array{0: ?HttpResponse, 1: string}
     */
    private function send(ApiDescription $api, array $req, ?int $intervalMs = null): array
    {
        $retry = $api->retry();
        $error = '';
        $get = $req['method'] === 'GET';
        $call = $get ? new SearchCall(self::PARAM . ':' . $api->id(), 'GET', $req['endpoint'] ?? $req['url'], $req['params'] ?? [], '')
            : new SearchCall(self::PARAM . ':' . $api->id(), $req['method'], $req['url'], [], $req['body']);
        for ($try = 0; $try <= $retry['times']; $try++) {
            $this->pace($api, $intervalMs);
            $r = null;
            try {
                $r = SearchCall::through($call, function () use ($api, $req, $get): HttpResponse {
                    $out = $api->withKey(['url' => $req['url'], 'endpoint' => $req['endpoint'] ?? $req['url'], 'params' => $req['params'] ?? [], 'headers' => $req['headers']]);
                    return $get ? $this->http->get($out['url'], $out['headers']) : $this->http->post($out['url'], $out['headers'], $req['body']);
                });
            } catch (\App\Lib\Net\NetworkRefused $e) {
                throw $e;
            } catch (\Throwable $e) {
                $error = $api->redact($e->getMessage());
            }
            if ($r !== null && !in_array($r->status, $retry['on'], true)) { return [$r, '']; }
            if ($try < $retry['times']) {
                $wait = $retry['backoff_seconds'];
                $after = $r?->header('Retry-After');
                if (is_string($after) && is_numeric(trim($after))) { $wait = (float) trim($after); }
                $this->wait(min($retry['max_wait_seconds'], max(0.0, $wait)));
            } elseif ($r !== null) {
                return [$r, ''];
            }
        }
        return [null, $error !== '' ? $error : 'no answer'];
    }

    /** A call that failed: said in a notice; the action waits for the next pass, or ends when the API refused its request. */
    private function failed(ApiDescription $api, Cursor $c, ?HttpResponse $r, ?array $answer, string $error, int $page, PassEvents $events): void
    {
        // An error in the API's own words: its answer's error fields, else, for a request it refused, its text when it answers in
        // plain text (ClinicalTrials.gov's 400).
        $words = $api->errorOf($answer);
        if ($words === '' && $answer === null && $r !== null && $r->status >= 400 && $r->status < 500) {
            $text = preg_match('/<(?:html|body|head)\b/i', $r->body) === 1 ? strip_tags($r->body) : $r->body;   // an error page: its text
            $words = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, 200);
        }
        $what = $r === null ? $error : 'HTTP ' . $r->status . ($words !== '' ? ' (' . $api->redact($words) . ')' : '');
        $retried = $r === null || in_array($r->status, $api->retry()['on'], true);
        if (!$retried && $r !== null && $r->status >= 400 && $r->status < 500) {
            // The API refused the request itself: asking it again will not change that.
            $c->close(Cursor::BLOCKED, $api->name() . ' refused the request: ' . $what);
            $events->notice($api->name() . ' refused its request for ' . substr($c->value, strlen($api->name()) + 2) . ': ' . $what . '; no record was read from it');
            return;
        }
        $c->failed($api->name() . ': ' . $what);
        $events->notice($api->name() . "'s page " . $page . ' of ' . substr($c->value, strlen($api->name()) + 2) . ' could not be read (' . $what
            . ($retried ? ', tried twice' : '') . '): ' . ($c->state === Cursor::BLOCKED ? 'left after ' . Cursor::MAX_FAILURES . ' failures in a row' : 'it is tried again in the next pass'));
    }

    /**
     * A page's records completed with each of the description's details the search's columns take (RecordMapper::sourcePaths:
     * one of its fields among them; else no call): by batch (YouTube's channels by their ids, 50 a call) or one by one (a
     * repository's latest release). A detail the API has not for a record (an `optional` status: 404, no release) leaves it
     * without; a call that fails after its retry is a notice and the page's records are kept without it (none of them asked
     * further); a detail the API refuses (another 4xx: a quota spent, a key refused) is not asked again this pass.
     *
     * @param list<array<string, mixed>> $records
     * @param array<string, mixed> $t the API's trace
     * @return list<array<string, mixed>>
     */
    private function detailed(ApiDescription $api, RecordMapper $mapper, array $records, int $page, PassEvents $events, array &$t): array
    {
        if ($records === [] || $api->details() === []) { return $records; }
        $paths = $mapper->sourcePaths();
        foreach ($api->details() as $spec) {
            $as = (string) $spec['as'];
            $refusedKey = $api->id() . ':' . $as;
            if (isset($this->refused[$refusedKey])) { continue; }
            $needed = array_filter($paths, static fn(string $p): bool => $p === $as || str_starts_with($p, $as . '.'));
            if ($needed === []) { continue; }
            $optional = array_values(array_map('intval', (array) ($spec['optional'] ?? [])));
            $records = array_map(static fn(array $r): array => $api->prepare($r), $records);
            foreach ($api->detailRequests($spec, $records) as $req) {
                // A detail this pass already read (the same repository from another action) is not asked again.
                $known = $this->details[$api->id() . '|' . $req['url']] ?? null;
                if ($known !== null) {
                    if ($known !== []) { $records = $api->withDetails($spec, $records, $req, $known); }
                    continue;
                }
                [$r, $error] = $this->send($api, $req, isset($spec['min_interval_ms']) ? max(0, (int) $spec['min_interval_ms']) : null);
                $t['calls']++;
                $t['details'] = ($t['details'] ?? 0) + 1;
                $answer = $r !== null ? $api->decode($r->body) : null;
                // A detail call is billed as a call once it answered (the API's "none for it" too: an optional status).
                $billed = $r !== null && (in_array($r->status, $optional, true) || ($r->ok() && $answer !== null));
                $this->spend($api, 'details', $billed ? $this->price($api)->detailCredits((int) ($spec['credits_per_call'] ?? 0)) : 0, 0.0, $events, $page);
                if ($r !== null && in_array($r->status, $optional, true)) { $this->details[$api->id() . '|' . $req['url']] = []; continue; }
                if ($r !== null && $r->ok() && $answer !== null) {
                    $this->details[$api->id() . '|' . $req['url']] = $answer;
                    $records = $api->withDetails($spec, $records, $req, $answer);
                    continue;
                }
                $what = $r === null ? $error : 'HTTP ' . $r->status . ($api->errorOf($answer) !== '' ? ' (' . $api->redact($api->errorOf($answer)) . ')' : '');
                if ($r !== null && $r->status >= 400 && $r->status < 500 && !in_array($r->status, $api->retry()['on'], true)) {
                    $this->refused[$refusedKey] = true;
                    $events->notice($api->name() . ' refused its ' . str_replace('_', ' ', $as) . ' details: ' . $what . '; its records are kept without them for the rest of the pass');
                    return $records;
                }
                // A failure that stays after its retry (a rate limit, the API down): the page's other records are not asked either.
                $events->notice($api->name() . "'s " . str_replace('_', ' ', $as) . ' details for page ' . $page . ' could not be read (' . $what
                    . ', tried twice): the page\'s records are kept without them');
                break;
            }
        }
        return $records;
    }

    /**
     * The edition's price of a call of $api for the pass's search (DataApiPrices, its account's rate read once a pass). Every API
     * this tool reads was priced when it was planned (planned()); an unpriced one would cost nothing rather than a guess.
     */
    private function price(ApiDescription $api): DataApiPrice
    {
        return $this->prices->of($api) ?? DataApiPrice::credits(0);
    }

    /**
     * A call's cost on the pass's meter (under data_api:<id>); one that costs credits is said as an event of its own (type
     * data_api), so its credits are a cost line the spend's parts name ("Data APIs"), never another step's.
     */
    private function spend(ApiDescription $api, string $what, int $credits, float $usd, PassEvents $events, int $page): void
    {
        $this->meter?->record('data_api:' . $api->id(), $what, $credits, $usd);
        if ($credits > 0) {
            $events->emit('Read ' . $api->name() . ($what === 'details' ? "'s details" : '') . ', page ' . $page . ' (' . number_format($credits) . ($credits === 1 ? ' credit)' : ' credits)'),
                'data_api', 'search');
        }
    }

    /** Waits until the description's least time between two calls (or the given one) has passed since the last one. */
    private function pace(ApiDescription $api, ?int $intervalMs = null): void
    {
        $now = $this->clock !== null ? ($this->clock)() : \App\Lib\Clock::micro();
        $gap = ($intervalMs ?? $api->minIntervalMs()) / 1000.0 - ($now - $this->lastCall);
        if ($this->lastCall > 0.0 && $gap > 0.0) { $this->wait($gap); }
        $this->lastCall = $this->clock !== null ? ($this->clock)() : \App\Lib\Clock::micro();
    }

    private function wait(float $seconds): void
    {
        if ($seconds <= 0.0) { return; }
        if ($this->sleep !== null) { ($this->sleep)($seconds); return; }
        usleep((int) round($seconds * 1_000_000));
    }

    /** @return array<string, array{calls: int, records: int, candidates: int, rows: int, failures: int, total: ?int}> what each API gave this pass */
    public function trace(): array
    {
        return $this->trace;
    }
}
