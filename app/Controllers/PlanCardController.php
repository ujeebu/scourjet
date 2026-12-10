<?php

namespace App\Controllers;

use App\Lib\Harvester\Domain\{Dataset, SearchState, TimeLimit};
use App\Lib\Harvester\Service\{PlanCard, PlanEdits, RunService, RunServiceProvider, Workbook};
use Taphra\Exceptions\NotFoundException;

/**
 * The plan card (spec 6.1): Details, Plan. What a search waiting for its OK will do, line by line, each line changed in
 * place before the first run, through the edit paths Setup uses (RunService: editUnderstanding, editPlan, editPlanTerms,
 * the columns and the search's place and row cap on the dataset, the steering); after each change the review's
 * estimate is made again (repriceReview) and the card comes back with the lines it changed highlighted and, out of
 * band, the plan-ready line above the grid. Outside the review it shows the plan as it stands, read only.
 *
 *   GET  /datasets/{id}/plan-card          the card (HTMX: the Plan tab's pane; else the workbook on that tab)
 *   POST /datasets/{id}/plan-card/{part}   part: row | columns | where | rows | sites | searches | keep | change | assumed | time
 *
 * A change the card cannot make (the plan was replaced meanwhile, a name taken, nothing typed) comes back as a
 * message on the card, nothing saved. The run's time limit (time) also changes between runs, on the card outside the
 * review too, never while a pass runs or the search plans; like the other lines but change and assumed it plans nothing.
 */
class PlanCardController extends AppController
{
    use DatasetViews, InFlightGuard;

    /** Dataset ids are short hex/slug strings; anything else is a 404, never a file path. */
    private const ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    private const PARTS = ['row', 'columns', 'where', 'rows', 'sites', 'searches', 'keep', 'change', 'assumed', 'time', 'credits'];

    /** The longest row cap the card takes (Setup's own field has no higher one). */
    private const MAX_ROWS = 100000;
    /** The highest credit limit the card's "Raise it" sets. */
    private const MAX_CREDITS = 10000000;

