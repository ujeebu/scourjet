<?php
namespace App\Test\Eval\Golden;

use App\Lib\Harvester\Domain\{PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};
use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository, FileSteeringProfileRepository};
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Test\Eval\PublicSets;
use App\Test\Eval\Replay\{ReplayExecutor, RunReplay};
use App\Test\Eval\Wins\Invariants;
use Taphra\Ai\{AI, ProviderInterface};

/**
 * Golden stage cases: small searches made up to hold what broke before (test/fixtures/golden/
 * <case>.json), each run through the production pass (EngineRunExecutor) with no LLM: the reader's
 * output for each page is recorded in the case (`extractions`, page url => the entries the reader
 * gave), and answered by the page's content, whatever the prompt says. Everything after the
 * reader is the engine as it is: the gate, the field rules and their breaker, the relevance and
 * range cuts, the leads, the merges, the export. Each case's rows are measured like a frozen
 * search's (Invariants) and gated by the wins registry (golden.<case>.*); GoldenCasesTest asserts
 * the same in phpunit. Fast: no network, no recording, one pass each.
 *
 * A case: {what, objective, schema, sources, query, pages: {url: markdown}, extractions: {url: [entry]},
 *   records: {url: entry} (a detail page's single record), full_pages: {url: markdown} (a page's full copy, when it differs from its
 *   filtered one: `pages` is then the filtered copy) and full_records: {url: entry} (the single record read on that full copy), search_results: [urls] (the pages the search gives: every page when not said), off_target: [names the judge finds of another kind],
 *   off_subject: [names the judge finds off the request's subject, quoting the name], limits: {max_rows...} (the search's),
 *   jobs_results: [the records a jobs search answers, as the provider gives them: title, company_name, via, apply_options...],
 *   queries: [the plan's searches, each in its own language] (default: [query]),
 *   search_results_by_lang: {language: [results]} (the results a search in that language gives, by the search's `lang`
 *   parameter: a query searched in another language than its own gets the other language's results, or none),
 *   html_pages: {url: html} (a page's HTML, served by the scrape endpoint: its structured data, read where the engine reads the HTML),
 *   html_record_hosts: [hosts] (hosts whose detail pages the page cache's host notes say are read from their HTML, as a pass that
 *   found their text view hid a wanted field notes them), read_seconds: {url: seconds, "*": seconds} (the pass then runs on a made-up
 *   clock each page read moves on: GoldenClock), budget: {max_seconds, max_credits...} (the search's own budget),
 *   plan: {inputs...} (more of the approved plan's body: site searches, typed searches), not_found: [urls] (pages the site answers
 *   "not found" for, as Ujeebu reports it: measured as not_found_fetched and not_found_blocked, the hosts the pass reported blocked),
 *   never_fetched: [urls] (pages the pass must never ask for: never_fetched), parked: [names] (the parked changes the case runs
 *   with on, App\Lib\Harvester\Parked; none otherwise), search_results_by_query: {words: [results]} (a web search whose text holds
 *   the words gives these results, before the others), answers: {engine: reply} (the made-up answer engines' reply to any prompt,
 *   measured as answer_calls), spec}.
 */
final class GoldenCases
{
    public const DIR = 'test/fixtures/golden';

    /** @return array<string, array<string, mixed>> case => its definition */
    public static function all(string $root): array
    {
        $out = [];
        foreach (glob("$root/" . self::DIR . '/*.json') ?: [] as $f) {
            $case = json_decode((string) file_get_contents($f), true);
            if (!is_array($case)) { throw new \RuntimeException("golden case $f is not JSON"); }
            $out[basename($f, '.json')] = $case;
        }
        ksort($out);
        return $out;
    }

