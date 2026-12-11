<?php
namespace App\Lib\Harvester\Service;

/**
 * The user-facing words for a search's state. One place, so every screen says the same thing.
 */
final class SearchCopy
{
    private const PILLS = [
        'planning' => 'Planning',
        'running'  => 'Running',
        'paused'   => 'Paused',
        'waiting'  => 'Needs you',
        'done'     => 'Done',
        'stopped'  => 'Stopped',
    ];

    /** The `.st` pill modifier per status (the --st-* palette in sj.css; `need` is the orange decision style). */
    private const PILL_CLASSES = [
        'planning' => 'plan', 'running' => 'run', 'waiting' => 'need', 'done' => 'done',
        'paused' => 'paused', 'stopped' => 'stopped',
    ];

    private const STOP_REASONS = [
        'plateau'         => 'Plateau: too many sources found nothing new',
        'exhausted'       => 'The sources we found are used up',
        'max_rows'        => 'Reached your row limit',
        'max_credits'     => 'Reached your credit limit',
        'max_passes'      => 'Reached the run limit',
        'max_time'        => 'Reached the time limit',
        'stopped_by_user' => 'Stopped by you',
        'finished_by_user' => 'Finished by you',
        'monthly_cap'     => "Reached this search's monthly credit limit",
        'out_of_credits'  => "You're out of credits",
        'ai_cap'          => 'A run reached the AI limit for one run, so the search stopped',
        // Hosted: the ScourJet key's own monthly cap, and an account the provider blocked (Account\KeyLimits), as the account's.
        'key_cap'         => 'Your account reached its monthly limit, so the search stopped',
        'account_blocked' => 'Your account is blocked, so the search stopped',
        'llm_budget'      => 'Reached the monthly LLM budget',
        'llm_budget_project' => "Reached this search's monthly LLM limit",
        'llm_unavailable' => 'The planning service is unavailable',
        // The request was declined while it was planned (Llm\AnswerRefused): a new wording, not a retry, may go through.
        'request_declined' => 'This request was declined. Try rewording it',
        'planning_failed' => "Couldn't work out how to search for this",
        // The planner's answer ran past the output limit twice, the second time asked for a shorter plan (Planner::draft).
        'plan_too_long'   => 'The search plan came out too long, even when asked for a shorter one',
        'worker_died'     => 'The search stopped before it finished this run',
        'worker_error'    => 'An internal error stopped the search',
        'missing_env'     => 'A provider key is missing on the server, so the run could not start',
        'start_failed'    => 'The next run could not be started',
        // Self-hosted: an update is going on (Local\Maintenance); no run starts until it is done.
        'maintenance'     => 'Stopped for an update. Resume it once the update is done',
        // Hosted, not ready (Account\HostedReadiness): HostedReadiness::MESSAGE, as a reason.
        'unavailable'     => 'Searches are not available right now. We have been told',
        // Hosted: the AI provider refused ScourJet's key during a pass (Account\AiRefusal).
        'ai_refused'      => 'Searches are not available right now. We have been told',
        // Either edition: the AI provider could not serve a run's reads (an outage, an account it cannot bill), so it found nothing.
        'ai_unavailable'  => 'The AI that reads the pages was not available, so the search stopped',
    ];

    /**
     * Start over's confirm: what is deleted and what the first pass is expected to take ($credits:
     * the pass estimate in credits; null when there is none, and the clause is left out).
     */
    public static function startOverConfirm(int $rows, ?int $credits): string
    {
        return 'Start this search over? ' . self::startOverWarning($rows, $credits);
    }

    /**
     * Stop's confirm, with what Stop does: the rows found so far stay (Stop ends the search as done,
     * SearchLoop::stop; nothing is deleted), and no pass runs again until Find more, or the next
     * scheduled run when the search repeats on a schedule (Stop does not change the schedule).
     *
     * @param array{frequency?: string, time?: string}|null $schedule the search's schedule when it is on
     */
    public static function stopConfirm(int $rows, ?array $schedule): string
    {
        $kept = match (true) {
            $rows <= 0 => 'Nothing has been found yet.',
            $rows === 1 => 'The 1 row found so far is kept.',
            default => 'The ' . number_format($rows) . ' rows found so far are kept.',
        };
        if ($schedule === null) {
            return $kept . " It won't run again until you press Find more.";
        }
        $when = strtolower((string) ($schedule['frequency'] ?? 'weekly')) . ' at ' . (string) ($schedule['time'] ?? '09:00') . ' UTC';
        return $kept . ' It runs again at its next scheduled time (' . $when . '), or when you press Find more.';
    }

