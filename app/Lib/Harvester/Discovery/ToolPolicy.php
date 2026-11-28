<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\Campaign\{CampaignStepper, PassEvents, ToolLedger};
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Knowledge\{ToolCatalog, ToolOutcomes};

/**
 * Which tools a pass uses and in what order, for the assignment in hand (what one row is, its
 * place, its columns, its limits) and what the tool knowledge base says of each tool (ToolCatalog:
 * what it returns, the kind of result it gives and what it costs; ToolOutcomes: what it gave
 * earlier searches of the same kind of row). Quality first (the share of a tool's rows right), then
 * credits per right row, then seconds. A parked change (tool_policy, off: app/Config/parked.json).
 *
 * One rule for every tool and every kind of row: the catalog matches each source's kind of result
 * against what one row is (ToolCatalog::matches: the head word of the entity type and terms in any
 * language, and the columns' fit), and every matching source is used alongside web search. No code
 * path here names a kind of row, a site or a language. At the pass start (plan()):
 * - a SERP search type that matches (jobs, news, maps, videos, images: whichever fits) joins with
 *   the plan's first web searches, in their language;
 * - a guides' category that matches gives its site searches (whose required parameters are search
 *   words or a free-text place, of the search's own country or a generic site), the ones that kept
 *   rows before first, one to explore when none has data; and its listing recipes' hosts: their
 *   result pages are read before the others (a recipe reads them with no AI);
 * - a reading tool that matches (/extract, for an article-shaped row read on its own page) reads
 *   the rows' own pages it is fit for (Discoverer::followStep);
 * - an answer engine (/chatgpt, /gemini, Google's AI mode) names candidates only where the evidence
 *   says the plan's own searches do poorly: when the request states a relation to something it names
 *   (its searches reach pages about other subjects), or when what they gave this kind of row before
 *   is weak (few right rows per credit, or a poor share right); never by default. Each name is a
 *   lead searched for its own page (CampaignStepper's lead follow-ups) and a row only once that page
 *   is read, never a row from the answer;
 * - a tool whose learned precision is under min_precision, or that gave no right row after its
 *   calls, is not used (the plan's own searches of it are paused for the pass).
 * Right rows are a tool's kept rows less those found wrong since (Knowledge\ToolMarks: the user's
 * cuts and wrong-cell marks, an offline check's), learned per kind of row (ToolCatalog::kindOf).
 *
 * Added tools run alongside the plan's own searches, never instead of them (share(), Frontier::
 * nextStep's $added): the plan keeps each round's full share of new searches, and each added tool
 * runs on a share of its own, earned by evidence: one that gave more right rows per credit than the
 * plan's own searches for the kind (or where those have none) takes turns with them from the round's
 * first search, with as many steps as its value earns; a worse one gets one step a round, and one
 * with no data (exploration) explore_per_round steps, each only once the plan's own work of the
 * round is done (its searches and the pages they found), so it never displaces a tool with a
 * measured yield. An answer engine's name checks are steps of its share.
 *
 * Within the pass (afterStep, afterRound): a tool that gave nothing after pause_after_calls calls or
 * pause_after_credits credits is paused for the rest of the pass (never web search itself); a search
 * type that gives more entities a call than web search gets more of the plan's searches, and takes
 * turns with them from then on. Exploration: a tool with no data adds at most explore_calls calls,
 * and all such together at most explore_share of the plan's web searches.
 *
 * Every decision is said in the pass's notices (the What happened list) and kept in its trace
 * (trace(): the tool trace, Knowledge\ToolTrace). Deterministic: the same assignment, plan and
 * knowledge give the same decisions.
 */
final class ToolPolicy
{
    /** The SERP API's default search type: plain web search. */
    private const WEB = 'search';

    /** @var array<string, true> keys of the inputs the policy added */
    private array $added = [];
    /** @var array<string, string> tool => why it is paused for the pass */
    private array $paused = [];
    /** @var list<string> */
    private array $notices = [];
    /** @var list<array<string,mixed>> */
    private array $decisions = [];
    /** @var list<array<string,mixed>> what the pass did on the way (pauses, promotions, answers) */
    private array $events = [];
    /** @var list<string> the plan's plain web searches, in order (the source of more typed searches) */
    private array $plain = [];
    /** @var array<string, array<string,mixed>> a plain search's own parameters (its language), by its text */
    private array $plainParams = [];
    /** @var array<string, int> typed search type => plain searches already turned into it */
    private array $converted = [];
    /** @var array<string, true> search types the policy chose */
    private array $chosenTypes = [];
    /** @var array<string, true> hosts whose listing pages a matching category's recipe reads: read before the others */
    private array $recipeHosts = [];
    /** @var list<array<string,mixed>> the catalog's matches for the search (ToolCatalog::matches) */
    private array $matches = [];
    /** @var array<string, array{share: int, ahead: bool, why: string}> an added tool's share of each round (share()) */
    private array $shares = [];
    /** The best learned value (right rows per 100 credits) of the plan's own searches for the kind; null: no data. */
    private ?float $planValue = null;
    private bool $relation = false;
    private bool $articleReads = false;
    /** @var array<string, int> the engine's round (queries_per_round), when the pass gives it */
    private array $round = [];

    /**
     * @param array<string, array<string, array<string, mixed>>> $outcomes RulesStore::toolOutcomes()
     * @param array<string,mixed> $sources the pass's sources
     * @param array<string,mixed> $budget the pass's budget (target_rows, max_credits...)
     * @param list<array<string,mixed>|object> $schema the pass's columns
     * @param ?string $kind the kind of row its outcomes are kept under (ToolCatalog::kindOf)
     */
    public function __construct(
        private readonly ToolCatalog $catalog,
        private readonly array $outcomes,
        private readonly string $objective,
        private readonly array $sources,
        private readonly array $budget,
        private readonly ?string $kind,
        private readonly bool $hosted = false,
        private readonly array $schema = [],
    ) {
        $this->relation = self::statesRelation($objective, $sources);
        $this->matches = $catalog->matches($sources, $schema);
    }