    public function show(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id) . '#details=plan');
        }
        http_response_code(200);
        return self::inline($svc, $id);
    }

    /**
     * The plan card as it stands, for the command center's feed (rendered with the page) and for GET plan-card: planned
     * again from the prompt, the lines the new plan changed are marked against the card as it was, and it says whether any
     * did. With change_cards on, the changes applied for the next run on this plan (AppliedChange, since()) are listed as
     * "Changed since the last plan", their lines marked. $oob: put back out of band (hx-swap-oob, a change card's Apply).
     */
    public static function inline(RunService $svc, string $id, bool $oob = false): string
    {
        $card = self::build($svc, $id);
        $ds = $svc->getDataset($id);
        $before = (array) ($ds->stats['plan_card_before'] ?? []);
        // Only before the run (the prompt plans again only then, its first looks aside): a later review never says it, nor one whose re-plan failed.
        $replanned = $card['review'] && isset($before['lines'], $before['plan']) && $before['plan'] !== $card['planId']
            && \App\Lib\Harvester\Service\FirstLook::onlyLooks($svc->runs($id)) && ($card['wb']['replanFailed'] ?? null) === null;
        $changed = $replanned ? PlanCard::changed((array) $before['lines'], $card['lines']) : [];
        $said = $replanned ? ($changed !== [] ? 'Planned again with your change.' : 'Planned again, and nothing on the plan changed.') : '';
        // The changes applied for the next run (a change typed after a run, SteerAsk and PlanChange; change_cards' proposals too).
        $since = self::since($ds, $card);
        // The answer to the question the content check refused (DatasetController::searchAction): why, and the words kept.
        $refused = \App\Lib\Harvester\Policy\PolicyFlash::app()->read(\App\Lib\Harvester\Policy\PolicyFlash::forPlanCard($id), $ds->workspaceId);
        return self::view('_plan_card', ['card' => $card, 'datasetId' => $id, 'changed' => array_values(array_unique([...$changed, ...array_column($since, 'key')])),
            'oob' => $oob, 'said' => $said, 'since' => $since, 'answerRefused' => is_array($refused) ? $refused : null, 'error' => '', 'open' => '']);
    }

    /**
     * The changes applied for the run this card is for (stats.plan_change_applied), as the card's lines (ProposalCard::line, key
     * the plan card's line it changed), when the card shows the plan they made (to_plan) and its run is the next one (preflight
     * C20: a later Find more on the same plan lists none), else [].
     * @param array<string, mixed> $card @return list<array<string, mixed>>
     */
    private static function since(Dataset $ds, array $card): array
    {
        $a = $ds->stats[\App\Lib\Harvester\Service\AppliedChange::KEY] ?? null;
        if (!is_array($a) || ($card['planId'] ?? null) === null || ($a['to_plan'] ?? null) !== $card['planId']
            || (int) ($a['run'] ?? 0) !== (int) ($card['wb']['nextRun'] ?? 0)) { return []; }
        $lines = [];
        foreach ((array) ($a['changes'] ?? []) as $c) {
            if (is_array($c) && (string) ($c['what'] ?? '') !== '') { $lines[] = \App\Lib\Harvester\Service\ProposalCard::line($c, (string) ($c['key'] ?? '')); }
        }
        return $lines;
    }

    public function save(string $id, string $part): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        if (!in_array($part, self::PARTS, true)) {
            throw new NotFoundException('Unknown part of the plan');
        }
        // One change at a time (InFlightGuard): never while the search plans or another change is on its way.
        return $this->oneChange($svc, $id, fn(): string => $this->saveNow($svc, $id, $part));
    }

    /** save, once it may go on. */
    private function saveNow(RunService $svc, string $id, string $part): string
    {
        $before = self::build($svc, $id);
        // The time limit between runs too (PlanCard::time); every other line before the first run, or the next run's review.
        $editable = $part === 'time' ? $before['time']['editable'] : ($before['review'] || $before['question'] !== null);
        $error = '';
        $said = '';
        $refusal = null;   // the content check refused the text (or could not check it, or its AI could not be paid for)
        if (!$editable) {
            $error = $part === 'time' ? 'The time limit changes here between runs. Use Advanced setup to change it now.'
                : 'The plan changes here before the first run. Use Advanced setup to change it now.';
        } else {
            try {
                [$error, $said] = $this->apply($svc, $id, $part, $before);
            } catch (\App\Lib\Harvester\Policy\ContentRefused | \App\Lib\Harvester\Policy\PolicyUnavailable | \App\Lib\Harvester\Service\AiActionRefused $e) {
                // Before the RuntimeException below (a refusal is one): nothing saved, why said on the card, the words kept.
                $refusal = $e;
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            } catch (\RuntimeException $e) {
                error_log('SJ plan card ' . $part . ' for ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
                $error = 'The plan changed while you were editing. This is the current one; make your change again.';
            }
        }
        $failed = $error !== '' || $refusal !== null;
        if (!$failed && !in_array($part, ['change', 'assumed'], true)) {
            try { $svc->repriceReview($id); } catch (\Throwable $e) { error_log('SJ plan card estimate for ' . $id . ': ' . $e->getMessage()); }
        }
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id) . ($refusal !== null ? '?err=' . rawurlencode(self::refusalCode($refusal)) : '') . '#details=plan');
        }
        http_response_code(200);
        $after = self::build($svc, $id);
        $changed = !$failed ? PlanCard::changed($before['lines'], $after['lines']) : [];
        return $this->card($svc, $id, ['changed' => $changed, 'error' => $error, 'said' => $said, 'open' => $failed ? $part : '',
            'errorHtml' => $refusal !== null ? \App\Lib\Harvester\Policy\RefusalCopy::htmlOf($refusal, 'msg err') : '',
            // The words typed come back after a refusal; the time limit's number too when it was refused (out of range, not a number).
            'typed' => $refusal !== null || ($failed && $part === 'time') ? self::typed($part) : []], $after);
    }

    /** A refusal as the workbook's ?err= code (DatasetController::datasetError says it). */
    private static function refusalCode(\Throwable $e): string
    {
        return match (true) {
            $e instanceof \App\Lib\Harvester\Policy\ContentRefused => $e->tooLong() ? 'too_long_' . $e->limit : ($e->category() !== '' ? 'refused_' . $e->category() : 'refused'),
            $e instanceof \App\Lib\Harvester\Service\AiActionRefused => $e->code(),
            default => 'policy_unavailable',
        };
    }

    /** What was typed in $part's form, shown again in it after a refusal. @return array<string, string> */
    private static function typed(string $part): array
    {
        $keys = ['row' => ['kind', 'criteria'], 'columns' => ['name'], 'where' => ['where'], 'sites' => ['text'], 'searches' => ['text'], 'change' => ['text'],
            'assumed' => ['id', 'other'], 'time' => ['time', 'unit'], 'credits' => ['credits']][$part] ?? [];
        $out = [];
        foreach ($keys as $k) { $out[$k] = mb_substr(is_scalar($_POST[$k] ?? null) ? (string) $_POST[$k] : '', 0, \App\Lib\Harvester\Understanding\Assignment::MAX_CRITERIA); }
        return $out;
    }

    /**
     * One change, through the path Setup takes for it. @return array{0:string, 1:string} [an error to show, what was done]
     * @throws \InvalidArgumentException a change the plan refuses (its message is shown)
     * @throws \RuntimeException the plan was replaced meanwhile
     */
    private function apply(RunService $svc, string $id, string $part, array $card): array
    {
        $ds = $svc->getDataset($id);
        $planId = (string) ($card['planId'] ?? '');
        $text = static fn(string $k, int $max = 200): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($_POST[$k] ?? null) ? (string) $_POST[$k] : '')), 0, $max);
        $op = $text('op', 20);

        switch ($part) {
            case 'row':
                $kind = $text('kind', 80);
                $criteria = $text('criteria', \App\Lib\Harvester\Understanding\Assignment::MAX_CRITERIA);
                if ($kind === '') { return ['Say what one row is.', '']; }
                if ($card['row']['reading']) {
                    $svc->editUnderstanding($planId, $kind, $criteria);
                } else {
                    $plan = $this->plan($svc, $planId);
                    // The search first: the person's words are checked there (PersonEdits), so a refusal changes neither.
                    $svc->patchDataset($id, static fn(Dataset $d): array => ['sources' => array_replace($d->sources, ['entity_type' => $kind])]);
                    $svc->editPlan($planId, array_replace($plan->body, ['entity_type' => $kind]));
                }
                return ['', 'Saved what one row is.'];

            case 'columns':
                return $this->columns($svc, $ds, $op, $text('name', 60));

            case 'where':
                $where = $text('where', 120);
                $svc->patchDataset($id, static fn(Dataset $d): array => ['sources' => PlanEdits::where($d->sources, $where)]);
                return ['', $where === '' ? 'It searches anywhere now.' : 'Saved where it searches.'];

            case 'rows':
                // No limit (SearchState::NO_ROW_LIMIT): the figure saved stays under it, for when a limit is set again.
                $lift = \App\Lib\Harvester\Domain\SearchState::NO_ROW_LIMIT;
                if ((string) ($_POST['no_limit'] ?? '') === '1') {
                    $svc->patchDataset($id, static fn(Dataset $d): array => ['budget' => array_replace($d->budget, [$lift => true])]);
                    $svc->searchLoop()?->adoptLimits($id, ['max_rows']);
                    return ['', 'Saved: no row limit.'];
                }
                $rows = (int) $text('rows', 10);
                if ($rows < 1 || $rows > self::MAX_ROWS) { return ['Give a number of rows from 1 to ' . number_format(self::MAX_ROWS) . ', or pick No limit.', '']; }
                $svc->patchDataset($id, static fn(Dataset $d): array => ['budget' => array_replace(array_diff_key($d->budget, [$lift => true]), ['max_rows' => $rows])]);
                $svc->searchLoop()?->adoptLimits($id, ['max_rows']);
                return ['', 'Saved how many rows.'];

            case 'time':
                return $this->time($svc, $id);

            case 'credits':
                // The credit limit line (a figure, or No limit: SearchState::NO_CREDIT_LIMIT, the figure kept under it), and the
                // limit finishing takes raised at one click (Workbook::creditStop): the credit limit and the "ask me past" limit
                // with it when it was lower, so the runs finishing takes go on without asking again before it.
                $lift = \App\Lib\Harvester\Domain\SearchState::NO_CREDIT_LIMIT;
                if ((string) ($_POST['no_limit'] ?? '') === '1') {
                    $svc->patchDataset($id, static fn(Dataset $d): array => ['budget' => array_replace($d->budget, [$lift => true])]);
                    $svc->searchLoop()?->adoptLimits($id, ['max_credits', 'ask_credits']);
                    return ['', 'Saved: no credit limit. It still stops at your plan\'s credits.'];
                }
                $credits = (int) preg_replace('/[^\d]/', '', mb_substr(is_scalar($_POST['credits'] ?? null) ? (string) $_POST['credits'] : '', 0, 16));
                if ($credits < 1 || $credits > self::MAX_CREDITS) { return ['Give a credit limit from 1 to ' . number_format(self::MAX_CREDITS) . ', or pick No limit.', '']; }
                $was = (int) ($svc->getDataset($id)->budget['ask_credits'] ?? 0);
                $svc->patchDataset($id, static fn(Dataset $d): array => ['budget' => array_replace(array_diff_key($d->budget, [$lift => true]),
                    ['max_credits' => $credits, 'ask_credits' => $credits])]);
                $svc->searchLoop()?->adoptLimits($id, ['max_credits', 'ask_credits']);
                return ['', ($credits > $was ? 'Raised the credit limit to ' : 'Saved the credit limit: ') . number_format($credits) . ' credits.'];

            case 'searches':
                $plan = $this->plan($svc, $planId);
                $queries = array_values(array_map('strval', (array) ($plan->body['queries'] ?? [])));
                $seeds = array_values(array_map('strval', (array) ($plan->body['seeds'] ?? [])));
                if ($op === 'add') {
                    $q = $text('text', 200);
                    if ($q === '') { return ['Type the search to add.', '']; }
                    if (in_array($q, $queries, true)) { return ['That search is in the plan already.', '']; }
                    $queries = PlanEdits::searches($queries, [], [$q]);
                } else {
                    $q = is_scalar($_POST['value'] ?? null) ? (string) $_POST['value'] : '';
                    $queries = PlanEdits::searches($queries, [$q], []);
                    if ($queries === [] && $seeds === [] && (array) ($plan->body['inputs'] ?? []) === []) { return ['The plan needs at least one search or site.', '']; }
                }
                $svc->editPlanTerms($planId, $queries, $seeds);
                return ['', $op === 'add' ? 'Search added.' : 'Search removed.'];

            case 'sites':
                return $this->sites($svc, $ds, $planId, $op, $card);

            case 'keep':
                return $this->keep($svc, $ds, $text('kind', 20), is_scalar($_POST['value'] ?? null) ? (string) $_POST['value'] : '');

            case 'assumed':
                // One of the reading's choices (the Assumed line): an option, or the person's own words, which win. It plans again.
                $choiceId = $text('id', 40);
                $choice = $text('other') !== '' ? $text('other') : $text('choice');
                if ($choice === '') { return ['Pick one of the options, or write what should count.', '']; }
                if (!array_filter([...(array) ($card['assumed'] ?? []), ...(array) ($card['chosen'] ?? [])], static fn(array $c): bool => $c['id'] === $choiceId)) {
                    return ['That choice is not on the plan any more. This is the current one.', ''];
                }
                $svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['plan_card_before' => ['lines' => $card['lines'], 'plan' => $card['planId']]])]);
                if (!$svc->changeAssumption($id, $choiceId, $choice)) {
                    return ['It changes here before the first run. Once it has run, write the change below.', ''];
                }
                return ['', 'Planning again with your choice. The card shows the new plan when it is ready.'];

            case 'change':
                $change = $text('text', 300);
                if ($change === '') { return ['Write what to change first.', '']; }
                if ($card['question'] !== null) { return [count((array) ($card['questions'] ?? [])) > 1 ? 'Answer the questions above first.' : 'Answer the question above first.', '']; }
                // The card as it is now, so the plan made with the change can show what it changed.
                $svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['plan_card_before' => ['lines' => $card['lines'], 'plan' => $card['planId']]])]);
                if (!$svc->replanWith($id, $change)) {
                    // Once the search has run its request is fixed: the change is a steering note for the next run.
                    return $this->note($svc, $id, $change);
                }
                return ['', 'Planning again with your change. The card shows the new plan when it is ready.'];
        }
        return ['', ''];
    }

    /**
     * The run's time limit (TimeLimit): a preset's seconds, or a whole number and its unit (min or h), from a minute to 72 hours.
     * Saved on the search, marked as set; a run waiting on this card, or paused or stopped between its passes, takes it now
     * (adoptLimits), else the next run does. The card's limit is the person's say on time: an "ask me past" time below it
     * (Setup, 60 minutes by default) would stop the run to ask before its limit, so it rises to it. @return array{0:string, 1:string}
     */
    private function time(RunService $svc, string $id): array
    {
        $seconds = array_key_exists('seconds', $_POST)
            ? (is_scalar($_POST['seconds']) && preg_match('/^\d{1,6}$/', (string) $_POST['seconds']) ? (int) $_POST['seconds'] : null)
            : TimeLimit::fromForm($_POST['time'] ?? null, $_POST['unit'] ?? null);
        if ($seconds === null || $seconds < TimeLimit::MIN_SECONDS || $seconds > TimeLimit::MAX_SECONDS) { return [TimeLimit::what(), '']; }
        $raised = false;
        $svc->patchDataset($id, static function (Dataset $d) use ($seconds, &$raised): array {
            $b = TimeLimit::onBudget($d->budget, $seconds);
            $ask = (int) ($b['ask_seconds'] ?? 0) > 0 ? (int) $b['ask_seconds'] : (int) SearchState::defaultLimits()['ask_seconds'];
            $raised = $ask < $seconds;
            if ($raised) { $b['ask_seconds'] = $seconds; }
            return ['budget' => $b];
        });
        $svc->searchLoop()?->adoptLimits($id, $raised ? ['max_seconds', 'ask_seconds'] : ['max_seconds']);
        return ['', 'Saved the time limit.'];
    }

    /** Remove, add or move a column (the columns edit Setup makes, on the dataset). @return array{0:string, 1:string} */
    private function columns(RunService $svc, Dataset $ds, string $op, string $name): array
    {
        $schema = array_values($ds->schema);
        $at = PlanEdits::columnAt($schema, $name);
        if ($op === 'add') {
            if ($name === '') { return ['Give the column a name.', '']; }
            if ($at !== null) { return ['There is already a column with that name.', '']; }
            $schema = PlanEdits::withColumn($schema, $name);
            $said = 'Column added.';
        } elseif ($at === null) {
            return ['That column is not in the plan any more.', ''];
        } elseif ($op === 'remove') {
            if (count($schema) === 1) { return ['A search needs at least one column.', '']; }
            array_splice($schema, $at, 1);
            $said = 'Column removed.';
        } elseif ($op === 'left' || $op === 'right') {
            $to = $op === 'left' ? $at - 1 : $at + 1;
            if ($to < 0 || $to >= count($schema)) { return ['', '']; }
            [$schema[$at], $schema[$to]] = [$schema[$to], $schema[$at]];
            $said = 'Column moved.';
        } else {
            return ['', ''];
        }
        // The duplicate key keeps only columns that are still there.
        $svc->updateDataset($ds->id, ['schema' => $schema, 'dedupKey' => PlanEdits::dedupKeyFor($ds->dedupKey, $schema)]);
        return ['', $said];
    }

    /** Remove a source the plan reads, or add a site (a seed) or a search. @return array{0:string, 1:string} */
    private function sites(RunService $svc, Dataset $ds, string $planId, string $op, array $card): array
    {
        $plan = $this->plan($svc, $planId);
        $body = $plan->body;
        $queries = array_values(array_map('strval', (array) ($body['queries'] ?? [])));
        $seeds = array_values(array_map('strval', (array) ($body['seeds'] ?? [])));
        if ($op === 'add') {
            $t = mb_substr(trim(is_scalar($_POST['text'] ?? null) ? (string) $_POST['text'] : ''), 0, 300);
            if ($t === '') { return ['Type a site, or the kind of site to look in.', '']; }
            // A web address is a site to read; anything else is looked for on the web.
            if (preg_match('#^(https?://)?([a-z0-9-]+\.)+[a-z]{2,}(/\S*)?$#i', $t)) {
                $url = preg_match('#^https?://#i', $t) ? $t : 'https://' . $t;
                if (in_array($url, $seeds, true)) { return ['That site is in the plan already.', '']; }
                $seeds[] = $url;
                $svc->editPlanTerms($planId, $queries, $seeds);
                return ['', 'Site added.'];
            }
            $queries[] = $t;
            $svc->editPlanTerms($planId, $queries, $seeds);
            return ['', 'Added as a search.'];
        }
        $kind = is_scalar($_POST['kind'] ?? null) ? (string) $_POST['kind'] : '';
        $value = is_scalar($_POST['value'] ?? null) ? (string) $_POST['value'] : '';
        switch ($kind) {
            case 'seed':
                $seeds = array_values(array_filter($seeds, static fn(string $s): bool => $s !== $value));
                break;
            case 'site_query':
                $queries = array_values(array_filter($queries, static fn(string $q): bool => !preg_match('/(?<!\S)site:(www\.)?' . preg_quote($value, '/') . '(\/\S*)?(?!\S)/i', $q)));
                break;
            case 'input':
            case 'site_search':
            case 'input_type':
                // One source line's input (PlanSources::inputKey), or every site search of a site, or every search of a type.
                $keeps = static fn($in): bool => !is_array($in) || match ($kind) {
                    'input' => \App\Lib\Harvester\Service\PlanSources::inputKey($in) !== $value,
                    'site_search' => strtolower((string) ($in['site'] ?? '')) !== $value,
                    default => strtolower((string) ($in['params']['search_type'] ?? '')) !== $value,
                };
                $inputs = array_values(array_filter((array) ($body['inputs'] ?? []), $keeps));
                if (count($inputs) === count((array) ($body['inputs'] ?? []))) { return ['That source is not in the plan any more.', '']; }
                if ($inputs === [] && $queries === [] && $seeds === []) { return ['The plan needs at least one search or site.', '']; }
                $svc->editPlan($planId, array_replace($body, ['inputs' => $inputs]));
                return ['', 'Removed from the plan.'];
            case 'crawl':
                // A crawl the plan asks for (the parked planner_crawl), by its start page.
                $crawls = array_values(array_filter((array) ($body['crawls'] ?? []), static fn($c): bool => !is_array($c) || (string) ($c['url'] ?? '') !== $value));
                if (count($crawls) === count((array) ($body['crawls'] ?? []))) { return ['That source is not in the plan any more.', '']; }
                $body['crawls'] = $crawls;
                if ($crawls === []) { unset($body['crawls']); }
                $svc->editPlan($planId, $body);
                return ['', 'Removed from the plan.'];
            case 'data_api':
                // A data API action the plan asks for (the parked data_apis), by its key (DataApiTool::actionKey: its API and filters).
                $apis = array_values(array_filter((array) ($body['data_apis'] ?? []), static fn($a): bool => !is_array($a)
                    || \App\Lib\Engine\DataApi\DataApiTool::actionKey((string) ($a['api'] ?? ''), (array) ($a['filters'] ?? [])) !== $value));
                if (count($apis) === count((array) ($body['data_apis'] ?? []))) { return ['That source is not in the plan any more.', '']; }
                $body['data_apis'] = $apis;
                if ($apis === []) { unset($body['data_apis']); }
                $svc->editPlan($planId, $body);
                return ['', 'Removed from the plan.'];
            case 'step':
                $key = array_key_exists('steps', $body) ? 'steps' : 'sources';
                $steps = array_values(array_filter((array) ($body[$key] ?? []), static fn($s): bool => !is_array($s)
                    || ((string) ($s['tool'] ?? '')) . '|' . ((string) ($s['params']['url'] ?? $s['params']['site'] ?? '')) !== $value));
                $svc->editPlan($planId, array_replace($body, [$key => $steps]));
                return ['', 'Removed from the plan.'];
            case 'skipped':
                // A site the plan skips is read again.
                $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['sources' => array_replace($d->sources, ['exclude_hosts' =>
                    array_values(array_filter((array) ($d->sources['exclude_hosts'] ?? []), static fn($h): bool => strtolower(trim((string) $h)) !== $value))])]);
                return ['', 'It is no longer skipped.'];
            default:
                return ['', ''];
        }
        if ($queries === [] && $seeds === [] && (array) ($body['inputs'] ?? []) === []) { return ['The plan needs at least one search or site.', '']; }
        $svc->editPlanTerms($planId, $queries, $seeds);
        return ['', 'Removed from the plan.'];
    }

    /** Remove a rule rows are kept by. @return array{0:string, 1:string} */
    private function keep(RunService $svc, Dataset $ds, string $kind, string $value): array
    {
        switch ($kind) {
            case 'where':
                $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['sources' => PlanEdits::where($d->sources, '')]);
                return ['', 'It searches anywhere now.'];
            case 'required':
                $schema = array_map(static fn(array $f): array => (string) ($f['name'] ?? '') === $value ? ['required' => false] + $f : $f, array_values($ds->schema));
                $svc->updateDataset($ds->id, ['schema' => $schema]);
                return ['', 'Rows without it are kept now.'];
            case 'exclude':
                $profile = $svc->steeringProfile($ds->id);
                if ($profile === null) { return ['', '']; }
                $rules = array_values($profile->excludeRules);
                if (!isset($rules[(int) $value])) { return ['That rule is not in the plan any more.', '']; }
                array_splice($rules, (int) $value, 1);
                $svc->saveSteering($ds->id, new \App\Lib\Harvester\Steering\SteeringProfile($profile->guidance, $rules, $profile->positives, $profile->negatives, $profile->reextractRules));
                return ['', 'Rule removed.'];
        }
        return ['', ''];
    }

    /** After the first run the prompt line is a steering note for the next run (the steer box's path). @return array{0:string, 1:string} */
    private function note(RunService $svc, string $id, string $change): array
    {
        try {
            $profile = $svc->steerProfile($id, $change);
        } catch (\App\Lib\Harvester\Service\AiActionRefused | \App\Lib\Harvester\Policy\ContentRefused | \App\Lib\Harvester\Policy\PolicyUnavailable $e) {
            throw $e;   // said on the card with its links (save)
        } catch (\Throwable $e) {
            error_log('SJ plan card note for ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
            return ["Couldn't read that change. Try again.", ''];
        }
        $svc->saveSteering($id, $profile, $change);
        return ['', \App\Lib\Harvester\Service\SearchCopy::noteSaved()];
    }

    private function plan(RunService $svc, string $planId): \App\Lib\Harvester\Domain\PlanVersion
    {
        return ($planId !== '' ? $svc->planVersion($planId) : null) ?? throw new \RuntimeException('no plan to change');
    }

    /** The card's view model, from fresh state. */
    private static function build(RunService $svc, string $id): array
    {
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        try { $plan = $svc->getPlan($id); } catch (\RuntimeException) { $plan = null; }
        $ds = $svc->getDataset($id);
        return PlanCard::build($ds, $plan, $wb, $svc->steeringProfile($id)) + ['wb' => $wb];
    }

    private function card(RunService $svc, string $id, array $extra = [], ?array $card = null): string
    {
        $card ??= self::build($svc, $id);
        $out = self::view('_plan_card', ['card' => $card, 'datasetId' => $id] + $extra + ['changed' => [], 'error' => '', 'said' => '', 'open' => '']);
        // The plan-ready line above the grid says the new estimate too (an answer to a change).
        if (($extra['oob'] ?? true) && $extra !== []) {
            $out .= self::view('_state', ['wb' => $card['wb'], 'region' => 'ready', 'forceOob' => true]);
        }
        return $out;
    }

    /** 404 unless $id is well-formed and names an existing dataset. */
    private function requireDataset(RunService $svc, string $id): void
    {
        if (!preg_match(self::ID_PATTERN, $id)) { throw new NotFoundException('Dataset not found'); }
        try { $svc->getDataset($id); } catch (\RuntimeException $e) { throw new NotFoundException('Dataset not found'); }
    }
}