    /**
     * What a saved note does, in the words its answer and the feed say (the command center's prompt, the steer box, the
     * plan card's line). The row judge reads every note, so it affects which rows are kept. It reaches the searches only
     * with relation_direction on (ReviewWorkflow::noteToSearches, as the next run starts), and with strategy_approval on
     * too, the search changes it calls for are proposals the person applies first (the card's Apply).
     *
     * $runGoingOn: the run that goes on while the note waits (null: none); $nextRun: the run that uses it, named only then.
     */
    public static function noteSaved(?int $runGoingOn = null, ?int $nextRun = null): string
    {
        $affects = match (true) {
            !\App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Understanding\Assignment::SWITCH) => 'It affects which rows are kept, not where the search looks.',
            StrategyProposals::on() => 'It affects which rows are kept, and the search changes it calls for are proposed for you to apply.',
            default => 'It affects which rows are kept and where the next run looks.',
        };
        return 'Saved as a note. ' . $affects . ($runGoingOn !== null && $nextRun !== null ? ' Run ' . $nextRun . ' uses it from its start.' : '');
    }

    /** What Start over deletes and costs, the same words for its button and for Apply this change. */
    public static function startOverWarning(int $rows, ?int $credits): string
    {
        return 'The ' . number_format($rows) . ($rows === 1 ? ' row' : ' rows')
            . " found, your keep and cut marks, your notes and the run history are deleted. This can't be undone. The search then runs again from its current plan"
            . ($credits !== null ? ': about ' . number_format($credits) . ($credits === 1 ? ' credit' : ' credits') . ' for the first run.' : '.');
    }

    /**
     * The activity line of a search waiting for a slot (Service\PassSlots): over its account's limit
     * on passes running at once ($limit; 0 when unknown), or the server's; in the words Home uses
     * for the slots (SlotNotice). $started: it has run a pass already, so its next one waits.
     */
    public static function queued(string $by, int $limit = 0, bool $started = false): string
    {
        $what = $started ? 'Its next run starts' : 'It starts';
        if ($by === 'account' && $limit > 0) {
            return 'Queued: ' . lcfirst(SlotNotice::busyHead($limit)) . '. ' . $what . ' when ' . ($limit === 1 ? 'it' : 'one') . ' is free.';
        }
        return $by === 'account'
            ? 'Queued: another of your searches is running. ' . $what . ' when it finishes.'
            : 'Queued: ' . lcfirst(SlotNotice::SERVER_BUSY) . '. ' . $what . ' when one is free.';
    }

    /** The planning steps in order, with the words shown for each. */
    public const PLAN_STAGES = ['reading_request', 'choosing_sources', 'drafting_plan', 'starting'];

    private const PLAN_STEPS = [
        'reading_request'  => 'Reading your request',
        'choosing_sources' => 'Choosing where to look',
        'drafting_plan'    => 'Planning the first run',
        'starting'         => 'Starting',
    ];

    /**
     * The planning step a search is on: its words and its place in the line. Not claimed yet,
     * or an unknown stage, reads as the first step.
     *
     * @return array{label:string, n:int, of:int}
     */
    public static function planStep(?string $stage): array
    {
        $i = array_search($stage, self::PLAN_STAGES, true);
        $i = $i === false ? 0 : $i;
        return ['label' => self::PLAN_STEPS[self::PLAN_STAGES[$i]], 'n' => $i + 1, 'of' => count(self::PLAN_STAGES)];
    }

    /** How one pass (a Run) ended, keyed by its halt reason or engine stop reason. */
    private const PASS_ENDS = [
        'complete'             => 'Finished',
        'max_credits'          => 'Hit its credit limit',
        'deadline'             => 'Hit the time limit',
        'target_rows'          => 'Reached the row target',
        'unproductive_sources' => 'Plateau: too many sources found nothing new',
        'credit_cap'           => "Reached this search's monthly credit limit",
        'paused'               => 'Paused by you',
        'cancelled'            => 'Stopped by you',
        'interrupted'          => 'Stopped unexpectedly',
        // Hosted: the AI provider refused ScourJet (Account\AiRefusal), before the pass started or during it.
        'ai_refused'           => 'Stopped: searches are not available right now',
        // Either edition: the AI provider could not serve the run's reads, and it found nothing (Pass\PassFinalizer).
        'ai_unavailable'       => 'Stopped: the AI that reads the pages was not available',
    ];

    /**
     * Plain words for how a pass ended; while it runs, 'Running'. A pass that ran out of time with
     * leads unconfirmed and credits left says so (its summary's outOfTime), never a finished look.
     *
     * @param ?array<string,mixed> $summary the pass's summary
     */
    public static function passEnd(?string $reason, string $runStatus, ?array $summary = null): string
    {
        if (in_array($runStatus, ['running', 'queued'], true)) { return 'Running'; }
        $late = (array) ($summary['outOfTime'] ?? []);
        if ($reason === 'deadline' && (int) ($late['leads'] ?? 0) > 0) {
            return self::runWords(\App\Lib\Harvester\CampaignOrchestrator::outOfTime((int) $late['leads'], (int) ($late['credits_left'] ?? 0)));
        }
        if ($reason !== null && isset(self::PASS_ENDS[$reason])) { return self::PASS_ENDS[$reason]; }
        return $runStatus === 'failed' ? 'Failed' : 'Finished';
    }

    /**
     * The engine's words on screen: it calls each run a "pass"; a person only ever reads "run". The engine's own
     * phrases ("this pass", "the next pass", "another pass", "3 passes") become "this run", "the next run",
     * "another run", "3 runs". Only "pass" after such a word changes, so a place or a query that holds the
     * word ("mountain pass hotels") is left as it is.
     */
    public static function runWords(string $text): string
    {
        return (string) preg_replace_callback('/\b(this|that|the|a|next|another|earlier|each|every|per|first|last|one|latest|\d+)(\s+)(pass)(es)?\b/i',
            static function (array $m): string {
                $run = ($m[4] ?? '') !== '' ? 'runs' : 'run';
                return $m[1] . $m[2] . (ctype_upper($m[3][0]) ? ucfirst($run) : $run);
            }, $text);
    }

    /** An engine notice in plain words (the rate-limit wait gets rephrased; others read fine as they are). */
    public static function notice(string $message): string
    {
        if (preg_match('/^(.+) rate limit: waiting (\d+)s$/', trim($message), $m)) {
            // Hosted names no provider (the operator, 2026-12-06): its page provider's limit is "too many requests at once".
            return $m[1] === 'Ujeebu' && \App\Lib\Account\Edition::isHosted() ? "Paused for {$m[2]}s: too many requests at once"
                : "Paused for {$m[2]}s: {$m[1]} is limiting requests";
        }
        // The notes a run started with are the person's own words: shown as they wrote them.
        return str_starts_with(trim($message), 'Started with your ') ? trim($message) : self::runWords(trim($message));
    }

    /** The limit a search ended on, as "when … hit" words (a stop by the user reads differently). */
    private const LIMIT_HIT = [
        'max_time' => 'the time limit', 'max_credits' => 'the credit limit', 'max_rows' => 'the row limit',
        'max_passes' => 'the run limit',
    ];

    /** A field counts among the weak ones from this share of rows without it. */
    private const WEAK_FIELD_MISSING = 0.10;

    /**
     * What could come next after a search ended, as short plain sentences, always in the same
     * order for the same numbers: sources still adding (or still open), the two least filled
     * fields, sources that couldn't be read, and what Find more would do.
     *
     * @param list<array{host:string, state:string, adding:bool}> $sources Frontier::hostTotals
     * @param array<string, array{filled:int, total:int}> $fields
     * @param array<string, string> $labels field name => the column's label
     * @return list<string>
     */
    public static function summaryNext(?string $stopReason, array $sources, array $fields, array $labels): array
    {
        $plural = static fn(int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
        $open = count(array_filter($sources, static fn($s) => $s['state'] === 'open'));
        $adding = count(array_filter($sources, static fn($s) => $s['state'] === 'open' && !empty($s['adding'])));
        $blocked = count(array_filter($sources, static fn($s) => $s['state'] === 'blocked'));
        $out = [];
        $when = isset(self::LIMIT_HIT[$stopReason ?? '']) ? 'when ' . self::LIMIT_HIT[$stopReason] . ' hit'
            : (in_array($stopReason, ['stopped_by_user', 'finished_by_user'], true) ? 'when you stopped the search' : null);
        if ($adding > 0 && $when !== null) {
            $out[] = $plural($adding, 'source was', 'sources were') . ' still adding entities ' . $when;
        } elseif ($open > 0) {
            $out[] = $plural($open, 'source still has', 'sources still have') . ' pages left to read';
        }
        $weak = [];
        foreach ($fields as $name => $f) {
            $total = (int) $f['total'];
            if ($total <= 0) { continue; }
            $missing = ($total - (int) $f['filled']) / $total;
            if ($missing >= self::WEAK_FIELD_MISSING) { $weak[] = [$missing, (string) $name, (int) $f['filled'], $total]; }
        }
        usort($weak, static fn($a, $b) => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        foreach (array_slice($weak, 0, 2) as [, $name, $filled, $total]) {
            $out[] = $filled === 0 ? 'No row has a value for ' . ($labels[$name] ?? $name) : (100 - self::percentFilled($filled, $total)) . '% of rows have no ' . ($labels[$name] ?? $name);
        }
        if ($blocked > 0) {
            $out[] = $plural($blocked, "source couldn't be read", "sources couldn't be read") . '. See Sources';
        }
        $out[] = $open > 0 ? 'Find more continues from where this search stopped' : 'Find more checks the same sources again for anything new';
        return $out;
    }

    /**
     * The least filled fields of a summary, weakest first: at most $n, only fields some rows
     * lack.
     *
     * @return list<array{name:string, pct:int}> pct = share of rows with the field, 0–99
     */
    public static function weakestFields(?array $summary, int $n = 2): array
    {
        $out = [];
        foreach ((array) ($summary['fields'] ?? []) as $name => $f) {
            $total = (int) ($f['total'] ?? 0);
            $filled = (int) ($f['filled'] ?? 0);
            if ($total <= 0 || $filled >= $total) { continue; }
            $out[] = ['name' => (string) $name, 'pct' => self::percentFilled($filled, $total), 'ratio' => $filled / $total];
        }
        usort($out, static fn($a, $b) => [$a['ratio'], $a['name']] <=> [$b['ratio'], $b['name']]);
        return array_map(static fn($f) => ['name' => $f['name'], 'pct' => $f['pct']], array_slice($out, 0, $n));
    }

    /**
     * The share of rows with a field, as every screen shows it: rounded down, so a field some
     * rows lack never reads 100%. The share without it is 100 minus this, so the two always add
     * up to 100.
     */
    public static function percentFilled(int $filled, int $total): int
    {
        return $total <= 0 ? 0 : (int) floor(max(0, min($filled, $total)) * 100 / $total);
    }

    /** Search names are shown at most this long (a name is often the start of a long request). */
    public const NAME_MAX = 60;

    /**
     * $text shortened to at most $max characters on a word boundary, with "…" when anything was
     * cut, and without a dangling comma or colon before it.
     */
    public static function shorten(string $text, int $max = self::NAME_MAX): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= $max) {
            return rtrim($text, " ,;:") ?: $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space >= (int) ($max / 2)) {
            $cut = mb_substr($cut, 0, $space);
        }
        return rtrim($cut, " ,;:.-") . '…';
    }

    /**
     * A search's name for lists and labels, and the full text for its title attribute. Older
     * names were the request cut at 60 characters mid-word; when the name is just the start of
     * the request, the short form comes from the request instead.
     *
     * @return array{short:string, full:string}
     */
    public static function searchName(string $name, string $objective = '', int $max = self::NAME_MAX): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $objective = trim((string) preg_replace('/\s+/u', ' ', $objective));
        $full = $name;
        $base = rtrim($name, '…');
        if ($objective !== '' && mb_strlen($objective) > mb_strlen($base) && $base !== ''
            && mb_strtolower(mb_substr($objective, 0, mb_strlen($base))) === mb_strtolower($base)) {
            $full = $objective;
        } elseif (mb_strlen($name) === self::NAME_MAX && !str_ends_with($name, '…')) {
            // Named from a request that was cut at 60 characters (and since reworded by the
            // planner): drop the cut-off word, and give the request as planned in the title.
            $space = mb_strrpos($name, ' ');
            $short = rtrim($space !== false && $space >= self::NAME_MAX / 2 ? mb_substr($name, 0, $space) : $name, " ,;:.-") . '…';
            return ['short' => mb_strlen($short) <= $max ? $short : self::shorten($short, $max), 'full' => $objective !== '' ? $objective : $name];
        }
        return ['short' => self::shorten($full !== '' ? $full : 'Untitled search', $max), 'full' => $full];
    }

    /** The pill word for a SearchState status. Unknown statuses read as Stopped. */
    public static function pill(string $status): string
    {
        return self::PILLS[$status] ?? self::PILLS['stopped'];
    }

    /**
     * CSS modifier for the `.st` pill: plan | run | need | done | paused | stopped, or err for a
     * search that ended on an error. Unknown statuses read as stopped, as their word does.
     */
    public static function pillClass(string $status, bool $failed = false): string
    {
        if ($failed && !in_array($status, ['planning', 'running', 'waiting'], true)) {
            return 'err';
        }
        return self::PILL_CLASSES[$status] ?? 'stopped';
    }

    /**
     * Plain-language words for a search's error, with what it names ($detail: the host a
     * worker ran out of memory reading); '' when there is none.
     */
    public static function errorCause(?string $error, ?string $detail = null): string
    {
        if ($error === WorkerFailure::OUT_OF_MEMORY) {
            return $detail !== null && $detail !== '' ? 'Ran out of memory reading ' . $detail : 'Ran out of memory reading a page';
        }
        if ($error === WorkerFailure::WORKER_ERROR && $detail !== null && $detail !== '') {
            return self::stopReason($error) . ' while it was reading ' . $detail;
        }
        return self::stopReason($error);
    }

    /**
     * An error event in plain words for Activity: "discover failed for shop.example: Ujeebu /markdown
     * returned HTTP 400: {...}" reads "Could not read shop.example. The search went on without it." The
     * raw line stays in the Log (its keys and, hosted, its server details hidden) and the run's events.
     */
    public static function eventError(string $message): string
    {
        if (preg_match('/\bfailed for ([A-Za-z0-9.-]+\.[A-Za-z]{2,})/', $message, $m)) {
            return 'Could not read ' . $m[1] . '. The search went on without it.';
        }
        return 'A page could not be read. The search went on without it.';
    }

    /**
     * An export's file name: the search's name in plain ASCII words joined by hyphens (at most 60
     * characters), so a download folder reads "tech-conferences-in-europe-in-2027.csv"; the search id
     * when the name gives nothing usable. Header-safe either way.
     */
    public static function exportFileName(?object $ds, string $id): string
    {
        $name = $ds !== null ? self::searchName((string) $ds->name, (string) $ds->objective)['full'] : '';
        $ascii = function_exists('iconv') ? (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) : $name;
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
        if (strlen($slug) > 60) { $slug = rtrim(substr($slug, 0, (int) (strrpos(substr($slug, 0, 61), '-') ?: 60)), '-'); }
        return $slug !== '' ? $slug : (string) preg_replace('/[^A-Za-z0-9_-]/', '', $id);
    }

    /**
     * Plain-language reason a search ended; '' when there is none. Hosted, the credit limit counts the AI too
     * (Spend\LimitCredits), and its stop says so.
     */
    public static function stopReason(?string $reason): string
    {
        if ($reason === 'max_credits' && \App\Lib\Account\Edition::isHosted()) { return self::STOP_REASONS['max_credits'] . ', AI included'; }
        return $reason === null || $reason === '' ? '' : (self::STOP_REASONS[$reason] ?? '');
    }
}