    public static function forPass(ToolCatalog $catalog, array $outcomes, JobConfig $config, ?string $kind, bool $hosted): self
    {
        return new self($catalog, $outcomes, $config->objective(), $config->sources(), $config->budget(), $kind, $hosted,
            array_map(static fn($f): array => ['name' => $f->name, 'type' => $f->type, 'role' => $f->role ?? null], $config->schema()));
    }

    /** The engine's new searches a round (harvester.yml engine.queries_per_round): an earned share is at least that many. */
    public function roundSize(int $queriesPerRound): self
    {
        $this->round = ['queries_per_round' => max(1, $queriesPerRound)];
        return $this;
    }

    /** The search's own search type (what a query with no type of its own searches). */
    public function ownType(): string
    {
        $own = $this->sources['serp_search_type'] ?? self::WEB;
        return strtolower((string) (is_array($own) ? (reset($own) ?: self::WEB) : ($own ?: self::WEB)));
    }

    /** True when the policy reads the rows' own pages with /extract (an article-shaped row: the catalog's match). */
    public function articleReads(): bool
    {
        return $this->articleReads;
    }

    /**
     * The pass's inputs with the policy's tools: what it adds goes first, the plan's inputs after in
     * their order (the order the typed searches take turns in). Notices and decisions are kept.
     *
     * @param list<DiscoveryInput> $inputs the plan's inputs (DiscoveryComposer)
     * @return list<DiscoveryInput>
     */
    public function plan(array $inputs): array
    {
        $s = $this->settings();
        $own = $this->ownType();
        $keys = [];
        $typedPlanned = [];
        $sitesPlanned = [];
        foreach ($inputs as $in) {
            $keys[self::key($in)] = true;
            if ($in->kind === 'site-search') { $sitesPlanned[strtolower((string) ($in->params['site'] ?? ''))] = true; continue; }
            if ($in->kind !== 'query' || preg_match('#^https?://#i', $in->value)) { continue; }
            $type = strtolower((string) ($in->params['search_type'] ?? ''));
            // The plan's own searches: of the search's own type, or plain web searches (the API's default type).
            if ($type === '' || $type === $own || $type === self::WEB) {
                if (!isset($in->params['lead']) && !in_array($in->value, $this->plain, true)) {
                    $this->plain[] = $in->value;
                    $this->plainParams[$in->value] = array_diff_key($in->params, ['search_type' => 1]);
                }
            } else {
                $typedPlanned[$type] = ($typedPlanned[$type] ?? 0) + 1;
            }
        }
        $web = $this->score('serp:' . $own);
        // What the plan's own searches gave this kind of row before (its own type, and plain web search): what an added tool is weighed against.
        foreach (array_unique(['serp:' . $own, 'serp:' . self::WEB]) as $t) {
            $sc = $t === 'serp:' . $own ? $web : $this->score($t);
            if ($sc['data']) { $this->planValue = max($this->planValue ?? 0.0, (float) $sc['value']); }
        }
        $exploreLeft = max(1, (int) floor((float) $s['explore_share'] * max(1, count($this->plain))));
        $front = [];
        $country = $this->country();
        // Search types first (one call, a page of results), then the categories' site searches and recipes, then the reading tools.
        $order = static fn(array $m): int => str_starts_with((string) $m['source'], 'serp:') ? 0 : (str_starts_with((string) $m['source'], 'category:') ? 1 : 2);
        $matches = $this->matches;
        usort($matches, static fn($a, $b) => [$order($a), -$a['score']] <=> [$order($b), -$b['score']]);
        foreach ($matches as $m) {
            $source = (string) $m['source'];
            $matched = 'its results are ' . $m['what'] . ', ' . self::byWords($m);

            // A reading tool for the rows' own pages.
            if (isset($m['reads'])) {
                $score = $this->score($source);
                if (($why = $this->unfit($score)) !== null) { $this->decide($source, 'skip', 0, $score, $why); continue; }
                if (!$this->catalog->inEdition($source, $this->hosted)) { continue; }
                $this->articleReads = true;
                $this->decide($source, 'use', 0, $score, $matched . '; it reads the rows\' own pages it is fit for');
                continue;
            }

            // A SERP search type, alongside the plan's web searches.
            if (str_starts_with($source, 'serp:')) {
                $type = substr($source, 5);
                if ($type === $own || $type === self::WEB || !$this->catalog->inEdition($source, $this->hosted)) { continue; }
                $score = $this->score($source);
                if (($why = $this->unfit($score)) !== null) {
                    $this->pause($source, $why);
                    $this->decide($source, 'skip', 0, $score, $why);
                    continue;
                }
                $want = $score['data'] ? (int) $s['typed_searches_added'] : min((int) $s['explore_calls'], (int) $s['typed_searches_added'], $exploreLeft);
                $have = $typedPlanned[$type] ?? 0;
                $add = [];
                foreach ($this->plain as $q) {
                    if (count($add) + $have >= $want) { break; }
                    $in = new DiscoveryInput('query', $q, ($this->plainParams[$q] ?? []) + ['search_type' => $type]);
                    if (isset($keys[self::key($in)])) { $have++; continue; }
                    $add[] = $in;
                }
                if (!$score['data']) { $exploreLeft = max(0, $exploreLeft - count($add)); }
                $this->converted[$type] = count($add) + $have;
                $this->chosenTypes[$type] = true;
                foreach ($add as $in) { $front[] = [$score['value'], $in]; }
                if ($add !== []) { $this->shareOf($source, $score); }
                $this->decide($source, $add === [] ? 'keep' : 'add', count($add), $score, $matched . '; ' . $this->typedReason($source, $score, $have) . $this->shareWords($source));
                continue;
            }

            // A guides' category: its site searches, and its listing recipes' hosts read first.
            if (str_starts_with($source, 'category:')) {
                $category = substr($source, strlen('category:'));
                foreach ($this->catalog->listingHostsOf($category) as $h) { $this->recipeHosts[$h] = true; }
                $sites = [];
                foreach ($this->catalog->siteSearchesOf($category, $country) as $i => $sr) {
                    if (isset($sitesPlanned[$sr->domain])) { continue; }
                    $sc = $this->score('site_search:' . $sr->domain);
                    $sites[] = [$sc['data'] ? 0 : 1, $sc['data'] ? -$sc['value'] : 0.0, $i, $sr, $sc];
                }
                usort($sites, static fn($a, $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
                $added = 0;
                foreach ($sites as [, , , $sr, $score]) {
                    $tool = 'site_search:' . $sr->domain;
                    if ($added >= (int) $s['site_searches_added']) { break; }
                    if (($why = $this->unfit($score)) !== null) { $this->decide($tool, 'skip', 0, $score, $why); continue; }
                    // With no data, one site search of the category is tried (a small share), when the category fits by what one row is
                    // and the site's own results (its result recipe's fields) give at least half the columns asked.
                    if (!$score['data'] && ($exploreLeft <= 0 || $m['by'] === 'fields' || $added > 0 || $this->resultFit($tool) < 0.5)) { continue; }
                    $search = $this->siteSearchValues($sr);
                    if ($search === null) { continue; }
                    $in = new DiscoveryInput('site-search', SiteSearchStrategy::label($sr->domain, $search), ['site' => $sr->domain, 'search' => $search]);
                    if (isset($keys[self::key($in)])) { continue; }
                    $front[] = [$score['value'], $in];
                    $added++;
                    if (!$score['data']) { $exploreLeft--; }
                    $this->shareOf($tool, $score);
                    $this->decide($tool, 'add', 1, $score, $matched . '; ' . ($score['data']
                        ? 'its own search gave ' . self::rowsWord((int) $score['correct']) . ' right for earlier searches of this kind'
                        : 'the site guides list ' . $sr->domain . ' in this category (' . ($this->catalog->tool($tool)['status'] ?? '') . '), tried once'));
                }
                $this->decide($source, 'match', $added, $this->score($source), $matched . ($this->recipeHosts !== [] ? '; results on its ' . count($this->recipeHosts) . ' sites with listing recipes are read first' : ''));
            }
        }
        foreach (array_keys($sitesPlanned) as $site) {
            $tool = 'site_search:' . $site;
            $score = $this->score($tool);
            if (($why = $this->unfit($score)) !== null) { $this->pause($tool, $why); $this->decide($tool, 'pause', 0, $score, $why); }
        }

        // An answer engine names candidates.
        $answer = $this->answerInput();
        if ($answer !== null) {
            [$in, $tool, $score, $why] = $answer;
            if (!isset($keys[self::key($in)])) { $front[] = [$score['value'], $in]; }
            $this->shareOf($tool, $score);
            $this->decide($tool, 'add', 1, $score, $why . $this->shareWords($tool));
        }

        // The plan's own typed searches of a type found unfit are paused.
        foreach ($typedPlanned as $type => $n) {
            $tool = 'serp:' . $type;
            if (isset($this->paused[$tool]) || isset($this->chosenTypes[$type])) { continue; }
            $score = $this->score($tool);
            if (($why = $this->unfit($score)) !== null) { $this->pause($tool, $why); $this->decide($tool, 'pause', 0, $score, $why); }
        }

        // A tool that earned it goes first (it takes turns with the plan's searches); any other after the plan's inputs.
        usort($front, static fn($a, $b) => $b[0] <=> $a[0]);
        $ahead = [];
        $after = [];
        foreach ($front as [, $in]) {
            $k = self::key($in);
            if (isset($keys[$k])) { continue; }
            $keys[$k] = true;
            $this->added[$k] = true;
            if ($this->shares[self::toolOfInput($in, $own)]['ahead'] ?? false) { $ahead[] = $in; } else { $after[] = $in; }
        }
        $this->decide('serp:' . $own, 'keep', count($this->plain), $web, 'the plan\'s own searches, each round\'s full share of them; the tools above run alongside, on their own share');
        $this->notices[] = $this->summaryNotice();
        foreach ($this->paused as $tool => $why) {
            $this->notices[] = 'Not using ' . $this->label($tool) . ' in this pass: ' . $why;
        }
        return [...$ahead, ...$inputs, ...$after];
    }

    /**
     * The share an added tool's steps run on (Frontier::nextStep's $added): the tool of a cursor the
     * policy added, or of a lead follow-up under one (an answer engine's names), with its share of
     * each round, whether it earned turns with the plan's searches (`ahead`), and, for one that did
     * not, whether its share of the pass's steps is due (`due`: due()); null for the plan's own
     * cursors, which keep the round's full share of searches.
     *
     * @return ?array{tool: string, share: int, ahead: bool, due: bool}
     */
    public function share(Cursor $c, Frontier $f): ?array
    {
        $tool = $this->toolOf($c, $f);
        $sh = $tool === null ? null : ($this->shares[$tool] ?? null);
        return $sh === null ? null : ['tool' => $tool, 'share' => $sh['share'], 'ahead' => $sh['ahead'], 'due' => !$sh['ahead'] && $this->due($tool)];
    }

    /** The added tool a cursor is a step of (its root is the policy's), else null. */
    private function toolOf(Cursor $c, Frontier $f): ?string
    {
        $root = $c;
        for ($i = 0; $i < 32 && $root->parent !== null; $i++) {
            $up = $f->get($root->parent);
            if ($up === null) { break; }
            $root = $up;
        }
        return $root->origin === Cursor::FROM_POLICY ? ToolLedger::rootTool($root, $this->ownType()) : null;
    }

    /** Steps of the pass so far, and of each added tool (tick()). */
    private int $steps = 0;
    /** @var array<string, int> */
    private array $toolSteps = [];

    /**
     * A step of the pass ran ($c's): an added tool's share is counted in the pass's own steps as
     * well as in rounds. A round can last the whole pass (many searches and the pages they found:
     * the crawl tool's first live evaluation ran passes of one round of 7 to 8 minutes), and a share
     * given only once the plan's own work of the round was done then never came.
     */
    public function tick(Cursor $c, Frontier $f): void
    {
        $this->steps++;
        $tool = $this->toolOf($c, $f);
        if ($tool !== null && isset($this->shares[$tool])) { $this->toolSteps[$tool] = ($this->toolSteps[$tool] ?? 0) + 1; }
    }

    /**
     * True while an added tool that has not earned its turns took fewer than its share of the
     * pass's steps (stepFraction()): its steps are then due, and take turns with the plan's own
     * pages after the round's new searches (Frontier::nextStep), never ahead of them; past it,
     * they wait for the plan's own work of the round as before, on its share of the round.
     */
    public function due(string $tool): bool
    {
        $sh = $this->shares[$tool] ?? null;
        if ($sh === null || $sh['ahead']) { return false; }
        // Never more than its share: a quarter of four steps is one, of five still one.
        return ($this->toolSteps[$tool] ?? 0) < (int) floor($this->stepFraction($tool) * $this->steps + 1e-9);
    }

    /** An added tool's share of the pass's steps: no data, explore_share (a quarter); worse than the plan's searches, worse_share (a tenth); earned, none (it takes turns). */
    public function stepFraction(string $tool): float
    {
        $s = $this->settings();
        return match ($this->shares[$tool]['why'] ?? null) {
            'explore' => (float) $s['explore_share'],
            'behind' => (float) $s['worse_share'],
            default => 0.0,
        };
    }

    /**
     * An added tool's share of each round, earned by evidence: its learned value for the kind (right
     * rows per 100 credits) against the plan's own searches' (planValue). Better or as good, or the
     * plan's searches have no data: it takes turns with them (ahead), with as many steps a round as
     * its value earns against theirs, at least the plan's queries_per_round and at most
     * earned_share_max. Worse: one step a round, once the plan's own work of the round (its searches
     * and the pages they found) is done. No data (exploration): explore_per_round steps, also once
     * that is done: it never displaces a tool with a measured yield.
     */
    private function shareOf(string $tool, array $score): void
    {
        $s = $this->settings();
        $per = max(1, (int) $s['queries_per_round']);
        if (!$score['data']) {
            $this->shares[$tool] = ['share' => max(1, (int) $s['explore_per_round']), 'ahead' => false, 'why' => 'explore'];
            return;
        }
        $value = (float) $score['value'];
        if ($this->planValue === null || $value >= $this->planValue) {
            $ratio = $this->planValue === null || $this->planValue <= 0.0 ? PHP_FLOAT_MAX : $value / $this->planValue;
            $this->shares[$tool] = ['share' => (int) max($per, min((float) $s['earned_share_max'], ceil($per * $ratio))), 'ahead' => true, 'why' => 'earned'];
            return;
        }
        $this->shares[$tool] = ['share' => 1, 'ahead' => false, 'why' => 'behind'];
    }

    /** What a tool's share says, for its decision. */
    private function shareWords(string $tool): string
    {
        $sh = $this->shares[$tool] ?? null;
        if ($sh === null) { return ''; }
        return match ($sh['why']) {
            'earned' => '; it gave more right rows per credit than the plan\'s own searches for this kind: it takes turns with them, up to ' . $sh['share'] . ' steps a round',
            'behind' => '; it gave fewer right rows per credit than the plan\'s own searches for this kind: one step a round, once their round is done',
            default => '; no data for this kind yet: ' . $sh['share'] . ' ' . ($sh['share'] === 1 ? 'step' : 'steps') . ' a round, once the plan\'s own round is done',
        };
    }

    /** The tool an input the policy adds is (ToolLedger::rootTool of its cursor). */
    private static function toolOfInput(DiscoveryInput $in, string $own): string
    {
        return ToolLedger::rootTool(Cursor::forInput($in, [], Cursor::FROM_POLICY), $own);
    }

    /** True when the policy added this input (its cursor is the policy's, never pruned with the plan). */
    public function added(DiscoveryInput $in): bool
    {
        return isset($this->added[self::key($in)]);
    }

    /** The notices said since the last call. @return list<string> */
    public function notices(): array
    {
        $n = $this->notices;
        $this->notices = [];
        return $n;
    }

    /**
     * Which of the plan's cursors take turns with the web searches (Frontier::nextStep's $typed): the
     * plan's typed searches and site searches (CampaignStepper::typedSearches, the parked change
     * typed_searches_first's own test); and the result pages on a matching category's listing-recipe
     * hosts, read before the other pages. The policy's own tools run on their share (share()).
     *
     * @return callable(Cursor):bool
     */
    public function preferred(): callable
    {
        $typed = CampaignStepper::typedSearches($this->ownType());
        $hosts = $this->recipeHosts;
        return static function (Cursor $c) use ($typed, $hosts): bool {
            if ($typed($c)) { return true; }
            // A result page on a site whose listing recipe reads this kind of row (no AI): read before the other pages.
            if ($hosts === [] || $c->kind !== Cursor::LISTING) { return false; }
            $h = strtolower($c->host);
            for ($i = 0; $i < 4 && $h !== '' && str_contains($h, '.'); $i++) {
                if (isset($hosts[$h])) { return true; }
                $h = substr($h, (int) strpos($h, '.') + 1);
            }
            return false;
        };
    }

    /** True when the cursor's tool is paused for the rest of the pass. */
    public function paused(string $tool, Cursor $c): bool
    {
        return isset($this->paused[$tool]);
    }

    /**
     * After a step of $tool: an answer engine's names are said; a tool that gave nothing after its
     * calls or credits allowance is paused for the rest of the pass (never web search, never fill).
     *
     * @param list<Cursor> $found the cursors the step led to
     */
    public function afterStep(string $tool, Cursor $c, array $found, ToolLedger $ledger, ?PassEvents $events = null): void
    {
        if (is_string($c->params['answer_engine'] ?? null) && $c->parent === null) {
            $n = count(array_filter($found, static fn(Cursor $f): bool => $f->isLeadFollowUp()));
            $this->events[] = ['at' => 'answer', 'tool' => $tool, 'candidates' => $n, 'error' => $c->lastError];
            $msg = $n > 0
                ? 'Asked ' . $this->label($tool) . ' to name ' . $this->plural() . ': ' . $n . ' ' . ($n === 1 ? 'name' : 'names') . ' to check, each on its own page before it counts as a row'
                : 'Asked ' . $this->label($tool) . ' to name ' . $this->plural() . ': it gave no names to check' . ($c->lastError !== null ? ' (it did not answer)' : '');
            $events?->notice($msg);
        }
        if (isset($this->paused[$tool]) || in_array($tool, ['serp:' . self::WEB, 'serp:' . $this->ownType(), 'fill', 'seed_url', 'listing', 'lead_page', 'lead_search'], true)) { return; }
        $s = $this->settings();
        $t = $ledger->totals($tool);
        if ($t['entities'] + $t['merged'] > 0) { return; }
        if ($t['calls'] < (int) $s['pause_after_calls'] && $t['credits'] < (float) $s['pause_after_credits']) { return; }
        $why = $t['calls'] . ' ' . ($t['calls'] === 1 ? 'call' : 'calls') . ' and ' . (int) round($t['credits']) . ' credits gave no new rows';
        $this->pause($tool, $why);
        $this->events[] = ['at' => 'pause', 'tool' => $tool, 'calls' => $t['calls'], 'credits' => round($t['credits'], 2)];
        $events?->notice('Stopped using ' . $this->label($tool) . ' for the rest of this pass: ' . $why);
    }

    /**
     * After a round: a search type the policy chose that gave more entities a call than web search
     * (and at least one) gets more of the plan's web searches, typed_searches_added more, as new
     * policy cursors. Returns the cursors to add to the frontier.
     *
     * @return list<Cursor>
     */
    public function afterRound(ToolLedger $ledger, array $serpOpts = [], ?PassEvents $events = null): array
    {
        $s = $this->settings();
        $own = $this->ownType();
        // The plan's own searches: of the search's own type and plain web searches.
        $calls = 0;
        $gave = 0;
        foreach (array_unique(['serp:' . $own, 'serp:' . self::WEB]) as $t) { $x = $ledger->totals($t); $calls += $x['calls']; $gave += $x['entities'] + $x['merged']; }
        $webRate = $calls > 0 ? $gave / $calls : 0.0;
        $out = [];
        foreach (array_keys($this->chosenTypes) as $type) {
            $tool = 'serp:' . $type;
            if (isset($this->paused[$tool])) { continue; }
            $t = $ledger->totals($tool);
            $rate = $t['calls'] > 0 ? ($t['entities'] + $t['merged']) / $t['calls'] : 0.0;
            if ($t['calls'] === 0 || $rate < 1.0 || $rate <= $webRate) { continue; }
            $from = $this->converted[$type] ?? 0;
            $more = array_slice($this->plain, $from, (int) $s['typed_searches_added']);
            if ($more === []) { continue; }
            $this->converted[$type] = $from + count($more);
            // It gave more than web search in this pass: it takes turns with the plan's searches from now on.
            $this->shares[$tool] = ['share' => max((int) $s['queries_per_round'], (int) ($this->shares[$tool]['share'] ?? 0)), 'ahead' => true, 'why' => 'earned'];
            foreach ($more as $q) {
                $in = new DiscoveryInput('query', $q, ($this->plainParams[$q] ?? []) + ['search_type' => $type]);
                $this->added[self::key($in)] = true;
                $out[] = Cursor::forInput($in, $serpOpts, Cursor::FROM_POLICY);
            }
            $this->events[] = ['at' => 'promote', 'tool' => $tool, 'added' => count($more), 'entities_per_call' => round($rate, 2), 'web_entities_per_call' => round($webRate, 2)];
            $events?->notice('More ' . $this->label($tool) . ': ' . round($rate, 1) . ' new rows a search so far, against ' . round($webRate, 1) . ' for web searches');
        }
        return $out;
    }

    /** The pass's decisions and what it did, for its trace. @return array<string,mixed> */
    public function trace(): array
    {
        return ['kind' => $this->kind, 'relation' => $this->relation, 'own_type' => $this->ownType(), 'article_reads' => $this->articleReads,
            'matches' => array_map(static fn(array $m): array => array_intersect_key($m, ['source' => 1, 'score' => 1, 'by' => 1, 'fit' => 1]), $this->matches),
            'decisions' => $this->decisions, 'paused' => $this->paused, 'events' => $this->events, 'shares' => $this->shares, 'plan_value' => $this->planValue];
    }

    /**
     * A tool's score for this kind of row: its precision (learned: the share of its rows right, its
     * kept rows less those found wrong since; else the prior), right rows a call (learned, else what
     * the catalog says a call returns at the prior precision), credits and seconds a call (learned,
     * else the catalog's), and the value it is ranked by: right rows per 100 credits, its seconds as
     * the tie-break. The raw kept and wrong counts are given beside.
     *
     * @return array{data: bool, precision: float, precision_learned: ?float, kept_per_call: float, credits: float, seconds: float, value: float, per_minute: float, kept: float, correct: float, wrong: float, calls: float}
     */
    public function score(string $tool): array
    {
        $s = $this->settings();
        $st = ToolOutcomes::stats($this->outcomes, $tool, $this->kind, (int) $s['min_rows_for_precision']);
        $cat = $this->catalog->tool($tool) ?? [];
        $credits = $st['credits_per_call'] ?? (is_numeric($cat['credits'] ?? null) ? (float) $cat['credits'] : 5.0);
        $seconds = $st['seconds_per_call'] ?? (is_numeric($cat['seconds'] ?? null) ? (float) $cat['seconds'] : 10.0);
        $precision = $st['precision'] ?? (float) $s['prior_precision'];
        $data = $st['kind_data'] && $st['calls'] >= 1;
        if ($data) {
            // Its right rows: what it kept less what was found wrong since (ToolMarks: marks, offline checks).
            $keptPerCall = $st['calls'] > 0 ? $st['correct'] / $st['calls'] : 0.0;
            $credits = $st['credits'] / max(1.0, $st['calls']);
            $seconds = $st['seconds'] > 0 ? $st['seconds'] / max(1.0, $st['calls']) : $seconds;
        } else {
            // A call's rows as the catalog says it returns them (rows: its results; links: one in three leads to rows),
            // at the prior precision; an answer's names are leads (a third of them confirmed).
            $per = (float) ($cat['results_per_call'] ?? 0);
            $keptPerCall = match ((string) ($cat['returns'] ?? 'links')) {
                'rows' => ($per > 0 ? $per : 5.0) * $precision,
                'answer' => (float) ($this->catalog->answerSettings()['max_candidates'] ?? 20) / 3 * $precision,
                default => ($per > 0 ? $per : 10.0) / 3 * $precision,
            };
            // Reading what a links or answer tool leads to costs its pages' reads too (a page read a lead or a listing);
            // a tool's credits learned on other kinds of row hold them already.
            if ($st['credits_per_call'] === null && in_array((string) ($cat['returns'] ?? 'links'), ['links', 'answer'], true)) {
                $page = (float) ($this->catalog->credits('markdown') ?? 10.0);
                $credits += ($per > 0 ? $per : 10.0) / 3 * $page;
            }
        }
        $value = $credits > 0 ? $keptPerCall / $credits * 100 : $keptPerCall * 100;
        return ['data' => $data, 'precision' => round($precision, 4), 'precision_learned' => $st['precision'], 'kept_per_call' => round($keptPerCall, 4),
            'credits' => round($credits, 2), 'seconds' => round($seconds, 2), 'value' => round($value, 4),
            'per_minute' => $seconds > 0 ? round($keptPerCall / $seconds * 60, 4) : 0.0, 'kept' => $st['kept'], 'correct' => $st['correct'], 'wrong' => $st['wrong'], 'calls' => $st['calls']];
    }

    /** Why a scored tool is not used (null: it may be): its learned precision under the bar, or no kept row after its calls. */
    private function unfit(array $score): ?string
    {
        $s = $this->settings();
        if ($score['precision_learned'] !== null && $score['precision_learned'] < (float) $s['min_precision']) {
            return 'earlier searches of this kind found ' . (int) round($score['precision_learned'] * 100) . '% of its rows right, under the ' . (int) round((float) $s['min_precision'] * 100) . '% it needs';
        }
        if ($score['data'] && $score['calls'] >= (int) $s['pause_after_calls'] && $score['correct'] <= 0) {
            return (int) $score['calls'] . ' calls for earlier searches of this kind gave no right row';
        }
        return null;
    }

    /**
     * The answer engine input, when one fits: [input, tool, score, why], or null. An answer engine
     * is a candidate only where the evidence says the plan's own searches do poorly or cannot: when
     * the request states a relation to something it names (a list of a named subject's competitors,
     * suppliers...: the plan's searches reach pages about other subjects), or when what the plan's
     * own searches gave this kind of row before is weak (weakWeb(): few right rows per credit, or
     * under min_precision right). With no evidence either way it is not asked: web search and the
     * plan's own tools are what a kind of row starts with. Of the engines (answer_engines.engines),
     * the one with more right rows per credit once they have data, else the first.
     *
     * @return ?array{0: DiscoveryInput, 1: string, 2: array, 3: string}
     */
    private function answerInput(): ?array
    {
        $a = $this->catalog->answerSettings();
        if ($a === [] || !is_string($a['prompt'] ?? null)) { return null; }
        $weak = $this->weakWeb();
        $why = match (true) {
            $this->relation => 'the request asks for things related to something it names; an answer engine names candidates, each checked on its own page',
            $weak !== null => $weak . '; an answer engine names candidates, each checked on its own page',
            default => null,
        };
        if ($why === null) { return null; }
        $best = null;
        foreach ((array) ($a['engines'] ?? ['answer:chatgpt', 'answer:gemini']) as $tool) {
            $tool = (string) $tool;
            if ($this->catalog->tool($tool) === null || !$this->catalog->inEdition($tool, $this->hosted)) { continue; }
            if (str_starts_with($tool, 'serp:') && !in_array(substr($tool, 5), $this->catalog->knowledge()?->serpParams()['search_types'] ?? [], true)) { continue; }
            $score = $this->score($tool);
            if (($unfit = $this->unfit($score)) !== null) { $this->decide($tool, 'skip', 0, $score, $unfit); continue; }
            // The first while none has data; the one with more right rows per credit once one has.
            if ($best === null || ($score['data'] && (!$best[1]['data'] || $score['value'] > $best[1]['value']))) { $best = [$tool, $score]; }
        }
        if ($best === null) { return null; }
        [$tool, $score] = $best;
        $target = (int) ($this->budget['target_rows'] ?? 0);
        $n = max(5, min((int) ($a['max_candidates'] ?? 20), $target > 0 ? 2 * $target : 20));
        $prompt = strtr((string) $a['prompt'], ['{request}' => trim(preg_replace('/\s+/', ' ', $this->objective) ?? ''), '{n}' => (string) $n, '{plural}' => $this->plural()]);
        return [new DiscoveryInput('query', $prompt, ['answer_engine' => self::engineOf($tool), 'max' => $n]), $tool, $score, $why];
    }

    /**
     * Why the plan's own searches are weak for this kind of row (null: they are not, or nothing is
     * known): each of them (the search's own type, plain web search) with data for the kind spent
     * at least weak_web_min_credits on it, and the best of them gave fewer than
     * min_web_rows_per_100_credits right rows per 100 credits, or found under min_precision of its
     * rows right. Right rows: kept, less those found wrong since (ToolMarks).
     */
    private function weakWeb(): ?string
    {
        $s = $this->settings();
        $a = $this->catalog->answerSettings();
        $known = [];
        foreach (array_unique(['serp:' . $this->ownType(), 'serp:' . self::WEB]) as $t) {
            $st = ToolOutcomes::stats($this->outcomes, $t, $this->kind, (int) $s['min_rows_for_precision']);
            if ($st['kind_data']) { $known[$t] = $st; }
        }
        if ($known === []) { return null; }
        $best = null;
        foreach ($known as $t => $st) {
            if ($st['credits'] < (float) $s['weak_web_min_credits']) { return null; }   // too little spent to call it weak
            $rate = (float) ($st['correct_per_100_credits'] ?? 0.0);
            $poorShare = $st['precision'] !== null && $st['precision'] < (float) $s['min_precision'];
            $weak = $rate < (float) ($a['min_web_rows_per_100_credits'] ?? 1.0) || $poorShare;
            if (!$weak) { return null; }   // one of the plan's own tools does well for this kind
            $best ??= [$t, $st, $rate, $poorShare];
        }
        [, $st, $rate, $poorShare] = $best;
        return $poorShare
            ? 'earlier searches of this kind found ' . (int) round((float) $st['precision'] * 100) . '% of the plan\'s own searches\' rows right'
            : 'earlier searches of this kind found few right rows with the plan\'s own searches (' . round($rate, 2) . ' per 100 credits)';
    }

    /** The engine an answer tool asks (the cursor's answer_engine): answer:chatgpt → chatgpt, serp:ai → ai. */
    public static function engineOf(string $tool): string
    {
        return str_starts_with($tool, 'answer:') ? substr($tool, strlen('answer:')) : substr($tool, (int) strpos($tool, ':') + 1);
    }

    /**
     * The share of the search's columns a tool's own results give (its result recipe's fields, read as the columns are);
     * 0.5 when the guides list no fields for them (unknown: neither ruled in nor out).
     */
    private function resultFit(string $tool): float
    {
        $fields = array_map(static fn(string $f): array => ['name' => $f], (array) ($this->catalog->tool($tool)['row_fields'] ?? []));
        if ($fields === []) { return 0.5; }
        $have = array_values(array_filter(array_unique($this->catalog->schemaFields($fields)), static fn($f): bool => $f !== null));
        // A result's link is its page: it gives a link column and a website column alike.
        if (array_intersect($have, ['link', 'website']) !== []) { $have = array_values(array_unique([...$have, 'link', 'website'])); }
        $columns = $this->catalog->schemaFields($this->schema);
        return $columns === [] ? 0.0 : count(array_filter($columns, static fn($c): bool => $c !== null && in_array($c, $have, true))) / count($columns);
    }

    /**
     * A site search's values: its search words and, when it takes a free-text place, the search's
     * one place. The words are the subject terms the drafter states (sources.terms: the first
     * language's first two; a tag or skill parameter takes the first one alone), else the plan's
     * first web search with its operators left out.
     *
     * @return ?array<string,string>
     */
    private function siteSearchValues(\App\Lib\Harvester\Knowledge\SearchRecipe $sr): ?array
    {
        $param = ToolCatalog::queryParam($sr);
        $subject = [];
        foreach ((array) ($this->sources['terms'] ?? []) as $t) {
            foreach (is_array($t) ? (array) ($t['subject'] ?? []) : [] as $w) {
                if (is_string($w) && trim($w) !== '') { $subject[] = trim($w); }
            }
            if ($subject !== []) { break; }
        }
        $one = $param !== null && preg_match('/\b(tag|skill)\b/u', mb_strtolower($param . ' ' . (string) (array_values(array_filter($sr->params, static fn(array $p): bool => ($p['name'] ?? '') === $param))[0]['description'] ?? '')));
        $words = $subject !== [] ? implode(' ', array_slice($subject, 0, $one ? 1 : 2)) : '';
        foreach ($words === '' ? $this->plain : [] as $q) {
            $words = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace(['/(?<!\S)-?\w+:\S+/u', '/["()]/u', '/\bOR\b/u'], ' ', $q)));
            if ($words !== '') { break; }
        }
        $words = implode(' ', array_slice(preg_split('/\s+/u', $words) ?: [], 0, $one ? 2 : 8));
        if ($param === null || $words === '') { return null; }
        $out = [$param => $words];
        $place = ToolCatalog::placeParam($sr);
        $loc = $this->sources['serp_location'] ?? $this->sources['location'] ?? null;
        if ($place !== null && $place !== $param && is_string($loc) && trim($loc) !== '' && !preg_match('/[,;|\/]/', $loc)) { $out[$place] = trim($loc); }
        return $out;
    }