    /** Every case, run and measured: metrics golden.<case>.<what>. @return array{metrics: array, details: array} */
    public static function measure(string $root): array
    {
        $metrics = [];
        $details = [];
        foreach (self::all($root) as $name => $case) {
            $r = self::run($case);
            foreach ($r['invariants'] as $k => $v) {
                $metrics["golden.$name.$k"] = ['value' => is_float($v) ? round($v, 4) : $v, 'better' => 'higher', 'tolerance' => 0];
            }
            $details[$name] = ['what' => $case['what'] ?? $name] + $r;
        }
        return ['metrics' => $metrics, 'details' => $details];
    }

    /** Noon (UTC) of a Y-m-d date, unix seconds; null for anything else (no run date: the wall clock). */
    public static function noonOf(mixed $date): ?int
    {
        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? (int) strtotime($date . 'T12:00:00Z', 0) : null;
    }

    /**
     * One case through one pass of the engine, offline.
     *
     * @return array{invariants: array<string, int|float>, rows: list<array<string, mixed>>, events: list<string>, pass_ends: list<string>}
     */
    public static function run(array $case): array
    {
        $tmp = sys_get_temp_dir() . '/sj_golden_' . getmypid() . '_' . bin2hex(random_bytes(3));
        $storage = "$tmp/scourjet";
        @mkdir($storage, 0777, true);
        $keep = ['SCOURJET_STORAGE', 'UJEEBU_PROD_KEY', 'ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'SERPER_API_KEY', \App\Lib\Harvester\Parked::ENV];
        $env = [];
        foreach ($keep as $k) { $env[$k] = getenv($k); }
        $logged = ini_set('error_log', '/dev/null');
        try {
            putenv("SCOURJET_STORAGE=$storage");
            putenv('UJEEBU_PROD_KEY=golden-offline');
            foreach (['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'SERPER_API_KEY'] as $k) { putenv("$k="); }
            // A case of a parked change runs with it on (parked: [names]); every other case with the parked changes as committed
            // (app/Config/parked.json), unless SJ_PARKED_OFF turns one off.
            putenv(\App\Lib\Harvester\Parked::ENV . '=' . implode(',', array_map('strval', (array) ($case['parked'] ?? []))));
            // A case's run date (word constraints resolve against it): fixed, so the case never moves with the calendar.
            \App\Lib\Harvester\Validators\RunDate::fix(is_string($case['run_date'] ?? null) ? $case['run_date'] : null);
            // And the engine's clock runs from that day's noon (UTC; App\Lib\Clock): a date without its year, a relative date
            // and the times the pass keeps and compares never move with it either.
            \App\Lib\Clock::runFrom(self::noonOf($case['run_date'] ?? null));
            $pages = (array) ($case['pages'] ?? []);
            $full = (array) ($case['full_pages'] ?? []);
            // A full copy is found first by its first line: the filtered copy's first line is in it too.
            $copies = [];
            foreach ($full as $u => $md) { $copies[GoldenReader::FULL . $u] = $md; }
            $copies += $pages;
            $records = (array) ($case['records'] ?? []);
            foreach ((array) ($case['full_records'] ?? []) as $u => $rec) { $records[GoldenReader::FULL . $u] = $rec; }
            // A case that says how long its pages take to read (read_seconds: {url: seconds}) runs on a made-up clock that each page read moves on.
            $clock = isset($case['read_seconds']) ? new GoldenClock((array) $case['read_seconds']) : null;
            $site = new GoldenSite($pages, isset($case['search_results']) ? (array) $case['search_results'] : null, $full, (array) ($case['jobs_results'] ?? []), (array) ($case['html_pages'] ?? []),
                    isset($case['search_results_by_lang']) ? (array) $case['search_results_by_lang'] : null, $clock, array_values(array_map('strval', (array) ($case['not_found'] ?? []))),
                    (array) ($case['search_results_by_query'] ?? []), (array) ($case['answers'] ?? []));
            $executor = new ReplayExecutor($site, new GoldenReader($copies, (array) ($case['extractions'] ?? []), $records,
                    (array) ($case['off_target'] ?? []), (array) ($case['off_subject'] ?? [])), null, new FileSteeringProfileRepository("$storage/steering"));
            if ($clock !== null) { $executor->useClock($clock->now(...)); }
            $svc = RunServiceFactory::fileBacked($storage, new TaphraLlm(), $executor, false, new FileCancellationStore("$storage/cancel"));
            $ds = $svc->createCustomDataset(WorkspaceContext::default(), (string) $case['objective'], (array) $case['schema'],
                ['mode' => 'search', 'search_terms' => [(string) $case['query']], 'enrich' => 'off'] + (array) ($case['sources'] ?? []), ['serp' => ['ujeebu-prod']]);
            if (is_array($case['budget'] ?? null)) {
                // The search's own budget (max_seconds, max_credits): what one pass may take.
                $budget = (array) $case['budget'];
                $ds = $svc->patchDataset($ds->id, static fn(\App\Lib\Harvester\Domain\Dataset $d): array => ['budget' => array_replace($d->budget, $budget)]);
            }
            (new FilePlanVersionRepository("$storage/plans"))->save(new PlanVersion('goldenplan01', $ds->id, 1, 1,
                ['queries' => array_values(array_map('strval', (array) ($case['queries'] ?? [$case['query']]))), 'seeds' => [], 'sources' => [], 'field_rules' => [], 'stop_conditions' => []]
                    + (array) ($case['plan'] ?? []),
                PlanStatus::Approved, [], [], [], gmdate('c'), gmdate('c')));
            if (($hosts = (array) ($case['html_record_hosts'] ?? [])) !== []) {
                // The page cache's host notes, as an earlier pass left them (Read\PageCache::rememberHost).
                @mkdir("$storage/cache/{$ds->id}", 0777, true);
                file_put_contents("$storage/cache/{$ds->id}/.hosts.json", (string) json_encode(array_fill_keys(array_map('strval', $hosts), ['at' => ['html_record' => \App\Lib\Clock::now()]])));
            }
            $svc->searchLoop()->begin($ds->id, ['max_passes' => 1] + (array) ($case['limits'] ?? []));
            $after = $svc->getDataset($ds->id);
            $rows = (new RowStores("$storage/rows"))->forDataset($ds->id);
            // The export: the confirmed rows unless all are asked for (Service\RowConfirmation).
            $exported = count($svc->exportRows($ds->id, false, true));
            $confirmed = count($svc->exportRows($ds->id));
            $events = [];
            $passEnds = [];
            $blocked = [];
            foreach ($svc->runs($ds->id) as $run) {
                // The hosts the pass reported blocked (its source diagnostics), for a case that says which addresses the site answers 404 for.
                array_push($blocked, ...array_map('strval', (array) ($run->summary['retrospective']['source_diagnostics']['blocked'] ?? [])));
                foreach ((array) ($run->summary['notices'] ?? []) as $n) { $events[] = is_string($n) ? $n : (string) json_encode($n); }
                // The pass's notices as its Activity shows them (a run's events of type notice).
                foreach ($svc->runEvents($run->id) as $e) {
                    $e = is_array($e) ? $e : (array) $e->toArray();
                    if (($e['type'] ?? '') === 'notice') { $events[] = (string) ($e['message'] ?? ''); }
                }
                $passEnds[] = \App\Lib\Harvester\Service\SearchCopy::passEnd($run->haltReason ?? ($run->summary['stopReason'] ?? null), $run->status->value, $run->summary);
            }
        } finally {
            \App\Lib\Clock::runFrom(null);
            \App\Lib\Harvester\Validators\RunDate::fix(null);
            \App\Lib\Harvester\Language\ValueLocale::set([]);   // the next case (or test) reads in English unless it says otherwise
            AI::reset();
            foreach ($env as $k => $v) { putenv($v === false ? $k : "$k=$v"); }
            ini_set('error_log', (string) $logged);
            PublicSets::removeTree($tmp);
        }
        $stable = RunReplay::stableRows($rows);
        $leads = count((array) ($after->stats['leads']['items'] ?? []));
        $inv = Invariants::measure($stable, array_map(static fn($f): array => (array) $f, $after->schema), $leads, (array) ($case['spec'] ?? []));
        // The export of all rows holds every kept row and no other; the export as it opens, the confirmed ones: every kept
        // row the table marks nothing of.
        $inv['export_mismatch'] = abs($exported - $inv['rows']);
        $inv['confirmed'] = $confirmed;
        // A case that names addresses never to call (never_fetched) or the site answers "not found" for
        // (not_found): measured from what the made-up web was asked and the hosts the pass reported blocked,
        // never from the engine's own rules.
        if (isset($case['never_fetched'])) {
            $inv['never_fetched'] = count(array_intersect(array_unique($site->asked), array_map('strval', (array) $case['never_fetched'])));
        }
        if (isset($case['answers'])) {
            // A case whose made-up answer engines answer (answers: {engine: reply}): how many prompts the pass sent them.
            $inv['answer_calls'] = $site->answerCalls;
        }
        if (isset($case['not_found'])) {
            $nf = array_map('strval', (array) $case['not_found']);
            $inv['not_found_fetched'] = count(array_intersect(array_unique($site->asked), $nf));
            $hosts = array_unique(array_map(static fn(string $u): string => strtolower((string) parse_url($u, PHP_URL_HOST)), $nf));
            $inv['not_found_blocked'] = count(array_intersect($hosts, array_unique($blocked)));
        }
        return ['invariants' => $inv, 'rows' => $stable, 'events' => $events, 'pass_ends' => $passEnds];
    }

    /** The report's section: each case's measures. */
    public static function section(array $byCase): string
    {
        $md = "## Golden stage cases (no LLM: recorded reader output through the real pass)\n\n| case | rows | cut | leads | outside range | other kind | name copied | export mismatch |\n|---|---|---|---|---|---|---|---|\n";
        foreach ($byCase as $name => $d) {
            $i = $d['invariants'];
            $md .= sprintf("| %s | %d | %d | %d | %d | %d | %d | %d |\n", $name, $i['rows'], $i['cut'], $i['leads'], $i['outside_range'], $i['other_kind'], $i['identity_copied'], $i['export_mismatch']);
        }
        return $md . "\n";
    }
}

/** The made-up web of a golden case: the search answers every listed page; each page is served as markdown. */
final class GoldenSite implements HttpTransport
{
    /**
     * @param array<string, string> $pages url => markdown
     * @param ?list<string> $results the pages the search gives (null: every page); the others are only read when followed
     */
    /** @param list<array<string, mixed>> $jobs a jobs search's records, as the provider's answer gives them (`jobs`) */
    /** @param array<string, string> $html url => the page's HTML, served by the scrape endpoint */
    /** @param ?array<string, list<mixed>> $byLang language => the results a search in that language gives (its `lang` parameter) */
    /** @param list<string> $notFound pages the site answers "not found" for: the scrape and markdown endpoints answer as Ujeebu does (HTTP 400, the site's 404) */
    /** @param array<string, list<mixed>> $byQuery words a search's text holds (lower case) => the results it gives (before $byLang and $results) */
    /** @param array<string, string> $answers answer engine (chatgpt, gemini) => its reply to any prompt */
    public function __construct(private readonly array $pages, private readonly ?array $results = null, private readonly array $full = [], private readonly array $jobs = [],
        private readonly array $html = [], private readonly ?array $byLang = null, private readonly ?GoldenClock $clock = null, private readonly array $notFound = [],
        private readonly array $byQuery = [], private readonly array $answers = []) {}

    /** Prompts the answer engines were sent. */
    public int $answerCalls = 0;

    /** @var list<string> every page asked of the scrape and markdown endpoints, in order */
    public array $asked = [];

    public function get(string $url, array $headers = []): HttpResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        if ((str_ends_with($path, '/scrape') || str_ends_with($path, '/markdown')) && is_string($q['url'] ?? null)) {
            $this->asked[] = $q['url'];
            if (in_array($q['url'], $this->notFound, true)) {
                return new HttpResponse(400, (string) json_encode(['error_code' => 404, 'errors' => [], 'message' => 'Invalid status code from URL: 404', 'url' => $q['url']],
                    JSON_UNESCAPED_SLASHES), ['Content-Type' => 'application/json']);
            }
        }
        foreach ($this->answers as $engine => $reply) {
            if (str_ends_with($path, '/' . $engine)) {
                $this->answerCalls++;
                return new HttpResponse(200, (string) json_encode(['conversation' => ['messages' => [['role' => 'user', 'content' => (string) ($q['prompt'] ?? '')],
                    ['role' => 'assistant', 'content' => (string) $reply]]]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ['Content-Type' => 'application/json', 'Ujb-credits' => '25']);
            }
        }
        if (str_ends_with($path, '/serp')) {
            $links = [];
            if (($q['search_type'] ?? 'search') === 'jobs') {
                return new HttpResponse(200, (string) json_encode(['jobs' => (int) ($q['page'] ?? 1) <= 1 ? $this->jobs : []]), ['Content-Type' => 'application/json', 'Ujb-credits' => '10']);
            }
            if ((int) ($q['page'] ?? 1) <= 1 && ($q['search_type'] ?? 'search') === 'search') {
                // A result is its link, or {link, title, snippet} as the search writes it (what the subject screen reads).
                $results = $this->byLang !== null ? (array) ($this->byLang[strtolower((string) ($q['lang'] ?? ''))] ?? []) : ($this->results ?? array_keys($this->pages));
                foreach ($this->byQuery as $words => $r) {
                    if (str_contains(mb_strtolower((string) ($q['search'] ?? '')), mb_strtolower((string) $words))) { $results = (array) $r; break; }
                }
                foreach ($results as $i => $r) {
                    $links[] = is_array($r) ? ['title' => (string) ($r['title'] ?? "Result $i"), 'link' => (string) $r['link'], 'position' => $i + 1]
                        + (isset($r['snippet']) ? ['snippet' => (string) $r['snippet']] : [])
                        : ['title' => "Result $i", 'link' => $r, 'position' => $i + 1];
                }
            }
            return new HttpResponse(200, (string) json_encode(['organic_results' => $links]), ['Content-Type' => 'application/json', 'Ujb-credits' => '10']);
        }
        if (str_ends_with($path, '/scrape') && !isset($q['recipe']) && isset($this->html[$q['url'] ?? ''])) {
            return new HttpResponse(200, $this->html[$q['url']], ['Content-Type' => 'text/html', 'Ujb-credits' => '5']);
        }
        if (str_ends_with($path, '/markdown') && isset($this->pages[$q['url'] ?? ''])) {
            $this->clock?->read((string) $q['url']);
            // A page with a full copy of its own: the full one as `markdown`, the page as the filtered one.
            $body = isset($this->full[$q['url']]) ? ['markdown' => $this->full[$q['url']], 'fit_markdown' => $this->pages[$q['url']]] : ['markdown' => $this->pages[$q['url']]];
            return new HttpResponse(200, (string) json_encode($body), ['Content-Type' => 'application/json', 'Ujb-credits' => '5']);
        }
        return new HttpResponse(404, 'not on the made-up web');
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        return new HttpResponse(404, 'not on the made-up web');
    }
}

/** A golden case's made-up clock: it starts at a fixed time and each page read moves it on by the case's seconds for that page ("*": any other page). */
final class GoldenClock
{
    private int $t = 1_800_000_000;

    /** @param array<string, int|float> $seconds url => seconds its read takes */
    public function __construct(private readonly array $seconds) {}

    public function now(): int { return $this->t; }

    public function read(string $url): void { $this->t += (int) ($this->seconds[$url] ?? $this->seconds["*"] ?? 0); }
}

/**
 * The reader of a golden case: a page's recorded entries, found by the page's content (its first
 * line, as the page writes it), whatever the instructions; the row judge passes every row but
 * the ones the case says it rejects; the evaluator asks for nothing more.
 */
final class GoldenReader implements ProviderInterface
{
    /** The key prefix of a page's full copy among the pages and records (GoldenCases::run). */
    public const FULL = 'full:';

    private array $schema = [];

    /**
     * @param array<string, string> $pages
     * @param array<string, list<array<string, string>>> $extractions
     * @param array<string, array<string, string>> $records
     * @param list<string> $offTarget
     * @param list<string> $offSubject
     */
    public function __construct(private readonly array $pages, private readonly array $extractions, private readonly array $records,
        private readonly array $offTarget, private readonly array $offSubject = []) {}

    public function withOutputSchema(array $schema): ProviderInterface { $c = clone $this; $c->schema = $schema; return $c; }
    public function withTools(array $tools): ProviderInterface { return $this; }
    public function getName(): string { return 'golden'; }
    public function stream(array $messages, array $options = []): \Generator { yield ''; }
    public function embed($input, array $options = []) { return []; }

    public function complete(array $messages, array $options = []): array
    {
        $system = implode("\n", array_map(static fn($m) => ($m['role'] ?? '') === 'system' ? (string) ($m['content'] ?? '') : '', $messages));
        $user = implode("\n", array_map(static fn($m) => ($m['role'] ?? '') === 'system' ? '' : (string) ($m['content'] ?? ''), $messages));
        $props = (array) ($this->schema['properties'] ?? []);
        $page = $this->page($user);
        $answer = match (true) {
            isset($props['rows']) => ['rows' => $page === null ? [] : array_map(static fn(array $e): array => $e + ['_detail_url' => ''], $this->extractions[$page] ?? [])],
            str_starts_with($system, 'Extract the single record') => (object) ($page === null ? [] : ($this->records[$page] ?? [])),
            isset($props['verdicts']) => ['verdicts' => array_map(fn(array $r): array => ['index' => (int) ($r['index'] ?? 0)] + $this->verdict((array) ($r['data'] ?? [])),
                preg_match('/^ROWS: (.*)$/m', $user, $m) ? (array) json_decode($m[1], true) : [])],
            isset($props['on_target']) => $this->verdict([]),
            isset($props['next_queries']) => ['next_queries' => [], 'diminishing_returns' => true, 'notes' => ''],
            $this->schema === [] => null,
            default => (object) array_map(static fn($p) => match ($p['type'] ?? 'string') { 'array' => [], 'object' => new \stdClass(), 'boolean' => false, 'number', 'integer' => 0, default => '' }, $props),
        };
        return ['content' => $answer === null ? '' : (string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'usage' => ['input_tokens' => 0, 'output_tokens' => 0]];
    }

    /** The case's page whose first line the text shows. */
    private function page(string $text): ?string
    {
        foreach ($this->pages as $url => $md) {
            $first = trim((string) strtok(ltrim($md), "\n"));
            if ($first !== '' && str_contains($text, $first)) { return (string) $url; }
        }
        return null;
    }

    private function verdict(array $data): array
    {
        $kind = null;
        $subject = null;
        foreach ($data as $v) {
            if (is_string($v) && in_array($v, $this->offTarget, true)) { $kind = $v; }
            if (is_string($v) && in_array($v, $this->offSubject, true)) { $subject = $v; }
        }
        return ['completeness' => 1.0, 'on_target' => $kind === null, 'plausible' => true, 'confidence' => 0.9, 'missing_fields' => [], 'escalate' => false,
            'on_subject' => $subject !== null ? 'no' : 'yes', 'subject_confidence' => 0.95, 'subject_quote' => (string) $subject,
            'subject_reason' => $subject !== null ? 'its own name says it is about another subject' : ''];
    }
}