    /** The search's one country, as a two-letter code (null: none or several). */
    private function country(): ?string
    {
        $places = \App\Lib\Harvester\Service\QueryOrder::places($this->sources['serp_location'] ?? $this->sources['location'] ?? null);
        return count($places) === 1 ? strtolower((string) array_key_first($places)) : null;
    }

    /** What a typed search's decision says. */
    private function typedReason(string $tool, array $score, int $planned): string
    {
        $cat = $this->catalog->tool($tool) ?? [];
        $base = $score['data']
            ? 'gave ' . self::rowsWord((int) $score['correct']) . ' right in ' . (int) $score['calls'] . ' calls for earlier searches of this kind'
            : ((string) ($cat['returns'] ?? '') === 'rows' ? 'it gives this kind of row directly' : 'its results are this kind of page') . ($cat['results_per_call'] ?? null ? ', about ' . (int) $cat['results_per_call'] . ' a call' : '')
                . (($cat['credits'] ?? null) !== null ? ' for ' . (int) $cat['credits'] . ' credits' : '');
        return $base . ($planned > 0 ? '; the plan has ' . $planned . ' already' : '');
    }

    /** The pass's tools in one plain sentence. */
    private function summaryNotice(): string
    {
        $parts = [];
        $sites = [];
        foreach ($this->decisions as $d) {
            $tool = (string) $d['tool'];
            if ($tool === 'serp:' . self::WEB || $tool === 'serp:' . $this->ownType()) { continue; }
            if (str_starts_with($tool, 'site_search:')) { if ($d['action'] === 'add') { $sites[] = substr($tool, strlen('site_search:')); } continue; }
            if (str_starts_with($tool, 'category:')) {
                if ($this->recipeHosts !== [] && $d['action'] === 'match') { $parts[] = 'results on sites the guides read with a recipe first'; }
                continue;
            }
            if ($d['action'] === 'use') { $parts[] = $this->label($tool) . ' for the rows\' own pages'; continue; }
            if (!in_array($d['action'], ['add', 'keep'], true)) { continue; }
            if ($d['tool'] !== null && in_array($tool, (array) ($this->catalog->answerSettings()['engines'] ?? []), true)) { $parts[] = $this->label($tool) . ' to name candidates'; continue; }
            $parts[] = $this->label($tool) . ($d['inputs'] > 0 ? ' (' . $d['inputs'] . ' added)' : ' (the plan\'s own)');
        }
        if ($sites !== []) { $parts[] = (count($sites) === 1 ? 'the own search of ' : 'the own searches of ') . implode(' and ', $sites); }
        $what = null;
        foreach ($this->matches as $m) { if (!isset($m['reads'])) { $what = (string) $m['what']; break; } }
        if ($parts === []) {
            return 'Tools for this search' . ($what !== null ? ' (' . $what . ')' : '') . ': web searches only, no other tool fits it better';
        }
        return 'Tools for this search' . ($what !== null ? ' (' . $what . ')' : '') . ': ' . self::listWords(array_values(array_unique($parts))) . ', alongside the plan\'s own searches';
    }

    /** How a match was made, in words. @param array{by: string, fit: float} $m */
    private static function byWords(array $m): string
    {
        return match ($m['by']) {
            'kind' => 'as one row of this search is',
            'kind word' => 'a word of what one row is',
            default => 'and they hold ' . (int) round($m['fit'] * 100) . '% of the columns asked',
        };
    }

    private function decide(string $tool, string $action, int $inputs, array $score, string $why): void
    {
        $this->decisions[] = ['tool' => $tool, 'label' => $this->label($tool), 'action' => $action, 'inputs' => $inputs, 'why' => $why, 'score' => $score];
    }

    private function pause(string $tool, string $why): void
    {
        $this->paused[$tool] ??= $why;
    }

    /** A tool's name as people read it. */
    private function label(string $tool): string
    {
        if (str_starts_with($tool, 'site_search:')) { return 'the own search of ' . substr($tool, strlen('site_search:')); }
        if (str_starts_with($tool, 'category:')) { return (string) ($this->catalog->categories()[substr($tool, strlen('category:'))]['what'] ?? $tool); }
        return (string) ($this->catalog->tool($tool)['label'] ?? $tool);
    }

    /** The plural noun of one row, as the plan writes it. */
    private function plural(): string
    {
        foreach ((array) ($this->sources['entity_terms'] ?? []) as $t) {
            if (is_string($t) && trim($t) !== '') { return trim($t); }
        }
        $type = trim((string) ($this->sources['entity_type'] ?? ''));
        return $type !== '' ? (str_ends_with($type, 's') ? $type : $type . 's') : 'them';
    }

    /** @return array<string, int|float> the policy knobs, the curated file's over these defaults */
    private function settings(): array
    {
        return array_replace(['min_precision' => 0.5, 'min_rows_for_precision' => 10, 'prior_precision' => 0.7, 'explore_share' => 0.25, 'explore_calls' => 2,
            'pause_after_calls' => 3, 'pause_after_credits' => 60, 'site_searches_added' => 2, 'typed_searches_added' => 3,
            'queries_per_round' => 4, 'explore_per_round' => 2, 'earned_share_max' => 20, 'weak_web_min_credits' => 100, 'worse_share' => 0.1], $this->catalog->policySettings(), $this->round);
    }

    /**
     * True when the request states a relation to something it names (competitors of X, X
     * alternatives): a word of the request or of what one row is that is a relation word
     * (app/Config/relation_words.json), singular or plural, in any of its languages.
     *
     * @param array<string,mixed> $sources
     */
    public static function statesRelation(string $objective, array $sources = []): bool
    {
        $words = self::relationWords();
        if ($words === []) { return false; }
        $is = static fn(string $w): bool => isset($words[$w]) || isset($words[ToolCatalog::singular($w)]) || isset($words[rtrim($w, 's')]);
        // What one row is, said as a relation ("competitor"): its head word.
        $type = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(is_string($sources['entity_type'] ?? null) ? $sources['entity_type'] : ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($type !== [] && $is((string) end($type))) { return true; }
        // The request: a relation word as the head of its phrase ("Ujeebu competitors with...", "alternatives to Notion"),
        // never a modifier ("peer-reviewed papers", "customer reviews"); in a script with no letter case, wherever it stands.
        $text = mb_strtolower($objective);
        if (!preg_match_all('/(?<![\p{L}\p{N}-])([\p{L}\p{N}]+)(?![\p{L}\p{N}-])(?=(\s*[\p{L}\p{N}]+)?)/u', $text, $m, PREG_SET_ORDER)) { return false; }
        foreach ($m as $hit) {
            $w = $hit[1];
            if (!$is($w)) { continue; }
            $next = trim((string) ($hit[2] ?? ''));
            if (!preg_match('/^[a-z]/u', $w) || $next === '' || in_array($next, self::LINK_WORDS, true)) { return true; }
        }
        return false;
    }

    /** Words after which a relation word is the head of its phrase (ToolCatalog's, in the request languages the engine meets). */
    private const LINK_WORDS = ToolCatalog::LINK_WORDS;

    /** @var array<string, true>|null */
    private static ?array $relations = null;

    /** @return array<string, true> */
    private static function relationWords(): array
    {
        if (self::$relations === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/relation_words.json'), true);
            self::$relations = array_fill_keys(array_map(static fn($w): string => mb_strtolower((string) $w), (array) ($j['words'] ?? [])), true);
        }
        return self::$relations;
    }

    private static function key(DiscoveryInput $in): string
    {
        $p = $in->params;
        ksort($p);
        return $in->kind . ':' . $in->value . ($p !== [] ? ':' . json_encode($p) : '');
    }

    private static function rowsWord(int $n): string
    {
        return $n . ' ' . ($n === 1 ? 'row' : 'rows');
    }

    /** "a", "a and b", "a, b and c". @param list<string> $parts */
    private static function listWords(array $parts): string
    {
        if (count($parts) <= 1) { return implode('', $parts); }
        return implode(', ', array_slice($parts, 0, -1)) . ' and ' . end($parts);
    }
}
