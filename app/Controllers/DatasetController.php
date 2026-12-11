<?php

namespace App\Controllers;

use App\Lib\Harvester\Service\ApplyChange;
use App\Lib\Harvester\Service\InFlight;
use App\Lib\Harvester\Service\RunServiceProvider;
use App\Lib\Harvester\Service\SearchStream;
use App\Lib\Harvester\Service\Workbook;
use Taphra\Exceptions\NotFoundException;

/**
 * Dataset controller: the workbook page (/datasets/{id}), its search stream and actions, the
 * Details sheet (/datasets/{id}/details/{tab}) and the Setup posts behind it (settings,
 * schema, plan edit, delete), plus the older plan draft/approve and export actions.
 *
 * Singular name (DatasetController) distinguishes it from the JSON REST
 * controller (DatasetsController) which handles /v1/datasets/* endpoints.
 */
class DatasetController extends AppController
{
    use DatasetViews, MarkUser, InFlightGuard;

    /** Dataset and run ids are short hex/slug strings; anything else is a 404, never a file path. */
    public const ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    // ── Read actions ──────────────────────────────────────────────────────────

    /**
     * GET /datasets/{id}: the workbook. Rows (every one, cut ones too: the row views only show or hide them, wb-filters.js),
     * state, any pending decision and the stream cursors all come from the server, so a reload mid-search restores
     * everything. ?sheet=cut (an older link) opens on the Cut view.
     */
    public function show(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        try { $svc->reapStaleRuns($id); } catch (\RuntimeException $e) {}   // never show Running for a dead worker

        $snap  = (new Workbook($svc))->snapshot($id);
        $ds    = $snap['dataset'];
        $wb    = $snap['state'];
        $view  = ($_GET['sheet'] ?? '') === 'cut' ? 'cut' : 'found';

        // ?pass={runId} (from the Runs tab): only the rows that pass added. Unknown ids show all.
        $pass = $this->passOf($svc, $id, (string) ($_GET['pass'] ?? ''));
        $sheetRows = $pass !== null ? Workbook::arrivalOrder($svc->rows($id, ['cycle' => $pass->cycle, 'includeCut' => true])) : $snap['rows'];
        $grid = array_values(array_map(static fn($r) => Workbook::gridRow($r, $snap['columns'], $snap['hidden'], $snap['showSources']), $sheetRows));
        $lastEvent = $snap['events'] === [] ? null : end($snap['events']);
        $settings = (new \App\Lib\Settings\SettingsStore())->get($ds->workspaceId);   // the person's: the panel and the column widths

        // The decision this page shows (the plan card, the go-ahead strip, out of credits) is on
        // screen: its notification is read before the bell is drawn (handled only once it is made).
        try {
            $search = (array) $ds->search;
            \App\Lib\Notify\DecisionNotices::onScreen(new \App\Lib\Notify\NotificationStore(), $ds->workspaceId, $id, static fn(): array => $search);
        } catch (\Throwable $e) {
            error_log('SJ marking a decision on screen read failed for ' . $id . ': ' . $e->getMessage());
        }

        $this->viewTitle = \App\Lib\Harvester\Service\SearchCopy::searchName($ds->name, $ds->objective)['short'] . ' · ScourJet';
        return $this->page('workbook', [
            'panelBeside' => true,   // the layout: the view's own main, the command center an aside beside it (spec 2.6)
            'assistHint'  => \App\Lib\Harvester\Assist\AssistHint::of($svc, $ds->workspaceId),
            // The command center (spec 6.4): its feed and, before the first run, the plan card in it, with the page.
            'feedItems'   => \App\Lib\Harvester\Service\CommandFeed::items($svc, $ds, $wb),
            // A closure, not a string: the view layer escapes string variables, and this is the card's own HTML.
            'planHtml'    => static fn(): string => self::feedPlan($svc, $id, $wb),
            'assistant'   => \App\Lib\Harvester\Service\AssistantProvider::get() !== null,
            'ds'          => $ds,
            'wb'          => $wb,
            'columns'     => array_values(array_diff($snap['columns'], $snap['hidden'])),
            'hidden'      => $snap['hidden'],
            'hasRuns'     => $snap['rows'] !== [] || $svc->runs($id) !== [],
            'grid'        => $grid,
            'rowView'     => $view,
            'reviewLine'  => $this->reviewerLine($svc, $id),
            'rowsAfter'   => Workbook::cursorCount($snap),
            'revAfter'    => $snap['rev'],
            'showSources' => $snap['showSources'],
            'eventsAfter' => $lastEvent !== null ? (int) $lastEvent['seq'] : -1,
            'eventsRun'   => $snap['pass']?->id ?? '',
            'feasNote'    => self::feasNoteOf($svc, $id, $wb),   // the feasibility gate's competitive-research flag, a note until pass 1 ends
            'notice'      => $this->datasetError((string) ($_GET['err'] ?? '')),
            // The command center as the person left it (open or folded): rendered at first paint, no jump.
            'panel'       => SettingsController::panelState($settings),
            'colWidths'   => \App\Lib\Settings\ColumnWidths::of($settings, $ds->id),   // the grid's widths as the person set them (wb-col-widths.js)
            // The stream's planning cursor (the Log's planning steps, PlanningLog).
            'log'         => ['planAfter' => \App\Lib\Harvester\Service\LogView::forSearch($svc, $ds, null, 1)['planAfter']],
            'pass'        => $pass,
            'passNo'      => $pass?->cycle ?? 0,   // its run number on screen
        ]);
    }

    /** The feasibility gate's competitive-research flag, shown in the command center's feed until pass 1 ends. */
    private static function feasNoteOf(\App\Lib\Harvester\Service\RunService $svc, string $id, array $wb): bool
    {
        if ($wb['legacy'] || $wb['passes'] !== 0) { return false; }
        try { return self::flagsCompetitiveResearch($svc->getPlan($id)?->feasibility ?? []); } catch (\RuntimeException $e) { return false; }
    }

    /** The plan card for the feed: where a plan waits for its OK (or the question before it) before the first run, else ''. */
    private static function feedPlan(\App\Lib\Harvester\Service\RunService $svc, string $id, array $wb): string
    {
        if (!\App\Lib\Harvester\Service\CommandFeed::planWaits($wb)) { return ''; }
        try { return PlanCardController::inline($svc, $id); } catch (\Throwable $e) { error_log('SJ command center: the plan card of ' . $id . ': ' . $e->getMessage()); return ''; }
    }

    /**
     * GET /datasets/{id}/feed: the command center's feed as it stands (_cc_feed), for the page to show again when the
     * search's state changes (a run starts or ends, a plan waits, a note is used).
     */
    public function feed(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        if (!$this->isHtmx()) { return $this->redirectTo('/datasets/' . rawurlencode($id)); }
        http_response_code(200);
        $ds = $svc->getDataset($id);
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        $view = APP_VIEW_PATH . SEP . 'dataset' . SEP;
        $state = static function (string $region) use ($wb, $view): void { include $view . '_state.tpl.php'; };
        return (string) $this->renderPartial('_cc_feed', ['items' => \App\Lib\Harvester\Service\CommandFeed::items($svc, $ds, $wb), 'wb' => $wb,
            'ds' => $ds, 'feasNote' => self::feasNoteOf($svc, $id, $wb), 'datasetId' => $id, 'state' => $state, 'planHtml' => static fn(): string => self::feedPlan($svc, $id, $wb)], false);
    }

    /**
     * POST /datasets/{id}/assist/{pid}/{action}: the person's answer to one of the assistant's proposals (apply or skip),
     * from its card in the feed; the card's place gets the reply (a command's result, or a note). A change card's (change_cards
     * on: apply, again or skip) is ChangeCardController's, its note saved by the steering path as a message's is.
     */
    public function assistAnswer(string $id, string $pid, string $action): string
    {
        return $this->aChange($id, fn(): string => $this->assistAnswerNow($id, $pid, $action));
    }

    /** assistAnswer, once it may go on (InFlightGuard). */
    private function assistAnswerNow(string $id, string $pid, string $action): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        // A change card (PlanChange): read from a change typed after a run whatever change_cards says (SteerAsk), or with it on.
        $change = str_starts_with($pid, \App\Lib\Harvester\Service\PlanChange::ID_PREFIX);
        $asked = str_starts_with($pid, \App\Lib\Harvester\Service\SteerAsk::ID_PREFIX);
        $actions = $asked ? ['answer'] : ($change ? ChangeCardController::ACTIONS : ['apply', 'skip']);
        if (!in_array($action, $actions, true) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $pid)) { throw new NotFoundException('Unknown answer'); }
        if (!$this->isHtmx()) { return $this->redirectTo('/datasets/' . rawurlencode($id)); }
        http_response_code(200);
        if ($asked) { return $this->askAnswer($svc, $id, $pid); }
        if ($change) {
            $note = fn(string $words): array => ($t = $this->steerTake($svc, $id, $words))['ask'] !== null ? [[], $t['ask']] : [$this->steerReply($svc, $id, $words, $t), null];
            return ChangeCardController::of($svc)->answer($id, $pid, $action, $note);
        }
        $assistant = \App\Lib\Harvester\Service\AssistantProvider::get();
        $reply = \App\Lib\Harvester\Service\AssistReply::clean($assistant?->answer($svc->getDataset($id), $pid, $action))
            ?? \App\Lib\Harvester\Service\AssistReply::command('proposal', 'This change is not open any more.');
        // The proposal as the feed holds it, closed with what its answer said (kept, so it stays closed after a reload).
        $asked = \App\Lib\Harvester\Service\AssistLog::asked($svc->assistEvents($id), $pid);
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        if ($asked !== null) { $svc->noteAssist($id, '', $reply, 0.0, 0, $pid); }
        $out = $asked !== null ? $this->replyHtml($id, $asked['words'], $asked['reply'] + ['answered' => \App\Lib\Harvester\Service\AssistLog::saidOf($reply)], $wb, false) : $this->replyHtml($id, '', $reply, $wb, false);
        foreach (['toolbar', 'strip', 'chips', 'ccpill', 'leave'] as $region) {
            $out .= (string) $this->renderPartial('_state', ['wb' => $wb, 'region' => $region, 'forceOob' => true], false);
        }
        return $out;
    }

    /**
     * The answers to the questions a change asked first (SteerAsk), from their card in the feed: answers[id] an option, other[id] the
     * person's own words (which win), or best_guesses. The change is read with them (a message: counted, and one of the server's
     * places while it is read) into "How I read your change". The answer is the card closed with the answers, then the change's card
     * as an exchange of its own; a refusal or an AI that did not answer leaves the questions open, the reason after them (not kept).
     */
    private function askAnswer(\App\Lib\Harvester\Service\RunService $svc, string $id, string $askId): string
    {
        $R = \App\Lib\Harvester\Service\AssistReply::class;
        $picked = is_array($_POST['answers'] ?? null) ? $_POST['answers'] : [];
        $typed = is_array($_POST['other'] ?? null) ? $_POST['other'] : [];
        $answers = [];
        foreach (array_unique([...array_keys($picked), ...array_keys($typed)]) as $qid) {
            $o = is_scalar($typed[$qid] ?? null) ? trim((string) $typed[$qid]) : '';
            $answers[(string) $qid] = $o !== '' ? $o : (is_scalar($picked[$qid] ?? null) ? trim((string) $picked[$qid]) : '');
        }
        $guesses = !empty($_POST['best_guesses']);
        $since = gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now());
        $t0 = microtime(true);
        $asks = new \App\Lib\Harvester\Service\SteerAsk($svc);
        $open = $asks->open($id, $askId) !== null;
        $limits = \App\Lib\Harvester\Service\AssistLimits::under(dirname(\App\Lib\Account\Edition::storageDir()));
        if ($open && ($why = $limits->take($id, $svc->getDataset($id)->workspaceId)) !== null) {
            [$closed, $reply] = [null, $R::refused('limit', $why)];
        } elseif ($open && ($lease = $limits->lease()) === null) {
            [$closed, $reply] = [null, $R::refused('limit', \App\Lib\Harvester\Service\AssistLimits::BUSY)];
        } else {
            try {
                [$closed, $reply] = $asks->answer($id, $askId, $answers, $guesses);
            } finally {
                if (isset($lease)) { $limits->release($lease); }
            }
        }
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        $asked = \App\Lib\Harvester\Service\AssistLog::asked($svc->assistEvents($id), $askId);
        $card = $asked !== null ? $asked['reply'] : null;
        if ($closed !== null) {
            $svc->noteAssist($id, '', $closed, 0.0, 0, $askId);   // the card closed with its answers, after a reload too
            $usd = 0.0;
            try { $usd = \App\Lib\Harvester\Service\AssistLog::aiUsdSince($svc->cost('dataset', $id)->entries, $since); } catch (\Throwable) {}
            $svc->noteAssist($id, '', $reply, $usd, (int) round((microtime(true) - $t0) * 1000));
            $reply += ['cost' => \App\Lib\Harvester\Service\AssistLog::said($usd)];
            $out = ($card !== null ? $this->replyHtml($id, $asked['words'], array_replace($card, ['answers' => $closed['answers'] ?? []]), $wb, false) : '')
                . $this->replyHtml($id, '', $reply, $wb, false);
        } else {
            // Not taken: the card as it stands (still open after a refusal, closed when it is not open any more), the reason after it.
            $now = $card !== null ? \App\Lib\Harvester\Service\SteerAsk::current($svc->getDataset($id), $card) : null;
            $out = ($now !== null ? $this->replyHtml($id, $asked['words'], $now, $wb, false) : '') . $this->replyHtml($id, '', $reply, $wb, false);
        }
        foreach (['toolbar', 'strip', 'ready', 'chips', 'ccpill', 'spend', 'notes', 'steern', 'leave'] as $region) {
            $out .= (string) $this->renderPartial('_state', ['wb' => $wb, 'region' => $region, 'forceOob' => true], false);
        }
        return $out;
    }

    /** The dataset's run with this id, or null (malformed, unknown or another dataset's). */
    private function passOf(\App\Lib\Harvester\Service\RunService $svc, string $id, string $runId): ?\App\Lib\Harvester\Domain\Run
    {
        if ($runId === '' || !preg_match(self::ID_PATTERN, $runId)) { return null; }
        foreach ($svc->runs($id) as $r) {
            if ($r->id === $runId) { return $r; }
        }
        return null;
    }

    /**
     * GET /datasets/{id}/stream?rows_after=N&events_after=S&events_run=R&rev_after=V&cols=C: the
     * search-level SSE feed (rows, row updates, state, activity) behind the workbook. See
     * SearchStream for the frames. Without rev_after the stream sends no backlog of updates;
     * cols is the header's column signature (Workbook::headSig), which the stream holds the
     * dataset's columns to (a reload when they differ); without it they are not checked.
     */
    public function stream(string $id): never
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        try { $svc->reapStaleRuns($id); } catch (\RuntimeException $e) {}

        $rowsAfter   = max(0, (int) ($_GET['rows_after'] ?? 0));
        // RunEvent seqs are 0-based, so "seen nothing yet" is -1.
        $eventsAfter = (int) ($_GET['events_after'] ?? -1);
        $eventsRun   = (string) ($_GET['events_run'] ?? '');
        $eventsRun   = preg_match(self::ID_PATTERN, $eventsRun) ? $eventsRun : null;
        $revAfter    = isset($_GET['rev_after']) && is_string($_GET['rev_after']) && ctype_digit($_GET['rev_after']) ? (int) $_GET['rev_after'] : null;
        $columnsSig  = is_string($_GET['cols'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $_GET['cols']) ? $_GET['cols'] : null;

        $render = fn(array $wb): string => (string) $this->renderPartial('_state', ['wb' => $wb, 'region' => 'all'], false);
        // plan_after: the last planning step the page's Log has (PlanningLog; absent: from now on).
        $planAfter = isset($_GET['plan_after']) && is_string($_GET['plan_after']) && preg_match('/^-?\d{1,9}$/', $_GET['plan_after']) ? (int) $_GET['plan_after'] : null;
        $this->sse(SearchStream::frames($svc, $id, $rowsAfter, $eventsAfter, $eventsRun, $render, 120, 500000, $revAfter, columnsSig: $columnsSig, planAfter: $planAfter));
    }

    /**
     * True when the feasibility assessment flagged competitive research, whatever the verdict
     * ('caution', or 'warn' when supply is also thin). Plans assessed before the estimator
     * emitted `signals` are recognised by its reason text.
     */
    private static function flagsCompetitiveResearch(array $feasibility): bool
    {
        if (in_array('competitive_research', (array) ($feasibility['signals'] ?? []), true)) { return true; }
        return str_contains((string) ($feasibility['reason'] ?? ''), 'competitive/comparison research');
    }

    /** GET /datasets/{id}/data and /run: the old tabs now live in the workbook. */
    public function legacyTab(string $id): string
    {
        // Keep ?err=… (and anything else) so POST actions that redirect here still show their notice.
        $qs = $_GET;
        unset($qs['__Uu__']);
        return $this->redirectTo('/datasets/' . rawurlencode($id) . ($qs !== [] ? '?' . http_build_query($qs) : ''));
    }

    /** GET /datasets/{id}/settings: the old Settings tab is Details, Setup. */
    public function legacySettings(string $id): string
    {
        return $this->redirectTo('/datasets/' . rawurlencode($id) . '#details=setup');
    }

    // ── Workbook actions ──────────────────────────────────────────────────────

    /** The search controls behind /datasets/{id}/search/{action}. Anything else is a 404. */
    private const SEARCH_ACTIONS = ['pause', 'resume', 'stop', 'approve', 'finish', 'find-more', 'retry', 'repeat-weekly', 'fill', 'later', 'answer', 'skip-look', 'look'];

    /** The actions that start a pass, and so are held back once the monthly LLM budget is spent. */
    private const STARTS_A_PASS = ['resume', 'approve', 'find-more', 'retry', 'fill', 'answer', 'skip-look', 'look'];

    /** The search actions that never wait for a change on its way (InFlight): Stop is the way out, Later changes nothing. */
    private const NEVER_WAITS = ['stop', 'later'];

    /**
     * POST /datasets/{id}/search/{action}: Pause / Resume / Stop, the decision strip's Go ahead
     * and Finish here, the Done strip's Find more and Repeat weekly, the Stopped card's
     * Retry, and the plan card's Skip the look (skip-look). SearchLoop guards every transition (a double click or stale
     * button is a no-op).
     *
     * HTMX (hx-target="#wb-state"): the `_state` partial, other regions out of band.
     * Otherwise: 302 back to the workbook.
     */
    public function searchAction(string $id, string $action): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        if (!in_array($action, self::SEARCH_ACTIONS, true)) {
            throw new NotFoundException('Unknown search action');
        }
        if (in_array($action, self::NEVER_WAITS, true)) { return $this->searchActionNow($svc, $id, $action); }
        return $this->oneChange($svc, $id, fn(): string => $this->searchActionNow($svc, $id, $action));
    }

    /** searchAction, once it may go on (InFlightGuard). */
    private function searchActionNow(\App\Lib\Harvester\Service\RunService $svc, string $id, string $action): string
    {
        $err = '';
        if (in_array($action, self::STARTS_A_PASS, true)) {
            if (\App\Lib\Edition\Extensions::operations()->readinessRefuse('search action ' . $action)) { $err = 'unavailable'; }
            elseif ($this->llmBudgetReached($svc)) { $err = 'llm_budget'; }
            elseif ($this->datasetLlmBudgetReached($svc, $id)) { $err = 'llm_budget_project'; }
        }
        if ($err === '') {
            try {
                $err = $this->runSearchAction($svc, $id, $action);
            } catch (\Throwable $e) {
                // No search to act on (legacy dataset), no approved plan, or the pass couldn't start
                // (SearchLoop has then saved the search as stopped). The fresh state says what happened.
                error_log('SJ search action ' . $action . ' failed for ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
                $err = 'search';
            }
        }

        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id) . ($err !== '' ? '?err=' . $err : ''));
        }
        http_response_code(200);
        if ($this->answerRefused) {
            return $this->stateRegions($svc, $id);   // said on the plan card (drawn again after the answer), not in a toast
        }
        if ($err !== '') {
            $this->header('HX-Trigger', (string) json_encode(['sj:toast' => ['message' => $this->datasetError($err), 'type' => 'error']]));
        }
        return $this->stateRegions($svc, $id);
    }

    /** True when the content check refused the answer to the search's question in this request (the plan card says why). */
    private bool $answerRefused = false;

    /**
     * The answers to the questions a search waits with, together (the question card: answers[id] an option, other[id] the
     * person's own words, which win over it). A question left unanswered is planned with its best guess; none answered at all
     * is answers_missing and nothing changes. "Use your best guesses" (best_guesses) skips them all: each planned with its best
     * guess (RunService::skipQuestions). A form for questions the search no longer waits on changes nothing. A refusal of the
     * content check is said on the card, as for one answer, with the words typed kept in their boxes (PolicyFlash, read once).
     * @return string an error code for datasetError, '' when it went through
     */
    private function answerQuestions(\App\Lib\Harvester\Service\RunService $svc, string $id): string
    {
        $pending = (array) ($svc->getDataset($id)->search['pending'] ?? []);
        $asked = \App\Lib\Harvester\Understanding\Assignment::pendingQuestions($pending);
        if ($asked === []) { return ''; }   // it waits on no question now (a stale form, a double click)
        if (!empty($_POST['best_guesses'])) {
            if ($svc->skipQuestions($id)) { self::questionsAnswered($svc, $id, 0, count($asked)); }
            return '';
        }
        $picked = is_array($_POST['answers'] ?? null) ? $_POST['answers'] : [];
        $typed = is_array($_POST['other'] ?? null) ? $_POST['other'] : [];
        $answers = [];
        $own = [];
        foreach ($asked as $q) {
            $o = is_scalar($typed[$q['id']] ?? null) ? trim((string) $typed[$q['id']]) : '';
            $p = is_scalar($picked[$q['id']] ?? null) ? trim((string) $picked[$q['id']]) : '';
            if ($o !== '') { $own[$q['id']] = mb_substr($o, 0, 200); }
            if ($o !== '' || $p !== '') { $answers[$q['id']] = $o !== '' ? $o : $p; }
        }
        if ($answers === []) { return 'answers_missing'; }
        try {
            if ($svc->answerQuestions($id, $answers)) { self::questionsAnswered($svc, $id, count($answers), count($asked) - count($answers)); }
        } catch (\App\Lib\Harvester\Policy\ContentRefused | \App\Lib\Harvester\Policy\PolicyUnavailable | \App\Lib\Harvester\Service\AiActionRefused $e) {
            $this->answerRefused = true;
            \App\Lib\Harvester\Policy\PolicyFlash::app()->put($svc->getDataset($id)->workspaceId, ['typed_map' => $own] + self::refusalField($e, 'msg err pc-q-err'),
                \App\Lib\Harvester\Policy\PolicyFlash::forPlanCard($id));
            return match (true) {
                $e instanceof \App\Lib\Harvester\Policy\ContentRefused => self::refusedCode($e),
                $e instanceof \App\Lib\Harvester\Service\AiActionRefused => $e->code(),
                default => 'policy_unavailable',
            };
        }
        return '';
    }

    /** @return string an error code for datasetError, '' when it went through */
    private function runSearchAction(\App\Lib\Harvester\Service\RunService $svc, string $id, string $action): string
    {
        if ($action === 'later') {
            return '';   // the fill prompt is dismissed: the new column stays empty
        }
        if ($action === 'answer' && (is_array($_POST['answers'] ?? null) || is_array($_POST['other'] ?? null) || !empty($_POST['best_guesses']))) {
            return $this->answerQuestions($svc, $id);
        }
        if ($action === 'answer') {
            // The one question a search waits with (understand_first): an option, or the user's own words.
            $other = is_scalar($_POST['other'] ?? null) ? trim((string) $_POST['other']) : '';
            $answer = $other !== '' ? $other : (is_scalar($_POST['answer'] ?? null) ? trim((string) $_POST['answer']) : '');
            if ($answer === '') { return 'answer_empty'; }
            try {
                if ($svc->answerQuestion($id, $answer)) { self::questionsAnswered($svc, $id, 1, 0); }
            } catch (\App\Lib\Harvester\Policy\ContentRefused | \App\Lib\Harvester\Policy\PolicyUnavailable | \App\Lib\Harvester\Service\AiActionRefused $e) {
                // The usage policy refuses it (or it could not be checked, or paid for): nothing was saved, nothing planned. The plan
                // card, drawn again after the answer, says why under the question and keeps the person's own words in their box:
                // kept on the server for it (PolicyFlash, read once), never in a URL.
                $this->answerRefused = true;
                $ws = $svc->getDataset($id)->workspaceId;
                \App\Lib\Harvester\Policy\PolicyFlash::app()->put($ws, ['typed' => mb_substr($other, 0, 200)] + self::refusalField($e, 'msg err pc-q-err'),
                    \App\Lib\Harvester\Policy\PolicyFlash::forPlanCard($id));
                return match (true) {
                    $e instanceof \App\Lib\Harvester\Policy\ContentRefused => self::refusedCode($e),
                    $e instanceof \App\Lib\Harvester\Service\AiActionRefused => $e->code(),
                    default => 'policy_unavailable',
                };
            }
            return '';
        }
        if ($action === 'repeat-weekly') {
            $svc->patchDataset($id, static fn($ds): array => ['schedule' => array_replace($ds->schedule, ['enabled' => true, 'frequency' => 'weekly'])]);
            return '';
        }
        $retry = $action === 'retry';   // Retry is the person's start: the plan-ready card first (Resume after a pause is not)
        if ($action === 'retry') {
            // A planning failure re-plans; anything else (a pass worker that died, a pass that
            // couldn't start) resumes with the next pass. The request is checked again first (cached).
            try {
                $svc->retryPlanning($id);
            } catch (\App\Lib\Harvester\Policy\ContentRefused $e) {
                return self::refusedCode($e);
            } catch (\App\Lib\Harvester\Policy\PolicyUnavailable) {
                return 'policy_unavailable';
            } catch (\App\Lib\Harvester\Service\AiActionRefused $e) {
                return $e->code();   // the check's AI could not be paid for: nothing asked
            }
            if (($svc->getDataset($id)->search['status'] ?? '') !== 'stopped') { return ''; }
            $action = 'resume';
        }
        $loop = $svc->searchLoop() ?? throw new \RuntimeException('No search loop');
        if ($action === 'look') {
            // The plan card's "Look first" (FirstLook): a small pass before the run, approving nothing; refused when the account
            // cannot cover it now.
            return $loop->lookFirst($id) === null ? 'look_funds' : '';
        }
        // The plan-ready card's checkbox: whether this workspace's next searches start right away
        // when they cost less than the limit (also in Settings).
        if ($action === 'approve' && !empty($_POST['start_right_away_shown'])) {
            (new \App\Lib\Settings\SettingsStore())->save($svc->getDataset($id)->workspaceId, ['search' => ['start_right_away' => !empty($_POST['start_right_away'])]]);
        }
        // Go ahead with a new credit limit, or none (the decision strip's New limit): a figure must be above what the search
        // spent, else nothing starts and the person is told.
        $newLimit = $action === 'approve' && (string) ($_POST['new_limit'] ?? '') === '1';
        $credits = null;
        if ($newLimit && (string) ($_POST['no_limit'] ?? '') !== '1') {
            $credits = (int) preg_replace('/[^\d]/', '', (string) ($_POST['credits'] ?? ''));
            $ds = $svc->getDataset($id);
            $st = isset($ds->search['id'], $ds->search['status']) ? \App\Lib\Harvester\Domain\SearchState::fromArray($ds->search) : null;
            if ($st === null || $credits <= $loop->limitCredits($ds)->spent($ds, $st)) { return 'limit_low'; }
        }
        $result = match ($action) {
            'pause'     => $loop->pause($id),
            'resume'    => $loop->resume($id, $retry),
            'stop'      => $loop->stop($id),
            'approve'   => $loop->approve($id, $newLimit, $credits),
            'skip-look' => $loop->skipLook($id),   // the plan card's "Skip the look" (FirstLook): the run goes on without waiting for it
            'finish'    => $loop->finish($id),
            'find-more' => $loop->findMore($id, true),   // the person's start: the plan-ready card first
            'fill'      => $loop->fill($id, [is_scalar($_POST['field'] ?? null) ? (string) $_POST['field'] : '']),
        };
        // Out of credits, or a search at its credit cap: the fill is refused, visibly.
        if ($action === 'fill' && $result->error === 'out_of_credits') {
            return 'out_of_credits';
        }
        $after = $svc->getDataset($id)->search;
        return $action === 'fill' && isset($after['id'], $after['status'])
            && \App\Lib\Harvester\Service\SearchLoop::creditCapReached(\App\Lib\Harvester\Domain\SearchState::fromArray($after)) ? 'fill_cap' : '';
    }

    // ── Apply this change (a change saved while a pass runs) ──────────────────

    /** Whether a pass of the search runs now (the search is running and one of its passes is queued or running). */
    private function passRuns(\App\Lib\Harvester\Service\RunService $svc, string $id): bool
    {
        try {
            $status = (string) ($svc->getDataset($id)->search['status'] ?? '');
        } catch (\RuntimeException $e) {
            return false;
        }
        return $status === 'running' && $this->runState($svc, $id)['active'];
    }

    /**
     * While a pass runs, a change saved from a page (HTMX) without a choice is not saved yet: the
     * answer is the "Apply this change" dialog (into #sj-apply), with the options the engine has for
     * $kind (ApplyChange). Null when there is nothing to ask: $kind has no option but From the next
     * pass (ApplyChange::asks), no pass runs, the choice came with the save, or the request is a
     * plain form post; each then saves as From the next pass does. Stop and start over carries Start
     * over's confirm (its row count), asked once more when Apply is pressed (sj.js): it deletes them.
     * A restart posted without that question's OK never gets here: aChange refuses it (staleRestart).
     */
    private function askApply(\App\Lib\Harvester\Service\RunService $svc, string $id, string $kind): ?string
    {
        if (!ApplyChange::asks($kind) || !$this->isHtmx() || ApplyChange::posted($_POST) !== '' || !$this->passRuns($svc, $id)) { return null; }
        $passes = (int) ($svc->getDataset($id)->search['passes'] ?? 0);
        [$warning, $confirm] = ApplyChange::offersRestart($kind) ? (new Workbook($svc))->restartWords($id) : ['', ''];
        $this->header('HX-Retarget', '#sj-apply');
        $this->header('HX-Reswap', 'innerHTML');
        http_response_code(200);
        return (string) $this->renderPartial('_apply_change', [
            'options' => ApplyChange::options($kind, $warning, $confirm),
            'passN'   => (int) (($svc->runs($id)[0] ?? null)?->cycle ?? $passes + 1),   // the current run, by its number on screen
        ], false);
    }

    /**
     * A restart posted without the OK of Start over's second question (ApplyChange::CONFIRMED) comes from a page whose
     * script predates that question, a tab opened before the deploy: with it, Stop and start over would wipe in one click.
     * Nothing is saved. HTMX reloads the page (HX-Refresh), which loads the script that asks; a plain post goes back to the
     * search with the reason.
     */
    private function staleRestart(string $id): string
    {
        if (!$this->isHtmx()) { return $this->redirectTo('/datasets/' . rawurlencode($id) . '?err=stale_page'); }
        $this->header('HX-Refresh', 'true');
        http_response_code(200);
        return '';
    }

    /**
     * What the choice asks for, once the change is saved. restart: Stop, then Start over (its
     * plan-ready card next), as one step; the page reloads onto it. existing: the rows found so far
     * (ApplyChange: a new column's fill, a steering note's rules). next, or no choice: limits are
     * taken by the search running now from its next pass (a limit change never asks, and a plain
     * form post has no choice either). Only a choice $kind offers counts (ApplyChange::chosen): a
     * restart posted for a limit deletes nothing. Returns a message for the person ('' when there is
     * nothing to add) and, for restart, sends HX-Redirect; an error code in $err.
     *
     * @param array{field?: string, limits?: list<string>} $ctx
     */
    private function applyChoice(\App\Lib\Harvester\Service\RunService $svc, string $id, string $kind, array $ctx, string &$err = ''): string
    {
        $choice = ApplyChange::chosen($_POST, $kind);
        $loop = $svc->searchLoop();
        if ($choice === ApplyChange::RESTART) {
            if (\App\Lib\Edition\Extensions::operations()->readinessRefuse('start over ' . $id)) { $err = 'unavailable'; return ''; }
            if ($this->llmBudgetReached($svc)) { $err = 'llm_budget'; return ''; }
            if ($this->datasetLlmBudgetReached($svc, $id)) { $err = 'llm_budget_project'; return ''; }
            try {
                $svc->reapStaleRuns($id);
                $svc->stopAndStartOver($id, $this->markUser());
            } catch (\App\Lib\Harvester\Service\StartOverRefused $e) {
                // No copy: the run was stopped first and the change is saved; only the wipe was refused. Said so.
                $err = $e->reason === 'no_copy' ? 'start_over_copy_stopped' : $e->code();
                return '';
            } catch (\Throwable $e) {
                error_log('SJ stop and start over failed for ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
                $err = 'search';
                return '';
            }
            if ($this->isHtmx()) { $this->header('HX-Redirect', '/datasets/' . rawurlencode($id)); }
            return 'Started over with your change.';
        }
        if ($choice === ApplyChange::EXISTING && $kind === 'add' && ($ctx['field'] ?? '') !== '' && $loop !== null) {
            $state = $loop->fillAfterThisPass($id, [$ctx['field']]);
            if ($state !== null && $state->status === 'done') {
                // The pass ended before the change arrived: the search is finished, so the fill runs now (or asks first).
                try { $loop->fill($id, [$ctx['field']]); } catch (\Throwable $e) { error_log('SJ fill after a change failed for ' . $id . ': ' . $e->getMessage()); }
                return 'Column added. It is filled for the rows found so far now.';
            }
            return $state !== null && $state->status === 'running'
                ? 'Column added. The rows found so far get it when this run ends.'
                : 'Column added. The next run fills it for the rows found so far.';
        }
        if ($choice === ApplyChange::EXISTING && $kind === 'steer') {
            $n = $svc->applySteeringToRows($id);
            return $n === 0 ? 'Nothing in it rules out a row found so far by its values, so they stay as they are.'
                : ($n === 1 ? '1 row found so far is cut by it. Put it back from Cut rows if it should stay.'
                : number_format($n) . ' rows found so far are cut by it. Put any back from Cut rows.');
        }
        if (($choice === ApplyChange::NEXT || $choice === '') && $kind === 'limits' && ($ctx['limits'] ?? []) !== [] && $loop !== null) {
            $loop->adoptLimits($id, $ctx['limits']);
        }
        // A kind that no longer asks (a limit, a removed column, a duplicate rule) says what From the next pass does while a pass runs.
        if (!ApplyChange::asks($kind) && $this->passRuns($svc, $id)) {
            return ($kind === 'remove' ? 'Column removed.' : 'Setup saved.') . ' ' . ApplyChange::nextLine($kind);
        }
        return '';
    }

    /** The AI could not be used at all (no interpreter or reviewer, the provider refused or failed): a retry won't help. */
    private static function aiUnavailable(\Throwable $e): bool
    {
        return $e instanceof \Taphra\Ai\AiException || $e instanceof \App\Lib\Account\SearchesUnavailable
            || str_contains($e->getMessage(), 'needs an LLM');
    }

    /**
     * What a workbook action that needs the AI says when the AI can't be used. Hosted: we run it,
     * so we were told (the failure is logged). Self-hosted: the person's own AI settings.
     */
    public static function aiUnavailableMessage(string $what): string
    {
        return \App\Lib\Account\Edition::isHosted()
            ? $what . ' is not available right now. We have been told.'
            : $what . " needs an AI model. Check the LLM settings in Settings.";
    }

    /**
     * Why the steering note $guidance would be refused now (the budgets; hosted the balance, by the rule its call meets when
     * it is made), or null when it may be read.
     */
    private static function aiActionRefusal(\App\Lib\Harvester\Service\RunService $svc, string $id, string $guidance): ?\App\Lib\Harvester\Service\AiActionRefused
    {
        try {
            $svc->checkAiAction($id, $guidance);
            return null;
        } catch (\App\Lib\Harvester\Service\AiActionRefused $e) {
            return $e;
        }
    }

    /**
     * POST /datasets/{id}/steer: guidance for the search, folded into its steering profile. HTMX
     * gets the confirmation line once it is saved (from the next pass while the search is live,
     * else the next run), or an error line when it couldn't be saved.
     *
     * The note is read (its AI) before any change it belongs to: refused or failed, nothing changes. "Stop and start over
     * with it" reads it against an empty profile (what a Start over leaves), then starts over, then saves it as the
     * profile's first: the search is never wiped for a note that is then refused. With row (a row's id): a note about that
     * row, from its ✎ on the workbook (rowNote).
     */
    /**
     * The steering path for a note (the Steer form's, and the command center's after the first run): hosted readiness,
     * then the funds, then the content check, then "Apply this change" while a run goes on (ask: its card), then the note
     * read and saved, with what the person's choice made of it. Nothing is changed when it is refused. $beforeRead runs once
     * the note has passed every check and the choice is in, right before it is read (a row's note replaced: the old one goes
     * first, so the new one is read against the steering that leaves).
     *
     * @return array{ask: ?string, saved: bool, aiDown: bool, funds: ?\App\Lib\Harvester\Service\AiActionRefused, applied: string, applyErr: string,
     *               policy: ?\App\Lib\Harvester\Policy\ContentRefused, checkDown: bool, dropped: string, note: ?array}
     */
    private function steerTake(\App\Lib\Harvester\Service\RunService $svc, string $id, string $guidance, ?\Closure $beforeRead = null): array
    {
        $ask = null;
        $saved = false;
        $aiDown = false;   // the AI that reads the guidance could not be used: a retry won't help
        $refused = null;   // its AI was refused before it was asked (the budgets, the balance): nothing is changed
        $applied = '';     // what the choice made of it while a pass ran (Apply this change)
        $applyErr = '';
        $policyRefused = null;   // the usage policy refuses the note (the content check): nothing is saved, nothing restarts
        $checkDown = false;      // the content check could not decide: nothing is saved either
        $dropped = '';     // the note's rules that name no column of the search, said in plain words (SteeringProfile::droppedSaid)
        $note = null;      // the note kept (SteeringNotes)
        if ($guidance !== '') {
            if (\App\Lib\Edition\Extensions::operations()->readinessRefuse('steer ' . $id)) {
                $aiDown = true;
            } elseif (($refused = self::aiActionRefusal($svc, $id, $guidance)) !== null) {
                // The AI's funds and budgets first (review item 13): refused, no content check is asked, no card, no change.
            } elseif (($policyRefused = self::checkedNote($svc, $id, $guidance, $checkDown, $refused)) !== null || $checkDown || $refused !== null) {
                // Then the content check, before the "Apply this change" card and any start over: a refused note changes nothing.
            } elseif (($ask = $this->askApply($svc, $id, 'steer')) !== null) {
                // asked first: "Apply this change"
            } else {
                // A note offers no Stop and start over (ApplyChange: the next run reads it in full), so a restart posted with
                // one is no restart and this stays false; the reading against an empty profile below is kept for a kind that does.
                $restart = ApplyChange::chosen($_POST, 'steer') === ApplyChange::RESTART;
                $profile = null;
                if ($beforeRead !== null) { $beforeRead(); }
                try {
                    // With a start over, its charge waits for the start over: one that fails leaves the note's AI ScourJet's own.
                    $profile = $svc->steerProfile($id, $guidance, $restart, $restart);
                } catch (\App\Lib\Harvester\Service\AiActionRefused $e) {
                    $refused = $e;
                } catch (\App\Lib\Harvester\Policy\ContentRefused $e) {
                    $policyRefused = $e;
                } catch (\App\Lib\Harvester\Policy\PolicyUnavailable) {
                    $checkDown = true;
                } catch (\Throwable $e) {
                    $aiDown = self::aiUnavailable($e);
                    error_log('SJ steer failed for ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
                }
                if ($profile !== null) {
                    $dropped = $profile->droppedSaid($restart ? \App\Lib\Harvester\Steering\SteeringProfile::empty() : ($svc->steeringProfile($id) ?? \App\Lib\Harvester\Steering\SteeringProfile::empty()));
                    // Stop and start over with it: the note read first; Start over empties the steering; the note is its first.
                    if ($restart) { $applied = $this->applyChoice($svc, $id, 'steer', [], $applyErr); }
                    if ($applyErr === '') {
                        $note = $svc->saveSteering($id, $profile, $guidance);
                        $saved = true;
                        if ($restart) { $svc->chargeSteering($id); }
                    }
                    if ($saved && !$restart) { $applied = $this->applyChoice($svc, $id, 'steer', [], $applyErr); }
                }
            }
        }

        return ['ask' => $ask, 'saved' => $saved, 'aiDown' => $aiDown, 'funds' => $refused, 'applied' => $applied, 'applyErr' => $applyErr,
            'policy' => $policyRefused, 'checkDown' => $checkDown, 'dropped' => $dropped, 'note' => $note];
    }

    public function steer(string $id): string
    {
        return $this->aChange($id, fn(): string => $this->steerNow($id), InFlight::KIND_MESSAGE);
    }

    /** steer, once it may go on (InFlightGuard). row: a note about that row (rowNote). */
    private function steerNow(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        if (is_scalar($_POST['row'] ?? null) && (string) $_POST['row'] !== '') { return $this->rowNote($svc, $id, (string) $_POST['row']); }
        $guidance = mb_substr(trim((string) ($_POST['guidance'] ?? '')), 0, 2000);
        return $this->steerAnswer($svc, $id, $guidance, $this->steerTake($svc, $id, $guidance));
    }

    /**
     * A steering note about one row, from its ✎ (RowNotes): row = its id, guidance = the person's words. The steering path's
     * (steerTake), the note's words led by the row they are about (RowNotes::text), and the note kept on the row, so its ✎ shows
     * it. Words that differ from the row's note replace it: the old note is deleted (NoteDeletion, as "Delete note" deletes one)
     * once the new one has passed every check and the person's choice is in. No words delete the row's note, and read nothing.
     * The answer is the steering path's, with the row's ✎ out of band: the row itself is not changed.
     */
    private function rowNote(\App\Lib\Harvester\Service\RunService $svc, string $id, string $rowId): string
    {
        $notes = new \App\Lib\Harvester\Service\RowNotes($svc);
        $row = preg_match(self::ID_PATTERN, $rowId) ? $notes->row($id, $rowId) : null;
        if ($row === null) { throw new NotFoundException('Row not found'); }
        $words = \App\Lib\Harvester\Service\RowNotes::words($_POST['guidance'] ?? '');
        $had = \App\Lib\Harvester\Service\RowNotes::of($row);
        if ($words === '') {
            $reply = $had !== null ? (new \App\Lib\Harvester\Service\NoteDeletion($svc))->delete($id, $had['id']) : null;
            if (!$this->isHtmx()) { return $this->redirectTo('/datasets/' . rawurlencode($id)); }
            http_response_code(200);
            if ($reply === null) { return '<span class="msg err bare" role="alert">Write what to change first.</span>'; }
            return $this->noteDeletedAnswer($svc, $id, (string) $reply['result']) . self::rowNotesOob(array_filter([$notes->row($id, $row->id)]), \App\Lib\Harvester\Service\FirstLook::shownRunOf($svc->getDataset($id)));
        }
        $text = \App\Lib\Harvester\Service\RowNotes::text($row, $svc->getDataset($id)->schema, $words);
        $t = $this->steerTake($svc, $id, $text, $had === null ? null : static function () use ($svc, $id, $had): void {
            (new \App\Lib\Harvester\Service\NoteDeletion($svc))->delete($id, $had['id']);
        });
        if ($t['saved']) { $notes->mark($id, $row->id, $t['note'], $words); }
        $answer = $this->steerAnswer($svc, $id, $text, $t);
        return $t['ask'] === null && $this->isHtmx() ? $answer . self::rowNotesOob(array_filter([$notes->row($id, $row->id)]), \App\Lib\Harvester\Service\FirstLook::shownRunOf($svc->getDataset($id))) : $answer;
    }

    /** What a row's note deleted says ($said: NoteDeletion's line), with the state's regions that name the notes out of band. */
    private function noteDeletedAnswer(\App\Lib\Harvester\Service\RunService $svc, string $id, string $said): string
    {
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        $out = '<span class="msg ok bare" role="status" data-cmp-ok>' . htmlspecialchars($said, ENT_QUOTES, 'UTF-8') . '</span>';
        foreach (['notes', 'steern', 'chips', 'ready'] as $region) {
            $out .= (string) $this->renderPartial('_state', ['wb' => $wb, 'region' => $region, 'forceOob' => true], false);
        }
        return $out;
    }

    /** The steering path's answer to the note $guidance (steerTake's $t): its card, its line, or the page back without HTMX. */
    private function steerAnswer(\App\Lib\Harvester\Service\RunService $svc, string $id, string $guidance, array $t): string
    {
        if ($t['ask'] !== null) { return $t['ask']; }
        ['saved' => $saved, 'aiDown' => $aiDown, 'funds' => $refused, 'applied' => $applied, 'applyErr' => $applyErr, 'policy' => $policyRefused,
            'checkDown' => $checkDown, 'dropped' => $dropped] = $t;
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id) . ($guidance !== '' && !$saved
                ? ($policyRefused !== null ? '?err=' . self::refusedCode($policyRefused) : ($checkDown ? '?err=policy_unavailable'
                    : ($refused !== null ? '?err=' . $refused->code() : ($aiDown ? '?err=steer_unavailable' : '?err=steer')))) : ''));
        }
        http_response_code(200);
        // One message for the answer (sj.css .msg), next to the steer box's own hint.
        if ($guidance === '') { return '<span class="msg err bare" role="alert">Write what to change first.</span>'; }
        if ($policyRefused !== null) { return \App\Lib\Harvester\Policy\RefusalCopy::html($policyRefused, 'msg err bare'); }
        if ($checkDown) { return '<span class="msg err bare" role="alert">' . htmlspecialchars(\App\Lib\Harvester\Policy\RefusalCopy::unavailable(), ENT_QUOTES, 'UTF-8') . '</span>'; }
        if ($refused !== null) { return '<span class="msg err bare" role="alert">' . $refused->html() . '</span>'; }
        if ($aiDown) { return '<span class="msg err bare" role="alert">' . htmlspecialchars(self::aiUnavailableMessage('Steering'), ENT_QUOTES, 'UTF-8') . '</span>'; }
        if ($applyErr !== '') { return '<span class="msg err bare" role="alert">' . htmlspecialchars($this->datasetError($applyErr), ENT_QUOTES, 'UTF-8') . '</span>'; }
        if (!$saved) { return '<span class="msg err bare" role="alert">' . "Couldn't save that. Try again." . '</span>'; }
        return $this->noteSaved($svc, $id, $applied, $dropped);
    }

    /**
     * POST /datasets/{id}/assist: one message from the command center's prompt (spec 6.4). text (and, sent again by
     * "Apply this change", apply; as_change=1: "Send it as a change", the words taken as a change even when they ask;
     * as_question=1: "Ask it as a question", the words asked of an assistant that answers questions even when they read as a change). The
     * answer is a typed reply (AssistReply): HTMX gets it rendered for the feed (the person's words, then the reply,
     * _cc_reply), Accept: application/json gets {words, reply}.
     * - "/command": a command the page could not run itself: why it is not valid now, or /help. Free, not counted.
     * - a question (QuestionText) while no assistant is installed: AssistReply::question(), free, not counted, nothing kept.
     * - free text: the limits first (AssistLimits), then, where the engine's assistant is installed (AssistantProvider; one that
     *   answers questions only, Assist\QuestionAssistant, only for the words it takes or sent as a question, its notes offering
     *   "Ask it as a question"), the funds (after the first run) and the content check, then its reply; where it leaves the text to the steering
     *   path (null), or none is installed: before the first run the search plans again with it (replanWith, its own
     *   check), after it the steering path (hosted readiness, the funds, the content check, "Apply this change"). With
     *   change_cards on, either way, a card of how it read the change (PlanChange::propose), nothing changed until Apply.
     * A refusal keeps the words in the prompt (no data-cmp-ok).
     */
    public function assist(string $id): string
    {
        return $this->aChange($id, fn(): string => $this->assistNow($id), InFlight::KIND_MESSAGE);
    }

    /** assist, once it may go on (InFlightGuard). */
    private function assistNow(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $text = trim(str_replace("\r\n", "\n", is_string($_POST['text'] ?? null) ? (string) $_POST['text'] : ''));
        $json = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        if (!$this->isHtmx() && !$json) { return $this->redirectTo('/datasets/' . rawurlencode($id)); }
        http_response_code(200);
        $t0 = microtime(true);
        $since = gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now());
        [$reply, $ai, $raw] = $this->assistReply($svc, $id, $text, ($_POST['as_change'] ?? '') === '1', ($_POST['as_question'] ?? '') === '1');
        if ($raw !== null) { return $raw; }   // "Apply this change" asks first (HX-Retarget #sj-apply)
        if ($ai && ($reply['kind'] ?? '') !== 'refused') {
            $reply = $this->assistKept($svc, $id, $text, $reply, $since, (int) round((microtime(true) - $t0) * 1000));
        }
        if ($json) {
            $this->header('Content-Type', 'application/json');
            return (string) json_encode(['words' => $text, 'reply' => $reply]);
        }
        return $this->ccReply($svc, $id, $text, $reply);
    }

    /**
     * The typed reply to $text ($asChange: taken as a change even when it asks; $asQuestion: asked even when it reads as a change):
     * [reply, whether it was an AI message (counted, kept, its cost said), the raw HTML of an "Apply this change" card or null].
     * @return array{0: array, 1: bool, 2: ?string}
     */
    private function assistReply(\App\Lib\Harvester\Service\RunService $svc, string $id, string $text, bool $asChange = false, bool $asQuestion = false): array
    {
        $R = \App\Lib\Harvester\Service\AssistReply::class;
        if ($text === '') { return [$R::command('none', 'Write what to change, or ask about this search, first.'), false, null]; }
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        [$cmd, $rest] = \App\Lib\Harvester\Service\AssistCommands::parse($text);
        if ($cmd !== '' || str_starts_with($text, '/')) {
            if ($cmd === 'help' || $cmd === '') {
                $valid = array_map(static fn(array $c): string => $c['slash'], \App\Lib\Harvester\Service\AssistCommands::valid($wb));
                return [$R::command('help', 'Commands, all free: ' . implode(', ', $valid) . '.'), false, null];
            }
            $why = \App\Lib\Harvester\Service\AssistCommands::why($cmd, $wb);
            if ($cmd === 'add' && $why === null && $rest === '') { $why = 'Name the column, e.g. /add Phone.'; }
            return [$R::command($cmd, $why ?? 'Use its button below.'), false, null];
        }
        if (mb_strlen($text) > 2000) { return [$R::refused('limit', 'Keep it to 2,000 characters. Your words are still in the box.'), false, null]; }
        if (is_array($wb['pending']['question'] ?? null) && ($wb['status'] ?? '') === 'waiting') {
            return [$R::command('question', count((array) ($wb['pending']['questions'] ?? [])) > 1 ? 'Answer the questions above first.' : 'Answer the question above first.'), false, null];
        }
        $assistant = \App\Lib\Harvester\Service\AssistantProvider::get();
        [$asks, $asQuestion] = [$assistant instanceof \App\Lib\Harvester\Assist\QuestionAssistant, $asQuestion && !$asChange];   // it answers questions only
        if ($assistant === null && !$asChange && ApplyChange::posted($_POST) === '' && ($asQuestion || (new \App\Lib\Harvester\Assist\QuestionText())->is($text))) {
            return [$R::question(), false, null];   // not counted, not kept, nothing charged
        }
        // The assistant reads it, its words checked first (one that answers questions only: a question, or words sent as one).
        $viaAssistant = $assistant !== null && ApplyChange::posted($_POST) === '' && !$asChange && (!$asks || $asQuestion || $assistant->takes($text));
        $replan = $svc->canReplan($id);

        // A message that uses AI: the limits first (spec 5.2), counted once (not again when "Apply this change" sends it again with
        // the person's choice; change_cards never asks so, so it always counts), then one of the server's places while it is answered.
        $limits = \App\Lib\Harvester\Service\AssistLimits::under(dirname(\App\Lib\Account\Edition::storageDir()));
        if ((ApplyChange::posted($_POST) === '' || \App\Lib\Harvester\Service\ChangeCards::on()) && ($why = $limits->take($id, $svc->getDataset($id)->workspaceId)) !== null) {
            return [$R::refused('limit', $why), false, null];
        }
        $lease = $limits->lease();
        if ($lease === null) { return [$R::refused('limit', \App\Lib\Harvester\Service\AssistLimits::BUSY), false, null]; }
        try {
            $checked = false;   // the words passed the funds and the content check in this request
            if ($viaAssistant) {
                if (($refused = $this->messageRefusal($svc, $id, $text, !$replan)) !== null) { return [$refused, false, null]; }
                $checked = true;
                $raw = $asks && $asQuestion ? $assistant->ask($svc->getDataset($id), $text, $wb, true) : $assistant->reply($svc->getDataset($id), $text, $wb);
                // Read as a change by the assistant, after the first run: the change path below takes it, one message one reply.
                $toChange = !$replan && !$asQuestion && ($raw[\App\Lib\Harvester\Assist\PlanDataAssistant::READ_AS] ?? null) === 'change'
                    && $svc->approvedPlan($id) !== null;
                $r = $toChange ? null : $R::clean($raw);
                if ($r !== null) { return [$r, true, null]; }
            }
            if ($replan) {
                // change_cards: a card of how it read the change, once searches can run (ChangeCardController; the words were checked above when the assistant's branch ran).
                if (\App\Lib\Harvester\Service\ChangeCards::on()) { return [ChangeCardController::of($svc)->propose($id, $text, $viaAssistant), true, null]; }
                if (mb_strlen($text) > 300) { return [$R::refused('limit', 'Before the first run a change can be 300 characters at most. Your words are still in the box.'), false, null]; }
                return [$this->replanReply($svc, $id, $text), true, null];
            }
            // After the first run: one reading decides the message's one handling (SteerAsk), unless it comes back with the choice
            // "Apply this change" asked for its note (the reading made it a note then).
            if (ApplyChange::posted($_POST) === '') {
                if (\App\Lib\Edition\Extensions::operations()->readinessRefuse('change ' . $id)) { return [$R::command('steer', self::aiUnavailableMessage('Steering')), false, null]; }
                if (!$checked && ($refused = $this->messageRefusal($svc, $id, $text, true)) !== null) { return [$refused, false, null]; }
                $to = (new \App\Lib\Harvester\Service\SteerAsk($svc))->take($id, $text, true);
                if ($to['to'] === 'reply') { return [$to['reply'], ($to['reply']['kind'] ?? '') !== 'refused', null]; }
                if ($to['to'] === \App\Lib\Harvester\Steering\SteerReader::QUESTION && !$asChange) {
                    if ($assistant === null) { return [$R::question(), true, null]; }
                    $answer = $assistant instanceof \App\Lib\Harvester\Assist\QuestionAssistant
                        ? $assistant->ask($svc->getDataset($id), $text, $wb, true) : $assistant->reply($svc->getDataset($id), $text, $wb);
                    if (($r = $R::clean($answer)) !== null) { return [$r, true, null]; }
                }
            }
            $take = $this->steerTake($svc, $id, $text);
            if ($take['ask'] !== null) { return [[], false, $take['ask']]; }
            return [$this->steerReply($svc, $id, $text, $take), true, null];
        } finally {
            $limits->release($lease);
        }
    }

    /**
     * Why a message that uses AI is refused before anything reads it, as its reply ($funds: the AI's funds first, once the search has
     * run), else null: the content check, or the AI's funds or budgets.
     */
    private function messageRefusal(\App\Lib\Harvester\Service\RunService $svc, string $id, string $text, bool $funds): ?array
    {
        $R = \App\Lib\Harvester\Service\AssistReply::class;
        $refused = null;
        if ($funds && ($refused = self::aiActionRefusal($svc, $id, $text)) !== null) { return $R::funds($refused); }
        $down = false;
        if (($policy = self::checkedNote($svc, $id, $text, $down, $refused)) !== null) { return $R::policy($policy); }
        if ($down) { return $R::refused('policy', \App\Lib\Harvester\Policy\RefusalCopy::unavailable()); }
        return $refused !== null ? $R::funds($refused) : null;
    }

    /** The plan made again with the change (replanWith, its content check first), as a typed reply. */
    private function replanReply(\App\Lib\Harvester\Service\RunService $svc, string $id, string $text): array
    {
        $R = \App\Lib\Harvester\Service\AssistReply::class;
        // The card as it is now, so the plan made with the change marks what changed when it is ready (PlanCardController::show).
        try {
            $wb = (new Workbook($svc))->snapshot($id)['state'];
            try { $plan = $svc->getPlan($id); } catch (\RuntimeException) { $plan = null; }
            $card = \App\Lib\Harvester\Service\PlanCard::build($svc->getDataset($id), $plan, $wb, $svc->steeringProfile($id));
            $svc->patchDataset($id, static fn(\App\Lib\Harvester\Domain\Dataset $d): array => ['stats' => array_replace($d->stats, ['plan_card_before' => ['lines' => $card['lines'], 'plan' => $card['planId']]])]);
        } catch (\Throwable $e) {
            error_log('SJ command center: the plan card before a change for ' . $id . ': ' . $e->getMessage());
        }
        try {
            $planned = $svc->replanWith($id, $text);
        } catch (\App\Lib\Harvester\Policy\ContentRefused $e) {
            return $R::policy($e);
        } catch (\App\Lib\Harvester\Policy\PolicyUnavailable) {
            return $R::refused('policy', \App\Lib\Harvester\Policy\RefusalCopy::unavailable());
        } catch (\App\Lib\Harvester\Service\AiActionRefused $e) {
            return $R::funds($e);
        }
        if (!$planned) {
            $take = $this->steerTake($svc, $id, $text);   // it ran meanwhile: the steering way
            return $this->steerReply($svc, $id, $text, $take);
        }
        return $R::planChanged([], 'Planning again with your change. The plan shows what changed when it is ready.');
    }

    /** What the steering path made of a note (steerTake), as a typed reply. */
    private function steerReply(\App\Lib\Harvester\Service\RunService $svc, string $id, string $text, array $take): array
    {
        $R = \App\Lib\Harvester\Service\AssistReply::class;
        if ($take['policy'] !== null) { return $R::policy($take['policy']); }
        if ($take['checkDown']) { return $R::refused('policy', \App\Lib\Harvester\Policy\RefusalCopy::unavailable()); }
        if ($take['funds'] !== null) { return $R::funds($take['funds']); }
        if ($take['aiDown']) { return $R::command('steer', self::aiUnavailableMessage('Steering')); }
        if ($take['applyErr'] !== '') { return $R::command('steer', $this->datasetError($take['applyErr'])); }
        if (!$take['saved']) { return $R::command('steer', "Couldn't save that. Try again."); }
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        $applied = $take['applied'];
        if (str_starts_with($applied, 'Started over')) { return $R::command('restart', $applied); }
        $said = $applied !== '' ? 'Applied to this run. ' . $applied : self::noteSavedSaid($wb);
        $noteId = '';
        foreach (array_reverse($svc->steeringNotes($id)) as $n) { if (trim((string) $n['text']) === trim($text)) { $noteId = (string) ($n['id'] ?? ''); break; } }
        return $R::note($applied !== '' ? 'applied_to_run' : 'saved_for_next_run', $noteId, trim($said . ($take['dropped'] !== '' ? ' ' . $take['dropped'] : '')));
    }

    /**
     * A message that used AI, taken: what its AI cost (its action's and its content check's lines since $since; an
     * answer says its own), kept on the search's log with the reply (AssistLog), and its cost on the reply (decision 12).
     */
    private function assistKept(\App\Lib\Harvester\Service\RunService $svc, string $id, string $text, array $reply, string $since, int $ms): array
    {
        $usd = 0.0;
        try {
            $usd = \App\Lib\Harvester\Service\AssistLog::aiUsdSince($svc->cost('dataset', $id)->entries, $since);
        } catch (\Throwable $e) {
            error_log('SJ command center: the cost of a message on ' . $id . ': ' . $e->getMessage());
        }
        $svc->noteAssist($id, $text, $reply, $usd, $ms);
        return $reply + ['cost' => \App\Lib\Harvester\Service\AssistLog::said($usd)];
    }

    /** The person's words and the reply, for the feed (_cc_reply), with the state's regions out of band. */
    private function ccReply(\App\Lib\Harvester\Service\RunService $svc, string $id, string $text, array $reply): string
    {
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        $out = $this->replyHtml($id, $text, $reply, $wb, true);
        foreach (['toolbar', 'strip', 'ready', 'chips', 'ccpill', 'spend', 'notes', 'steern', 'leave'] as $region) {
            $out .= (string) $this->renderPartial('_state', ['wb' => $wb, 'region' => $region, 'forceOob' => true], false);
        }
        return $out;
    }

    /** One exchange of the feed (_cc_reply, which escapes the words itself), a proposal's card made for it (ProposalCard::forReply). */
    private function replyHtml(string $id, string $words, array $reply, array $wb, bool $live): string
    {
        return self::view('_cc_reply', ['words' => $words, 'reply' => $reply, 'card' => \App\Lib\Harvester\Service\ProposalCard::forReply($id, $reply),
            'datasetId' => $id, 'wb' => $wb, 'live' => $live]);
    }

    /** What a saved note does (SearchCopy::noteSaved), naming the run that uses it while one goes on. @param array<string, mixed> $wb the state */
    private static function noteSavedSaid(array $wb): string
    {
        $going = $wb['status'] === 'running' && ($wb['run'] ?? null) !== null && (int) $wb['run'] < (int) $wb['nextRun'];
        return $going ? \App\Lib\Harvester\Service\SearchCopy::noteSaved((int) $wb['run'], (int) $wb['nextRun']) : \App\Lib\Harvester\Service\SearchCopy::noteSaved();
    }

    /**
     * The composer's answer once a note is saved, in plain words (spec P2): what the note affects, and which run uses it
     * while one goes on (noteSavedSaid), or what the choice made of it while a run went on ($applied: "Applied to this run"
     * and the rows it cut, or the start over), and, out of band, the state's regions that name the notes: "Your notes"
     * with the note in it, waiting, the count on the Steer button, the commands (Your notes), and Find more or the
     * plan-ready card, which say the next run uses it.
     */
    private function noteSaved(\App\Lib\Harvester\Service\RunService $svc, string $id, string $applied, string $dropped = ''): string
    {
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        $said = match (true) {
            $applied === '' => self::noteSavedSaid($wb),
            str_starts_with($applied, 'Started over') => $applied,
            default => 'Applied to this run. ' . $applied,
        };
        // The note's rules that name no column of the search, said with it (SteeringProfile::droppedSaid).
        $also = $dropped !== '' ? ' ' . htmlspecialchars($dropped, ENT_QUOTES, 'UTF-8') : '';
        $out = '<span class="msg ok bare" role="status" data-cmp-ok>' . htmlspecialchars($said, ENT_QUOTES, 'UTF-8') . $also . '</span>';
        foreach (['notes', 'steern', 'strip', 'zero', 'ready', 'chips', 'spend', 'leave'] as $region) {
            $out .= (string) $this->renderPartial('_state', ['wb' => $wb, 'region' => $region, 'forceOob' => true], false);
        }
        return $out;
    }

    /** Decision notices a person may dismiss for good (OK), and the element each one is on the workbook. */
    private const DISMISSABLE = ['adjusted' => 'wb-adjusted', 'leads' => 'wb-leads', 'feas' => 'wb-feas', 'steering' => 'wb-steering-said', 'relearned' => 'wb-relearned'];

    /**
     * POST /datasets/{id}/notices/dismiss (key): an informational notice on the workbook (unconfirmed leads, the
     * competitor-research warning, the steering read again) is hidden for good for this search, on any device
     * (Dataset::$output['dismissed']). HTMX: the hidden element.
     *
     * The rules the self-check adjusted ask for no OK any more (AdjustedRules): an OK posted by a page from before
     * ("adjusted:...") is taken and does nothing, its element hidden.
     */
    public function dismissNotice(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $key = (string) ($_POST['key'] ?? '');
        $kind = explode(':', $key, 2)[0];
        if (!isset(self::DISMISSABLE[$kind]) || mb_strlen($key) > 80 || preg_match('/^[a-z]+(:[A-Za-z0-9_-]*){0,2}$/', $key) !== 1) {
            http_response_code(400);
            return 'Unknown notice';
        }
        if ($kind !== 'adjusted') {
            $svc->patchDataset($id, static fn($ds): array => ['output' => array_replace($ds->output,
                ['dismissed' => array_values(array_unique(array_merge(array_map('strval', (array) ($ds->output['dismissed'] ?? [])), [$key])))])]);
        }
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id));
        }
        http_response_code(200);
        return '<div id="' . self::DISMISSABLE[$kind] . '" hidden></div>';
    }

    /**
     * The feed's "Suggested for run N" card (parked: change_cards or strategy_approval): POST accept[] and skip[], each a
     * proposal id from the workbook state's `proposals` or "all". An accepted change applies now, a skipped one never does;
     * the state regions come back (htmx), a redirect otherwise. Not found while both switches are off.
     */
    public function answerProposals(string $id): string
    {
        return $this->aChange($id, fn(): string => $this->answerProposalsNow($id));
    }

    /** answerProposals, once it may go on (InFlightGuard). */
    private function answerProposalsNow(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        if (!\App\Lib\Harvester\Service\StrategyProposals::betweenRuns()) {
            http_response_code(404);
            return 'Not found';
        }
        $ids = static fn($v): array => array_values(array_filter(array_map(static fn($x): string => is_scalar($x) ? trim((string) $x) : '', (array) $v),
            static fn(string $x): bool => $x === 'all' || preg_match('/^[0-9a-f]{12}$/', $x) === 1));
        $accept = $ids($_POST['accept'] ?? []);
        $skip = $ids($_POST['skip'] ?? []);
        try {
            $svc->answerProposals($id, in_array('all', $accept, true) ? ['all'] : $accept, in_array('all', $skip, true) ? ['all'] : $skip);
        } catch (\Throwable $e) {
            error_log('SJ answering the proposals failed for ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
        }
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id));
        }
        http_response_code(200);
        return $this->stateRegions($svc, $id);
    }

    /**
     * A reconsideration suggestion's card (parked: reconsider_cards): POST /datasets/{id}/suggestions/{sid}/{answer}, the answer
     * accept, reject or undo (Engine\Run\Suggestions::answer). Nothing applies now: an accepted one is taken at the start of the
     * next round, of this run or the next. The state regions come back (htmx), a redirect otherwise. Not found while the switch
     * is off, or for an answer or id of another form.
     */
    public function answerSuggestion(string $id, string $sid, string $answer): string
    {
        return $this->aChange($id, fn(): string => $this->answerSuggestionNow($id, $sid, $answer));
    }

    /** answerSuggestion, once it may go on (InFlightGuard). */
    private function answerSuggestionNow(string $id, string $sid, string $answer): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        if (!\App\Lib\Engine\Run\Suggestions::on() || !in_array($answer, \App\Lib\Engine\Run\Suggestions::ANSWERS, true) || preg_match('/^[0-9a-f]{12}$/', $sid) !== 1) {
            http_response_code(404);
            return 'Not found';
        }
        try {
            $svc->answerSuggestion($id, $sid, $answer);
        } catch (\Throwable $e) {
            error_log('SJ answering suggestion ' . $sid . ' of ' . $id . ' failed: ' . $e::class . ': ' . $e->getMessage());
        }
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id));
        }
        http_response_code(200);
        return $this->stateRegions($svc, $id);
    }

    /**
     * POST /datasets/{id}/adjustments/undo: take back the rules the self-check adjusted after the search's first run (the
     * plan card's Undo, Setup's). HTMX gets the state regions and the plan card saying they were undone; otherwise 302 back.
     */
    public function undoAdjustments(string $id): string
    {
        return $this->aChange($id, fn(): string => $this->undoAdjustmentsNow($id));
    }

    /** undoAdjustments, once it may go on (InFlightGuard). */
    private function undoAdjustmentsNow(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        try {
            $svc->undoSelfCheck($id);
        } catch (\Throwable $e) {
            error_log('SJ undo of the self-check failed for ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
        }
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id));
        }
        http_response_code(200);
        // The plan card the Undo was pressed on comes back with it, saying they were undone (out of band, where it is).
        return $this->stateRegions($svc, $id) . PlanCardController::inline($svc, $id, true);
    }

    /** The `_state` partial for every region, from fresh server state. */
    private function stateRegions(\App\Lib\Harvester\Service\RunService $svc, string $id): string
    {
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        return (string) $this->renderPartial('_state', ['wb' => $wb, 'region' => 'all'], false);
    }

    /** The reviewer's latest suggestion, one sentence ('' when there is none). */
    private function reviewerLine(\App\Lib\Harvester\Service\RunService $svc, string $id): string
    {
        try { return Workbook::reviewerLine($svc->storedReview($id)); } catch (\RuntimeException $e) { return ''; }
    }

    /** 404 unless $id is well-formed and names an existing dataset. */
    /** $action as a change to search $id (InFlightGuard: one at a time), the search checked first (404). */
    private function aChange(string $id, \Closure $action, string $kind = \App\Lib\Harvester\Service\InFlight::KIND_CHANGE): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        // Every save that can carry Stop and start over comes through here: one posted without its second OK saves nothing.
        if (ApplyChange::unconfirmedRestart($_POST)) { return $this->staleRestart($id); }
        return $this->oneChange($svc, $id, $action, $kind);
    }

    private function requireDataset(\App\Lib\Harvester\Service\RunService $svc, string $id): void
    {
        if (!preg_match(self::ID_PATTERN, $id)) {
            throw new NotFoundException('Dataset not found');
        }
        try {
            $svc->getDataset($id);
        } catch (\RuntimeException $e) {
            throw new NotFoundException('Dataset not found');
        }
    }

    /** A refusal of the content check as an ?err= code (datasetError): refused_<category>, or refused. */
    private static function refusedCode(\App\Lib\Harvester\Policy\ContentRefused $e): string
    {
        if ($e->tooLong()) { return 'too_long_' . $e->limit; }
        return $e->category() !== '' ? 'refused_' . $e->category() : 'refused';
    }

    /**
     * A steering note checked against the usage policy before anything is asked or changed (RunService::checkNote): the
     * refusal, or null when it may go on; $down is set when the check could not decide (nothing changes either).
     */
    private static function checkedNote(\App\Lib\Harvester\Service\RunService $svc, string $id, string $note, bool &$down, ?\App\Lib\Harvester\Service\AiActionRefused &$funds = null): ?\App\Lib\Harvester\Policy\ContentRefused
    {
        try {
            $svc->checkNote($id, $note);
            return null;
        } catch (\App\Lib\Harvester\Policy\ContentRefused $e) {
            return $e;
        } catch (\App\Lib\Harvester\Policy\PolicyUnavailable) {
            $down = true;
            return null;
        } catch (\App\Lib\Harvester\Service\AiActionRefused $e) {
            $funds = $e;   // the check's own AI could not be paid for: nothing asked
            return null;
        }
    }

    /** Map an ?err= code to a friendly banner message (empty = no banner): DatasetErrors. */
    private function datasetError(string $code): string { return DatasetErrors::of($code); }

    /**
     * Monthly LLM budget gate. Returns true if the workspace's month-to-date LLM spend has
     * reached the configured budget (0 = no budget → never blocks). Used to pause NEW runs;
     * within-run spend is bounded separately by the per-run LLM cap.
     */
    private function llmBudgetReached(\App\Lib\Harvester\Service\RunService $svc): bool
    {
        return $this->llmBudget($svc)->workspaceReached($this->resolveWorkspace()->id);
    }

    /**
     * Per-project LLM budget gate. Returns true if THIS dataset's month-to-date LLM spend has
     * reached its own cap (budget.llm_budget_monthly_usd; 0 = none). Independent of the
     * workspace-wide gate — a dataset can be paused while others keep running.
     */
    private function datasetLlmBudgetReached(\App\Lib\Harvester\Service\RunService $svc, string $id): bool
    {
        return $this->llmBudget($svc)->datasetReached($id);
    }

    private function llmBudget(\App\Lib\Harvester\Service\RunService $svc): \App\Lib\Harvester\Service\LlmBudget
    {
        return $svc->llmBudgetFor(new \App\Lib\Settings\SettingsStore());
    }

    /**
     * Run-state flags for a dataset, used to gate the UI:
     *  - active:  a run is in progress (running/queued) → Setup edits apply from the
     *             next pass.
     *  - hasRuns: the dataset has had at least one run → identity fields (objective)
     *             are locked, since changing what it collects mid-stream is incoherent.
     *
     * @return array{active:bool, hasRuns:bool}
     */
    private function runState(\App\Lib\Harvester\Service\RunService $svc, string $id): array
    {
        $svc->reapStaleRuns($id);   // unstick runs whose process died (no daemon needed)
        $runs   = $svc->runs($id);
        $active = false;
        foreach ($runs as $r) {
            if (in_array((string) ($r->toArray()['status'] ?? ''), ['running', 'queued'], true)) {
                $active = true;
                break;
            }
        }
        return ['active' => $active, 'hasRuns' => $runs !== []];
    }

    /**
     * GET|POST /datasets/{id}/export?format=csv|xlsx|tsv[&complete=1][&rows=all]: the rows as a download
     * (csv, xlsx) or plain text for the Copy all button (tsv). Cut rows are never included; the
     * confirmed rows only unless rows=all, which adds the partly confirmed ones and a "confirmed"
     * column (yes, or partly: what is not confirmed); complete=1 keeps only rows with a value in every column. All formats end with
     * source_host and source_url. While the search plans, or when the export would hold no row,
     * nothing goes out (RowsOut): 409 and the words, a browser following the link back to the search.
     */
    /**
     * The export's file name: the search's name in plain ASCII words joined by hyphens (at most 60
     * characters), so a download folder reads "tech-conferences-in-europe-in-2027.csv"; the search id
     * when the name gives nothing usable. Header-safe either way.
     */
    public static function exportFileName(?object $ds, string $id): string
    {
        return \App\Lib\Harvester\Service\SearchCopy::exportFileName($ds, $id);
    }

    /** For the admin pages (hosted): a search's rows exported from the app (Edition\Pages::productEvent). */
    private static function exported(\App\Lib\Harvester\Service\RunService $svc, string $id, string $format): void
    {
        \App\Lib\Edition\Extensions::pages()->productEvent('export', ['ws' => $svc->getDataset($id)->workspaceId, 'dataset' => $id, 'format' => $format, 'via' => 'ui']);
    }

    /** For the admin pages (hosted): a new search's questions answered, the rest left to their best guess. */
    private static function questionsAnswered(\App\Lib\Harvester\Service\RunService $svc, string $id, int $answered, int $guesses): void
    {
        \App\Lib\Edition\Extensions::pages()->productEvent('questions', ['ws' => $svc->getDataset($id)->workspaceId, 'dataset' => $id, 'answered' => $answered, 'guesses' => max(0, $guesses)]);
    }

    /**
     * The download-token cookie for an export answer: sj_dl=<token>, Path=/, SameSite=Lax, a minute,
     * readable by the page (not HttpOnly: sj.js watches for it), Secure over https. Null unless the
     * token is 8 to 32 letters and digits.
     */
    public static function downloadCookie(string $token): ?string
    {
        if (preg_match('/^[A-Za-z0-9]{8,32}$/', $token) !== 1) { return null; }
        $https = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
            || \App\Lib\Production\AppMode::isProduction();   // production is served over https only
        return 'sj_dl=' . $token . '; Max-Age=60; Path=/; SameSite=Lax' . ($https ? '; Secure' : '');
    }

    public function export(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);   // also enforces ID_PATTERN, so $id is header-safe

        $format   = strtolower((string) ($_GET['format'] ?? $_POST['format'] ?? 'csv'));
        $complete = (string) ($_GET['complete'] ?? $_POST['complete'] ?? '') === '1';
        // Confirmed rows by default; rows=all adds the partly confirmed ones and a "confirmed" column (RowConfirmation).
        $all = (string) ($_GET['rows'] ?? $_POST['rows'] ?? '') === 'all';
        if (!in_array($format, ['csv', 'xlsx', 'tsv'], true)) {
            http_response_code(400);
            return 'Unknown export format';
        }
        // Nothing goes out while the search plans, and never an empty file (RowsOut): 409 and the words.
        $why = \App\Lib\Harvester\Service\RowsOut::refusal($svc, $id, fn(): int => count($svc->exportRows($id, $complete, $all)));
        if ($why !== '') { return $this->rowsOutRefused($id, $why); }

        if ($format === 'tsv') {
            $table = $svc->exportTable($id, $complete, $all);
            $cell  = static fn(string $v): string => preg_replace('/[\t\r\n]+/', ' ', \App\Lib\Harvester\CellSafety::cell($v)) ?? '';
            $lines = [implode("\t", array_map($cell, $table['header']))];
            foreach ($table['rows'] as $row) { $lines[] = implode("\t", array_map($cell, $row)); }
            $text = implode("\n", $lines) . "\n";
            self::exported($svc, $id, 'tsv');
            http_response_code(200);
            $this->header('Content-Type', 'text/plain; charset=utf-8');
            $this->header('Content-Length', (string) strlen($text));
            return $text;
        }

        if ($format === 'xlsx' && !\App\Lib\Harvester\XlsxWriter::available()) {
            http_response_code(503);
            $this->header('Content-Type', 'text/plain; charset=utf-8');
            return "Excel export isn't available on this server (the PHP zip extension is missing). Export CSV instead.";
        }

        $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'scourjet_export_' . bin2hex(random_bytes(8)) . '.' . $format;
        try {
            if ($format === 'xlsx') {
                $table = $svc->exportTable($id, $complete, $all);
                \App\Lib\Harvester\XlsxWriter::write($table['header'], $table['rows'], $tmpPath, (array) ($table['options'] ?? []));
                $ok = true;
            } else {
                $ok = $svc->export($id, 'csv', ['path' => $tmpPath, 'completeOnly' => $complete, 'all' => $all])['ok'];
            }
            if (!$ok || !file_exists($tmpPath)) {
                http_response_code(500);
                return 'Export failed';
            }
            $body = (string) file_get_contents($tmpPath);
        } catch (\RuntimeException $e) {
            http_response_code(500);
            return 'Export failed';
        } finally {
            @unlink($tmpPath);
        }

        http_response_code(200);
        $this->header('Content-Type', $format === 'xlsx'
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=utf-8');
        $file = self::exportFileName($svc->getDataset($id), $id) . '.' . $format;
        self::exported($svc, $id, $format);
        // A native browser download (a plain link, no script): attachment with both filename forms
        // (RFC 6266 / 5987), never cached, never sniffed into something the browser shows.
        $this->header('Content-Disposition', 'attachment; filename="' . $file . '"; filename*=UTF-8\'\'' . rawurlencode($file));
        $this->header('Content-Length', (string) strlen($body));
        $this->header('Cache-Control', 'no-store');
        $this->header('X-Content-Type-Options', 'nosniff');
        // The page's busy state ends when this cookie appears (sj.js polls it): the link carries
        // dl=<token>, the answer sets sj_dl=<token> for a minute. Only a plain token is echoed.
        if (($cookie = self::downloadCookie((string) ($_GET['dl'] ?? $_POST['dl'] ?? ''))) !== null) {
            $this->header('Set-Cookie', $cookie);
        }

        return $body;
    }

    /**
     * POST /datasets/{id}/settings: the Setup tab's What (name, objective), Limits and Behaviour
     * (enrichment, schedule, provider routing) groups. Only the posted fields change;
     * the budget is merged so keys this form doesn't know survive. Saving is allowed while a
     * pass runs: limits are the dataset's saved budget, which the next run reads (SearchLoop),
     * so the active pass never changes under the user. The objective is fixed after the first run.
     *
     * HTMX: the Setup pane (inline errors, or a toast on success). Otherwise: 302 to the sheet.
     */
    public function updateSettings(string $id): string
    {
        return $this->aChange($id, fn(): string => $this->updateSettingsNow($id));
    }

    /** updateSettings, once it may go on (InFlightGuard). */
    private function updateSettingsNow(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $ds = $svc->getDataset($id);
        $hasRuns = $this->runState($svc, $id)['hasRuns'];

        // Validation: branded inline errors. The name is checked only when it is posted.
        $errors = [];
        if (isset($_POST['name']) && trim((string) $_POST['name']) === '') {
            $errors['name'] = 'Name cannot be empty.';
        }
        // The search's monthly AI cap: dollars and cents (Dollars::limit), never more than two decimals.
        $llmCap = is_array($_POST['budget'] ?? null) ? ($_POST['budget']['llm_budget_monthly_usd'] ?? null) : null;
        if ($llmCap !== null && \App\Lib\Account\Dollars::limit($llmCap) === null) {
            $errors['llm_budget_monthly_usd'] = 'Give an amount in dollars, like 2 or 0.35. 0 means no cap.';
        }
        if ($errors) {
            if (!$this->isHtmx()) {
                return $this->redirectTo('/datasets/' . rawurlencode($id) . '?err=settings#details=setup');
            }
            http_response_code(200);
            return $this->setupPane($svc, $id, ['errors' => $errors, 'posted' => $this->mergePostIntoDataset($ds->toArray(), $_POST),
                'editing' => is_scalar($_POST['group'] ?? null) ? (string) $_POST['group'] : '']);
        }

        $patch = [];
        $name = trim((string) ($_POST['name'] ?? ''));
        if ($name !== '') { $patch['name'] = $name; }
        // The objective says what the rows are; once the search has run it stays as it is.
        if (isset($_POST['objective']) && !$hasRuns) {
            $patch['objective'] = trim((string) $_POST['objective']);
        }

        if (isset($_POST['budget']) && is_array($_POST['budget'])) {
            $patch['budget'] = $this->mergeBudget($ds->budget, $_POST['budget']);
        }

        // Schedule: cadence and time. "Skip a repeat when nothing changed" (skip_no_drift) is not offered: no repeat reads it,
        // so a search's stored value stays as it was and a posted one changes nothing.
        if (isset($_POST['schedule'])) {
            $s = (array) $_POST['schedule'];
            $patch['schedule'] = [
                'enabled'       => !empty($s['enabled']),
                'frequency'     => in_array($s['frequency'] ?? '', ['daily', 'weekly', 'monthly'], true) ? $s['frequency'] : 'weekly',
                'time'          => preg_match('/^\d{2}:\d{2}$/', (string) ($s['time'] ?? '')) ? $s['time'] : '09:00',
                'skip_no_drift' => !empty($ds->schedule['skip_no_drift']),
            ];
        }

        // Delivery (sending each finished run's rows to a webhook) is not offered: nothing sends them yet. A post that
        // carries `delivery` changes nothing, so a search's stored delivery stays exactly as it was.

        // Enrichment rides on `sources` so it flows into JobConfig; merge to lose nothing.
        if (isset($_POST['enrich'])) {
            $patch['sources'] = array_replace($ds->sources, ['enrich' => (string) $_POST['enrich'] === 'off' ? 'off' : 'auto']);
        }


        // Duplicates: "Treat the same name as one row" makes the name column the user's own key (it
        // then merges on its own); "Let ScourJet decide" puts back the default key it replaced.
        $outputMerge = [];
        $rule = is_scalar($_POST['dedup_rule'] ?? null) ? (string) $_POST['dedup_rule'] : '';
        $identity = \App\Lib\Harvester\Entity\Normalizer::identityFieldName($ds->schema);
        if ($rule === 'name' && $identity !== null) {
            $patch['dedupKey'] = [$identity];
            $patch['dedupKeyUserSet'] = true;
            if (!$ds->dedupKeyUserSet) { $outputMerge['dedup_default'] = array_values($ds->dedupKey); }
        } elseif ($rule === 'default') {
            $patch['dedupKey'] = array_values(array_map('strval', (array) ($ds->output['dedup_default'] ?? [])));
            $patch['dedupKeyUserSet'] = false;
        }
        // Use of the data (the parked data_api_terms): how the rows will be used, read against each data API's own terms by the
        // next plan and pass (Engine\DataApi\DataUse); merged over the output as it is under the lock (below).
        if (isset($_POST['data_use']) && is_scalar($_POST['data_use'])) {
            $outputMerge[\App\Lib\Engine\DataApi\DataUse::KEY] = \App\Lib\Engine\DataApi\DataUse::valid((string) $_POST['data_use']);
            $patch['output'] = $ds->output;
        }

        // While a pass runs, a change it reads asks how to apply it (Apply this change); the name
        // and the schedule are not read by a pass and save as they always did.
        $changedLimits = isset($patch['budget']) ? $this->changedLimits($svc, $ds, $patch['budget']) : [];
        $kind = match (true) {
            $changedLimits !== [] => 'limits',
            isset($patch['sources']['enrich']) && $patch['sources']['enrich'] !== (string) ($ds->sources['enrich'] ?? 'auto') => 'reading',
            isset($patch['providers']) && $patch['providers'] !== $ds->providers => 'providers',
            isset($patch['dedupKey']) && ($patch['dedupKey'] !== array_values($ds->dedupKey) || $patch['dedupKeyUserSet'] !== $ds->dedupKeyUserSet) => 'dedup',
            default => null,
        };
        if ($kind !== null && ($ask = $this->askApply($svc, $id, $kind)) !== null) { return $ask; }

        $saved = false;
        if ($patch !== []) {
            try {
                // Re-read under the lock: `sources` keeps whatever else changed since the form loaded.
                $svc->patchDataset($id, static function ($fresh) use ($patch, $outputMerge): array {
                    if (isset($patch['sources']['enrich'])) {
                        $patch['sources'] = array_replace($fresh->sources, ['enrich' => $patch['sources']['enrich']]);
                    }
                    if ($outputMerge !== []) { $patch['output'] = array_replace($fresh->output, $outputMerge); }
                    return $patch;
                });
                $saved = true;
            } catch (\App\Lib\Harvester\Policy\ContentRefused | \App\Lib\Harvester\Policy\PolicyUnavailable | \App\Lib\Harvester\Service\AiActionRefused $e) {
                // The usage policy refuses the new request (or the check could not decide): nothing is saved; said on the field.
                if (!$this->isHtmx()) {
                    return $this->redirectTo('/datasets/' . rawurlencode($id) . '?err=' . ($e instanceof \App\Lib\Harvester\Policy\ContentRefused ? self::refusedCode($e) : 'policy_unavailable') . '#details=setup');
                }
                http_response_code(200);
                return $this->setupPane($svc, $id, ['errors' => ['objective' => self::refusalField($e)],
                    'posted' => $this->mergePostIntoDataset($ds->toArray(), $_POST), 'editing' => is_scalar($_POST['group'] ?? null) ? (string) $_POST['group'] : '']);
            } catch (\RuntimeException $e) {
                error_log('SJ settings save failed for ' . $id . ': ' . $e->getMessage());
            }
        }

        $applyErr = '';
        $applied = $saved && $kind !== null ? $this->applyChoice($svc, $id, $kind, ['limits' => array_values(array_filter(array_map(
            [\App\Lib\Harvester\Service\SearchLoop::class, 'limitOf'], $changedLimits)))], $applyErr) : '';
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id) . ($applyErr !== '' ? '?err=' . $applyErr : '') . '#details=setup');
        }
        http_response_code(200);
        if ($applyErr !== '') { $this->toast($this->datasetError($applyErr), 'error'); }
        elseif ($saved) { $this->toast($applied !== '' ? $applied : 'Setup saved.'); }
        if ($saved) { $this->reviewFollows($svc, $id); }
        return $this->setupPane($svc, $id, ['saved' => (string) ($_POST['group'] ?? '')]);
    }

    /**
     * The Limits a save changes, as budget keys: each posted value against the one the form showed
     * (the saved budget, else what the search uses now, as _setup_limits shows it), so saving the
     * form untouched changes nothing.
     *
     * @param array<string,mixed> $budget the merged budget about to be saved
     * @return list<string>
     */
    private function changedLimits(\App\Lib\Harvester\Service\RunService $svc, \App\Lib\Harvester\Domain\Dataset $ds, array $budget): array
    {
        $limits = $ds->search !== [] ? \App\Lib\Harvester\Domain\SearchState::fromArray($ds->search)->limits : \App\Lib\Harvester\Domain\SearchState::defaultLimits();
        $shownDefault = ['max_rows' => $limits['max_rows'], 'max_credits' => $limits['max_credits'],
            'max_seconds' => $limits['max_seconds'], 'ask_credits' => $limits['ask_credits'],
            'plateau_tolerance_pct' => 30, 'cache_ttl_days' => $svc->pageCacheTtlDays(), 'max_credits_monthly' => 0, 'llm_budget_monthly_usd' => 0];
        $posted = (array) ($_POST['budget'] ?? []);
        $posted += array_filter(['max_seconds' => $posted['time_limit'] ?? null,
            'max_credits' => $posted['credits'] ?? null, 'ask_credits' => $posted['credits'] ?? null], static fn($v): bool => $v !== null);
        $out = [];
        foreach ($shownDefault as $k => $default) {
            if (!array_key_exists($k, $budget) || !array_key_exists($k, $posted)) { continue; }   // only the fields the form sent
            if ($k === 'max_seconds') {
                // The run's time limit as the search reads it (TimeLimit: an unset one is the default); mergeBudget saves it only changed.
                if (\App\Lib\Harvester\Domain\TimeLimit::ofBudget($budget) !== \App\Lib\Harvester\Domain\TimeLimit::ofBudget($ds->budget)) { $out[] = $k; }
                continue;
            }
            $was = $ds->budget[$k] ?? null;
            $shown = is_numeric($was) && ($was > 0 || in_array($k, ['max_credits_monthly', 'llm_budget_monthly_usd'], true)) ? (float) $was : (float) $default;
            if (abs((float) $budget[$k] - $shown) > 0.0001) { $out[] = $k; }
        }
        // No limit on rows or credits, ticked or unticked (SearchState::NO_ROW_LIMIT, NO_CREDIT_LIMIT).
        foreach ([\App\Lib\Harvester\Domain\SearchState::NO_ROW_LIMIT, \App\Lib\Harvester\Domain\SearchState::NO_CREDIT_LIMIT] as $k) {
            if (array_key_exists($k, $posted) && !empty($budget[$k]) !== !empty($ds->budget[$k])) { $out[] = $k; }
        }
        return $out;
    }

    /**
     * The posted Limits merged over the saved budget. Hard caps are at least 1; monthly caps
     * accept 0 (none). Minutes and hours in the form are seconds on the budget.
     */
    private function mergeBudget(array $budget, array $post): array
    {
        $was = $budget;
        // The figures as the form shows them ("10,000"): their digits, as the home form reads its own (SearchesController::create).
        foreach (['max_rows', 'max_credits', 'ask_credits', 'credits', 'max_credits_monthly', 'plateau_tolerance_pct', 'cache_ttl_days'] as $k) {
            if (isset($post[$k]) && is_scalar($post[$k])) { $post[$k] = (int) preg_replace('/[^\d]/', '', (string) $post[$k]); }
        }
        foreach (['max_rows', 'max_credits', 'ask_credits'] as $k) {
            if (isset($post[$k]) && is_scalar($post[$k])) { $budget[$k] = max(1, (int) $post[$k]); }
        }
        // Setup's one Credits field: the search's budget, where it asks before going on, and its cap with it.
        if (isset($post['credits']) && is_scalar($post['credits'])) {
            $budget['max_credits'] = $budget['ask_credits'] = max(1, (int) $post['credits']);
        }
        // The credit cap is never below "Ask me past" (SearchLoop::budgeted: the search asks there, never ends short of it). The
        // one the person changed wins: a cap lowered under it brings "Ask me past" down with it; otherwise the cap rises to it.
        $defaults = \App\Lib\Harvester\Domain\SearchState::defaultLimits();
        $max = (int) ($budget['max_credits'] ?? $defaults['max_credits']);
        $ask = (int) ($budget['ask_credits'] ?? $defaults['ask_credits']);
        if ($ask > $max) {
            $capLowered = (int) ($was['max_credits'] ?? $defaults['max_credits']) !== $max && (int) ($was['ask_credits'] ?? $defaults['ask_credits']) === $ask;
            if ($capLowered) { $budget['ask_credits'] = $max; } else { $budget['max_credits'] = $ask; }
        }
        // No limit on rows, on credits (SearchState::NO_ROW_LIMIT, NO_CREDIT_LIMIT: the form sends 0 unticked, 1 ticked). The
        // figure stays saved under it, so unticking it brings the last one back.
        foreach ([\App\Lib\Harvester\Domain\SearchState::NO_ROW_LIMIT, \App\Lib\Harvester\Domain\SearchState::NO_CREDIT_LIMIT] as $k) {
            if (!isset($post[$k]) || !is_scalar($post[$k])) { continue; }
            if ((string) $post[$k] === '1') { $budget[$k] = true; } else { unset($budget[$k]); }
        }
        if (isset($post['max_credits_monthly']) && is_scalar($post['max_credits_monthly'])) {
            $budget['max_credits_monthly'] = max(0, (int) $post['max_credits_monthly']);
        }
        // This search's monthly LLM cap (USD, 0 = none): gates its runs independently of the workspace's.
        if (isset($post['llm_budget_monthly_usd']) && ($cap = \App\Lib\Account\Dollars::limit($post['llm_budget_monthly_usd'])) !== null) {
            $budget['llm_budget_monthly_usd'] = (float) $cap;
        }
        // Plateau tolerance (%): end a pass once this share of planned seeds finds nothing new.
        if (isset($post['plateau_tolerance_pct']) && is_scalar($post['plateau_tolerance_pct'])) {
            $budget['plateau_tolerance_pct'] = max(1, min(100, (int) $post['plateau_tolerance_pct']));
        }
        // Freshness of saved pages (days): a page saved more recently is read from the copy. Hosted, at most the days after
        // which a saved page is deleted (PageRetention).
        if (isset($post['cache_ttl_days']) && is_scalar($post['cache_ttl_days'])) {
            $budget['cache_ttl_days'] = max(1, min(self::pageRetention()->maxSetting(), (int) $post['cache_ttl_days']));
        }
        // The run's time limit ("Time limit": a whole number in minutes or hours, from a minute to 72 hours). Saved only when it
        // differs from what the form showed, so a search that set none keeps the default (TimeLimit) when the form is saved untouched.
        if (isset($post['time_limit']) && is_scalar($post['time_limit'])) {
            $seconds = \App\Lib\Harvester\Domain\TimeLimit::fromForm($post['time_limit'], $post['time_unit'] ?? 'min');
            [$n, $unit] = \App\Lib\Harvester\Domain\TimeLimit::formValue(\App\Lib\Harvester\Domain\TimeLimit::ofBudget($budget));
            if ($seconds !== null && $seconds !== \App\Lib\Harvester\Domain\TimeLimit::fromForm($n, $unit)) {
                $budget = \App\Lib\Harvester\Domain\TimeLimit::onBudget($budget, $seconds);
            }
        }
        return $budget;
    }

    /** Fire the layout's toast from an HTMX response. */
    private function toast(string $message, string $type = 'success'): void
    {
        $this->trigger('sj:toast', ['message' => $message, 'type' => $type]);
    }

    /** @var array<string, mixed> the events of this answer's HX-Trigger, by name */
    private array $hxTriggers = [];

    /** An event for the page (HX-Trigger), beside any other this answer fires; a later one of the same name replaces it. */
    private function trigger(string $event, mixed $detail = true): void
    {
        $this->hxTriggers[$event] = $detail;
        $this->header('HX-Trigger', (string) json_encode($this->hxTriggers));
    }

    /**
     * After a column or Setup change saved while a plan waits for review: its estimate is made again (SearchLoop::repriceReview,
     * nothing when none waits) and the page draws its feed again (sj:feed-stale, cc.js), so the plan card's lines and cost say it.
     */
    private function reviewFollows(\App\Lib\Harvester\Service\RunService $svc, string $id): void
    {
        try {
            $search = (array) $svc->getDataset($id)->search;
            if (($search['status'] ?? '') !== 'waiting' || empty($search['pending']['review'])) { return; }
            $svc->repriceReview($id);
        } catch (\Throwable $e) {
            error_log('SJ the review after a change for ' . $id . ': ' . $e->getMessage());
            return;
        }
        if ($this->isHtmx()) { $this->trigger('sj:feed-stale'); }
    }

    /**
     * The Setup tab's providers (self-hosted): the install's routing, which every search's passes run on (Settings,
     * Routing: one routing for the install), each role's connections in order, each with what its icon needs.
     *
     * @return array{routingRoles?: list<array{role: string, conns: list<array{label: string, adapter: string, base_url: string}>}>}
     */
    private function datasetRoutingVars(array $dsArr): array
    {
        if (\App\Lib\Account\Edition::isHosted()) { return []; }
        $r = \App\Lib\Settings\RoutingStore::app()->routing();
        $roles = [];
        foreach (\App\Lib\Settings\Adapters::ROLES as $role) {
            $ids = in_array($role, \App\Lib\Settings\Adapters::AI_ROLES, true) ? array_column($r->aiRole($role), 'connection') : $r->role($role);
            $conns = array_map(static function (string $id) use ($r): array {
                $c = $r->connection($id);
                return ['label' => $c?->label ?? $id, 'adapter' => $c?->adapter ?? '', 'base_url' => $c?->baseUrl ?? ''];
            }, $ids);
            $roles[] = ['role' => \App\Lib\Settings\Adapters::roleLabel($role), 'conns' => $conns];
        }
        return ['routingRoles' => $roles];
    }

    /** Overlay submitted form values onto a dataset array (to re-render after a validation error). */
    private function mergePostIntoDataset(array $a, array $post): array
    {
        if (isset($post['name']))      { $a['name'] = trim((string) $post['name']); }
        if (isset($post['objective'])) { $a['objective'] = trim((string) $post['objective']); }
        if (isset($post['budget']) && is_array($post['budget'])) { $a['budget'] = $this->mergeBudget((array) ($a['budget'] ?? []), $post['budget']); }
        if (isset($post['schedule'])) {
            $s = (array) $post['schedule'];
            $a['schedule'] = [
                'enabled'       => !empty($s['enabled']),
                'frequency'     => (string) ($s['frequency'] ?? 'weekly'),
                'time'          => (string) ($s['time'] ?? '09:00'),
                'skip_no_drift' => !empty($a['schedule']['skip_no_drift']),
            ];
        }
        return $a;
    }

    /** How long saved pages are reused and kept (harvester.yml cache). */
    private static function pageRetention(): \App\Lib\Harvester\Read\PageRetention
    {
        return \App\Lib\Harvester\Read\PageRetention::fromConfig(\App\Lib\Harvester\Service\RunQueries::loadConfig());
    }

    /**
     * POST /datasets/{id}/delete — remove the dataset, then return to the list.
     */
    public function destroy(string $id): string
    {
        return $this->aChange($id, fn(): string => $this->destroyNow($id));
    }

    /** destroy, once it may go on (InFlightGuard). */
    private function destroyNow(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $svc->deleteDataset($id);
        return $this->redirectTo('/searches');
    }

    /**
     * POST /datasets/{id}/start-over: delete what the search found and learned (rows, marks, runs,
     * events, pass log, its frontier, saved pages and recordings), keep the search and its plan,
     * limits and schedule, and start its first pass as a new search's starts (RunService::startOver).
     * Refused, with nothing deleted, while a pass runs or is planned. Hosted: HostedGate checks the
     * balance first (PassFunds), as for every route that starts a pass. Then back to the workbook.
     */
    public function startOver(string $id): string
    {
        return $this->aChange($id, fn(): string => $this->startOverNow($id));
    }

    /** startOver, once it may go on (InFlightGuard). */
    private function startOverNow(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $svc->reapStaleRuns($id);   // a pass whose worker died is not running
        $err = '';
        if (\App\Lib\Edition\Extensions::operations()->readinessRefuse('start over ' . $id)) { $err = 'unavailable'; }
        elseif ($this->llmBudgetReached($svc)) { $err = 'llm_budget'; }
        elseif ($this->datasetLlmBudgetReached($svc, $id)) { $err = 'llm_budget_project'; }
        if ($err === '') {
            try {
                $svc->startOver($id, $this->markUser());
            } catch (\App\Lib\Harvester\Service\StartOverRefused $e) {
                $err = $e->code();
            } catch (\Throwable $e) {
                error_log('SJ start over failed for ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
                $err = 'search';
            }
        }
        return $this->redirectTo('/datasets/' . rawurlencode($id) . ($err !== '' ? '?err=' . $err : ''));
    }

    // ── Plan mutating actions ─────────────────────────────────────────────────

    /**
     * POST /datasets/{id}/plan/draft — Draft a new discovery plan via LLM.
     *
     * Creates a Draft PlanVersion for the dataset, then redirects to the
     * workbook; the Setup tab shows it with Approve and run (_setup_what.tpl.php).
     */
    public function draftPlan(string $id): string
    {
        return $this->aChange($id, fn(): string => $this->draftPlanNow($id));
    }

    /** draftPlan, once it may go on (InFlightGuard). */
    private function draftPlanNow(string $id): string
    {
        $svc = RunServiceProvider::resolve();

        try {
            $svc->getDataset($id);
        } catch (\RuntimeException $e) {
            throw new NotFoundException('Dataset not found');
        }

        if (\App\Lib\Edition\Extensions::operations()->readinessRefuse('draft a plan')) {
            return $this->redirectTo('/datasets/' . $id . '?err=unavailable');
        }
        // Drafting needs a configured LLM (PlanDrafter). Without one it throws —
        // surface a friendly banner instead of a 500.
        try {
            $svc->draftPlan($id);
        } catch (\Throwable $e) {
            return $this->redirectTo('/datasets/' . $id . '?err=draft');
        }

        return $this->redirectTo('/datasets/' . $id);
    }

    /**
     * POST /datasets/{id}/review: ask the reviewer for a fresh read of the latest pass
     * (coverage, source mix, what to try next). Returns the Activity pane, which shows it.
     */
    public function reviewCycle(string $id): string
    {
        return $this->aChange($id, fn(): string => $this->reviewCycleNow($id));
    }

    /** reviewCycle, once it may go on (InFlightGuard). */
    private function reviewCycleNow(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $error = '';
        if (\App\Lib\Edition\Extensions::operations()->readinessRefuse('review ' . $id)) {
            $error = self::aiUnavailableMessage('The review');
        } else {
            try {
                $svc->reviewCycle($id);
            } catch (\App\Lib\Harvester\Service\AiActionRefused $e) {
                // Refused before the AI was asked: nothing was called or billed.
                $error = $e->sentence();
            } catch (\Throwable $e) {
                error_log('SJ review failed for ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
                $error = self::aiUnavailable($e) ? self::aiUnavailableMessage('The review') : "Couldn't get a review. Try again.";
            }
        }
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id) . '#details=activity');
        }
        http_response_code(200);
        return $this->detailsPane($svc, $id, 'activity', ['reviewError' => $error]);
    }

    /**
     * POST /datasets/{id}/schema: the Columns tab. Full edits (names/types/
     * add/remove) only before the first run; after that, validation + required. The ticked
     * Unique fields become the duplicate key. Applies from the next pass.
     */
    public function saveSchema(string $id): string
    {
        // Hiding or showing a column (the header menu) only changes the view: it never waits.
        if (in_array($_POST['column_menu'] ?? null, ['hide', 'show'], true)) { return $this->saveSchemaNow($id); }
        return $this->aChange($id, fn(): string => $this->saveSchemaNow($id));
    }

    /** saveSchema, once it may go on (InFlightGuard). */
    private function saveSchemaNow(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $ds = $svc->getDataset($id);
        $hasRuns = $this->runState($svc, $id)['hasRuns'];
        if (isset($_POST['column_menu'])) { return $this->saveColumnMenu($svc, $id, $ds, $hasRuns); }
        $schema  = $this->parseSchemaPost(array_values($ds->schema), $hasRuns);
        $saved = false;
        $applied = ''; $applyErr = '';
        if ($schema !== []) {
            $patch = ['schema' => $schema] + $this->dedupPatch($ds, $this->uniqueKeyFromPost(array_values($ds->schema), $hasRuns));
            // While a pass runs, a change to the columns asks how to apply it (Apply this change).
            $changed = $schema != array_values($ds->schema) || $patch['dedupKey'] !== array_values($ds->dedupKey) || $patch['dedupKeyUserSet'] !== $ds->dedupKeyUserSet;
            if ($changed && ($ask = $this->askApply($svc, $id, 'columns')) !== null) { return $ask; }
            try { $svc->updateDataset($id, $patch); $saved = true; }
            catch (\App\Lib\Harvester\Policy\ContentRefused | \App\Lib\Harvester\Policy\PolicyUnavailable | \App\Lib\Harvester\Service\AiActionRefused $e) {
                // A column the usage policy refuses (or one not checked): nothing saved; the tab says why and keeps what was typed.
                if (!$this->isHtmx()) {
                    return $this->redirectTo('/datasets/' . rawurlencode($id) . '?err=' . ($e instanceof \App\Lib\Harvester\Policy\ContentRefused ? self::refusedCode($e)
                        : ($e instanceof \App\Lib\Harvester\Service\AiActionRefused ? $e->code() : 'policy_unavailable')) . '#details=columns');
                }
                http_response_code(200);
                return $this->setupPane($svc, $id, ['errors' => ['columns' => self::refusalField($e)], 'posted' => ['schema' => $schema] + $ds->toArray()], 'columns');
            }
            catch (\Throwable $e) {}
            if ($saved && $changed) { $applied = $this->applyChoice($svc, $id, 'columns', [], $applyErr); }
        }
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id) . ($applyErr !== '' ? '?err=' . $applyErr : '') . '#details=columns');
        }
        http_response_code(200);
        if ($applyErr !== '') { $this->toast($this->datasetError($applyErr), 'error'); }
        elseif ($saved) { $this->toast($applied !== '' ? $applied : 'Columns saved.'); }
        if ($saved && $changed) { $this->reviewFollows($svc, $id); }
        return $this->setupPane($svc, $id, ['saved' => $saved ? 'columns' : ''], 'columns');
    }

    /**
     * One edit from the grid's column header menu (column_menu = save|add|hide|show|remove),
     * run through the same parsing as the Setup form: the edit is applied to the schema as
     * posted rows, then parseSchemaPost and uniqueKeyFromPost build the result, so Unique stays
     * one rule. Once the search has run, a column's name and type are fixed (row values are
     * stored under the name, so a rename would orphan them); new columns can still be added.
     * Hidden columns are stored in output.hidden_columns. HTMX gets the refreshed header rows.
     * The read-only Sources column (col=sources) only hides and shows, through its own flag
     * output.sources_hidden (see Workbook::sourcesHidden).
     */
    private function saveColumnMenu(\App\Lib\Harvester\Service\RunService $svc, string $id, \App\Lib\Harvester\Domain\Dataset $ds, bool $hasRuns): string
    {
        $existing = array_values($ds->schema);
        $op  = (string) $_POST['column_menu'];
        if (($_POST['col'] ?? null) === 'sources' && in_array($op, ['hide', 'show'], true)) {
            $saved = true;
            try {
                $svc->patchDataset($id, static fn($fresh): array => ['output' => array_merge($fresh->output, ['sources_hidden' => $op === 'hide'])]);
            } catch (\Throwable $e) { $saved = false; }
            if (!$this->isHtmx()) {
                return $this->redirectTo('/datasets/' . rawurlencode($id) . ($saved ? '' : '?err=columns'));
            }
            http_response_code(200);
            if (!$saved) { $this->toast("Couldn't save that column.", 'error'); }
            return $this->columnHead($svc, $id);
        }
        $col = isset($_POST['col']) && ctype_digit((string) $_POST['col']) ? (int) $_POST['col'] : -1;
        $hidden = \App\Lib\Harvester\Service\Workbook::hidden($ds);
        $err = '';

        $dedup = [];
        foreach ((array) $ds->dedupKey as $cand) {
            foreach (explode('+', (string) $cand) as $part) { if (trim($part) !== '') { $dedup[trim($part)] = true; } }
        }
        // The current schema as the posted-rows shape parseSchemaPost reads.
        $rows = [];
        foreach ($existing as $f) {
            $vp = explode(':', (string) ($f['validator'] ?? ''), 2);
            $n  = (string) ($f['name'] ?? '');
            $rows[] = ['name' => $n, 'type' => $f['type'] ?? 'string', 'role' => $f['role'] ?? 'value',
                'required' => !empty($f['required']) ? '1' : '', 'validation' => $vp[0], 'validation_arg' => $vp[1] ?? '',
                'unique' => isset($dedup[$n]) ? '1' : ''];
        }
        $origs = $existing;   // parallel to $rows: the stored field each row came from, so extra keys survive
        $edited = static fn(array $base): array => array_merge($base, array_intersect_key($_POST,
            array_flip(['name', 'type', 'validation', 'validation_arg'])), ['unique' => !empty($_POST['unique']) ? '1' : '']);
        $nameTaken = static function (string $name, int $except) use ($rows): bool {
            foreach ($rows as $i => $r) { if ($i !== $except && mb_strtolower($r['name']) === mb_strtolower($name)) { return true; } }
            return false;
        };

        $schemaChanged = true;
        if ($op === 'add') {
            $name = trim((string) ($_POST['name'] ?? ''));
            if ($name === '') { $err = 'Give the column a name.'; }
            elseif (mb_strlen($name) > 60) { $err = 'Use a shorter column name.'; }
            elseif ($nameTaken($name, -1)) { $err = 'There is already a column with that name.'; }
            else { $rows[] = $edited(['name' => $name, 'role' => 'value', 'required' => '']); $origs[] = []; }
        } elseif (in_array($op, ['save', 'hide', 'show', 'remove'], true) && isset($rows[$col])) {
            $old = $rows[$col]['name'];
            if ($op === 'save') {
                $row = $edited($rows[$col]);
                if ($hasRuns) { $row['name'] = $old; $row['type'] = $rows[$col]['type']; }   // fixed once rows exist
                $row['name'] = trim((string) $row['name']);
                if ($row['name'] === '') { $err = 'Give the column a name.'; }
                elseif (mb_strlen($row['name']) > 60) { $err = 'Use a shorter column name.'; }
                elseif ($nameTaken($row['name'], $col)) { $err = 'There is already a column with that name.'; }
                else {
                    $rows[$col] = $row;
                    $hidden = array_map(static fn(string $h): string => $h === $old ? $row['name'] : $h, $hidden);
                }
            } elseif ($op === 'remove') {
                if (count($rows) < 2) { $err = 'Keep at least one column.'; }
                else { unset($rows[$col], $origs[$col]); $rows = array_values($rows); $origs = array_values($origs); $hidden = array_values(array_diff($hidden, [$old])); }
            } else {
                $schemaChanged = false;
                $hidden = $op === 'hide' ? array_values(array_unique(array_merge($hidden, [$old]))) : array_values(array_diff($hidden, [$old]));
            }
        } else {
            $err = 'That column is no longer there.';
        }

        $saved = false;
        if ($err === '') {
            $patch = ['hidden_columns' => $hidden];   // merged into `output` as re-read under the lock, below
            if ($schemaChanged) {
                $_POST['schema'] = $rows;
                $schema = $this->parseSchemaPost($existing, false);   // names/types come from the rows built above
                if ($schema === []) { $err = 'Keep at least one column.'; }
                else {
                    foreach ($schema as $i => $f) { $schema[$i] = $f + (array) ($origs[$i] ?? []); }   // keep keys this form doesn't edit
                    $patch += ['schema' => $schema] + $this->dedupPatch($ds, $this->uniqueKeyFromPost($existing, false));
                }
            }
            // While a pass runs, adding, changing or removing a column asks how to apply it (Apply
            // this change); hiding or showing one only changes the view.
            $kind = !$schemaChanged ? null : match ($op) {
                'add' => 'add',
                'remove' => 'remove',
                default => ($patch['schema'] ?? null) != $existing || ($patch['dedupKey'] ?? []) !== array_values($ds->dedupKey) ? 'column' : null,
            };
            if ($err === '' && $kind !== null && ($ask = $this->askApply($svc, $id, $kind)) !== null) { return $ask; }
            if ($err === '') {
                try {
                    $svc->patchDataset($id, static function ($fresh) use ($patch): array {
                        $patch['output'] = array_merge($fresh->output, ['hidden_columns' => $patch['hidden_columns']]);
                        unset($patch['hidden_columns']);
                        return $patch;
                    });
                    $saved = true;
                } catch (\App\Lib\Harvester\Policy\ContentRefused $e) {
                    $err = $this->datasetError(self::refusedCode($e));   // a column the usage policy refuses: nothing saved
                } catch (\App\Lib\Harvester\Policy\PolicyUnavailable) {
                    $err = $this->datasetError('policy_unavailable');
                } catch (\App\Lib\Harvester\Service\AiActionRefused $e) {
                    $err = $e->sentence();   // the check's AI could not be paid for: nothing asked, nothing saved
                } catch (\Throwable $e) { $err = "Couldn't save that column."; }
            }
        }
        $applied = '';
        if ($saved && ($kind ?? null) !== null) {
            $applyErr = '';
            $applied = $this->applyChoice($svc, $id, $kind, ['field' => $op === 'add' ? trim((string) ($_POST['name'] ?? '')) : ''], $applyErr);
            if ($applyErr !== '') { $err = $this->datasetError($applyErr); }
        }

        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id) . ($err !== '' ? '?err=columns' : ''));
        }
        http_response_code(200);
        $prompt = $err === '' && $op === 'add' && $applied === '' ? $this->fillPrompt($svc, $id, trim((string) ($_POST['name'] ?? ''))) : '';
        if ($err !== '') { $this->toast($err, 'error'); }
        elseif ($applied !== '') { $this->toast($applied); }
        elseif ($op === 'add') {
            // A finished search fills the new column only when asked (the prompt); a live one from its next round.
            $done = ($svc->getDataset($id)->search['status'] ?? '') === 'done';
            $this->toast($done ? 'Column added.' : 'Column added. It fills from the next run.');
        }
        elseif ($op === 'save') { $this->toast('Column saved.'); }
        if ($saved && $schemaChanged) { $this->reviewFollows($svc, $id); }
        return $this->columnHead($svc, $id) . $prompt;
    }

    /**
     * After a column is added to a finished search with rows: the decision strip asking whether
     * to fill it for the existing rows now (a fill-only pass) or later. Out of band into
     * #wb-strip, in a <template> so the parser keeps it beside the header rows. '' otherwise
     * (a running search fills it in its next round).
     */
    private function fillPrompt(\App\Lib\Harvester\Service\RunService $svc, string $id, string $added): string
    {
        try {
            $ds = $svc->getDataset($id);
            $field = '';
            foreach ($ds->schema as $f) {   // the column the add op saved, by its posted name
                if (mb_strtolower((string) ($f['name'] ?? '')) === mb_strtolower($added)) { $field = (string) $f['name']; }
            }
            if (!isset($ds->search['id'], $ds->search['status']) || $ds->search['status'] !== 'done' || $field === '') { return ''; }
            $state = \App\Lib\Harvester\Domain\SearchState::fromArray($ds->search);
            $est = $svc->fillEstimate($id, [$field]);
        } catch (\Throwable $e) {
            error_log('SJ fill estimate failed for ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
            return '';
        }
        if ($est['usable'] === 0) { return ''; }   // no row has a page to read it from
        // Its price in the edition's units, as the next run's is (the composition root's price: SpendRoot).
        $price = \App\Lib\Harvester\Service\Spend\SpendCopy::about(\App\Lib\Harvester\Service\Spend\SpendSummary::priced(
            (\App\Lib\Harvester\Service\Spend\SpendRoot::pricing())(), (float) $est['credits'], (float) $est['llm_usd']));
        return '<template>' . (string) $this->renderPartial('_fill_prompt', [
            'datasetId' => $id, 'field' => $field, 'est' => $est, 'price' => $price,
            'capped' => \App\Lib\Harvester\Service\SearchLoop::creditCapReached($state), 'maxCredits' => (int) $state->limits['max_credits'],
        ], false) . '</template>';
    }

    /** The grid header rows (letters + names with each column's menu), for the column menu's swap. */
    private function columnHead(\App\Lib\Harvester\Service\RunService $svc, string $id): string
    {
        return (string) $this->renderPartial('_column_menu', [
            'ds' => $svc->getDataset($id), 'mode' => 'head', 'hasRuns' => $this->runState($svc, $id)['hasRuns'],
        ], false);
    }

    /**
     * The dataset patch for a duplicate key posted from a user form. A key the user changed is
     * theirs (the resolver then merges on it unconditionally); the same key posted back
     * unchanged keeps whatever it was (a synthesized default stays a default); no key is no
     * user rule.
     *
     * @param list<string> $key
     */
    private function dedupPatch(\App\Lib\Harvester\Domain\Dataset $ds, array $key): array
    {
        $userSet = $key === [] ? false : ($key !== array_values($ds->dedupKey) ? true : $ds->dedupKeyUserSet);
        return ['dedupKey' => $key, 'dedupKeyUserSet' => $userSet];
    }

    /**
     * The duplicate key from the schema rows ticked "Unique" (one rule for the Columns and plan
     * forms): several ticked fields make a composite key ("a+b"; rows are the same record only
     * when all match); none ticked clears it, and the engine then dedups on all fields. Once the
     * search has run, names can't change and their inputs are disabled (not posted), so each
     * row's name comes from the existing schema at the same index, as parseSchemaPost does.
     *
     * @param list<array<string,mixed>> $existing current schema fields (by index)
     * @return list<string>
     */
    private function uniqueKeyFromPost(array $existing, bool $hasRuns): array
    {
        $fields = [];
        foreach ((array) ($_POST['schema'] ?? []) as $i => $row) {
            if (!is_array($row) || empty($row['unique'])) { continue; }
            $name = $hasRuns ? (string) ($existing[$i]['name'] ?? '') : (string) ($row['name'] ?? '');
            if (trim($name) !== '') { $fields[] = trim($name); }
        }
        $fields = array_values(array_unique($fields));
        return $fields === [] ? [] : [implode('+', $fields)];
    }

    /**
     * GET /datasets/{id}/dedup-preview?unique[]=a&unique[]=b: how many saved rows the duplicate
     * key made of the ticked fields would treat as duplicates (the Columns group's live line).
     */
    public function dedupPreview(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $fields = array_values(array_filter(array_map(static fn($f) => is_scalar($f) ? trim((string) $f) : '', (array) ($_GET['unique'] ?? [])),
            static fn(string $f): bool => $f !== ''));
        http_response_code(200);
        return htmlspecialchars($this->dedupLine($svc, $id, $fields === [] ? [] : [implode('+', $fields)]), ENT_QUOTES, 'UTF-8');
    }

    /**
     * GET /datasets/{id}/details/setup?review=duplicates: Setup opened at Duplicates by Review on the workbook's line
     * (DuplicateCheck). The stored rows that are one entity, as a dry run made now (RunService::rematch): nothing changes, and
     * the list offers to merge them or to dismiss them. What it found is the look's from now on, so the line says the same
     * (sent with it, out of band).
     */
    private function duplicatesReview(\App\Lib\Harvester\Service\RunService $svc, string $id): string
    {
        return $this->setupPane($svc, $id, ['review' => $this->reviewPlan($svc, $id)]) . $this->dupesLine($svc, $id);
    }

    /**
     * Review's dry run (RunService::rematch), kept as the line's pairs, and the rows that may be one entity the rules keep
     * apart (LikelyDuplicates: one website, one street address), offered beside them ($plan['likely']).
     *
     * @return array<string, mixed>
     */
    private function reviewPlan(\App\Lib\Harvester\Service\RunService $svc, string $id): array
    {
        $rev = $svc->rowRev($id);
        // The rules' plan alone: a page never waits on the models sidecar (a pass's re-match adds the model's merges).
        $plan = $svc->rematch($id, true, false);
        $checks = $svc->duplicateCheck();
        $pairs = array_map(static fn(array $m): array => [(string) $m['keep'], (string) $m['merged']], $plan['merges']);
        $likely = $checks->likely($id, $pairs);
        $checks->keep($id, $pairs, $rev, true, 0, $likely);
        $plan['likely'] = \App\Lib\Harvester\Service\LikelyDuplicates::describe($likely, $svc->rows($id, ['includeCut' => true]), $svc->getDataset($id));
        return $plan;
    }

    /** The workbook's duplicates line (#wb-dupes) as it stands, out of band: an answer from the Setup pane puts it back. */
    private function dupesLine(\App\Lib\Harvester\Service\RunService $svc, string $id): string
    {
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        return (string) $this->renderPartial('_state', ['wb' => $wb, 'region' => 'dupes', 'forceOob' => true], false);
    }

    /**
     * POST /datasets/{id}/duplicates: the answer to the pairs Review listed (`pairs[]` = "keep:merged"). Merge (the default):
     * exactly those pairs, each re-validated against a fresh plan; a stale pair is skipped (RunService::mergeDuplicatePairs;
     * marks decide which row of a pair survives). `answer=dismiss`: those pairs are kept apart for good, never offered or merged
     * again (DuplicateCheck::dismiss). Either way the workbook's line goes until a later pass finds others. `kind=likely`: a
     * pair that may be one entity the rules keep apart (LikelyDuplicates), merged as asked (RunService::mergeLikelyPairs) or
     * kept apart, and the pairs left to answer shown again. Answers the Setup
     * pane with what was done, the line out of band and, after a merge, the grid told to catch up (sj:rows-changed); without
     * JS, back to the open sheet.
     */
    public function mergeDuplicates(string $id): string
    {
        return $this->aChange($id, fn(): string => $this->mergeDuplicatesNow($id));
    }

    /** mergeDuplicates, once it may go on (InFlightGuard). */
    private function mergeDuplicatesNow(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        // Exactly the pairs the preview listed ("keep:merged"), each re-validated; stale ones are skipped.
        $pairs = [];
        foreach ((array) ($_POST['pairs'] ?? []) as $p) {
            $parts = explode(':', is_scalar($p) ? (string) $p : '', 2);
            if (count($parts) === 2 && preg_match('/^[A-Za-z0-9_-]+$/', $parts[0]) === 1 && preg_match('/^[A-Za-z0-9_-]+$/', $parts[1]) === 1) { $pairs[] = $parts; }
        }
        $checks = $svc->duplicateCheck();
        // A likely pair (one website, one street address: LikelyDuplicates), answered on its own: merged as asked, or kept apart.
        $likely = ($_POST['kind'] ?? '') === 'likely';
        if (($_POST['answer'] ?? '') === 'dismiss') {
            $extra = ['saved' => 'duplicates', 'duplicatesDismissed' => $checks->dismiss($id, $pairs, $likely)];
        } elseif ($likely) {
            $done = $svc->mergeLikelyPairs($id, $pairs);
            $extra = ['saved' => 'duplicates', 'duplicatesMerged' => $done['merged'], 'duplicatesSkipped' => $done['skipped']];
            if ($done['merged'] > 0) { $this->header('HX-Trigger', 'sj:rows-changed'); }
        } else {
            $done = $svc->mergeDuplicatePairs($id, $pairs, false);   // checked against the rules' plan Review showed
            $checks->merged($id);
            $extra = ['saved' => 'duplicates', 'duplicatesMerged' => count($done['merges']), 'duplicatesSkipped' => (int) ($done['skipped'] ?? 0)];
            if ($done['merges'] !== []) { $this->header('HX-Trigger', 'sj:rows-changed'); }
        }
        // A likely pair answered: the pairs left to answer follow what was done.
        if ($likely) {
            $left = $this->reviewPlan($svc, $id);
            if ($left['merges'] !== [] || $left['likely'] !== []) { $extra['review'] = $left; }
        }
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id) . '#details=setup');
        }
        http_response_code(200);
        return $this->setupPane($svc, $id, $extra) . $this->dupesLine($svc, $id);
    }

    /** The duplicate-key preview sentence for a dedup key spec. */
    private function dedupLine(\App\Lib\Harvester\Service\RunService $svc, string $id, array $spec): string
    {
        if ($spec === []) { return 'Tick Unique on the columns that identify a row.'; }
        $n = $svc->dedupCollisions($id, $spec);
        return match (true) {
            $n === 0 => 'No rows would count as duplicates.',
            $n === 1 => '1 row would count as a duplicate.',
            default  => number_format($n) . ' rows would count as duplicates.',
        };
    }

    /**
     * POST /plans/{planId}/edit: the Setup tab's keywords and seed URLs (newline-separated).
     * Between passes the plan is edited in place; while a pass runs, the edit becomes the next
     * plan version (RunService::editPlan), so the active pass never changes. The edit merges
     * over the plan body, syncing seed URLs into its scrape steps (RunService::editPlanTerms).
     * Optional schema,
     * enrich and Unique fields are saved alongside, as the old Plan form did.
     */
    public function editPlan(string $planId): string
    {
        $plan = preg_match(self::ID_PATTERN, $planId) ? RunServiceProvider::resolve()->planVersion($planId) : null;
        if ($plan === null) { return $this->editPlanNow($planId); }   // not found: said as before
        return $this->aChange($plan->datasetId, fn(): string => $this->editPlanNow($planId));
    }

    /** editPlan, once it may go on (InFlightGuard). */
    private function editPlanNow(string $planId): string
    {
        $svc = RunServiceProvider::resolve();
        $lines = static fn(string $k): array => array_values(array_unique(array_filter(array_map('trim', explode("\n", (string) ($_POST[$k] ?? ''))))));
        $queries = $lines('queries');
        $seeds   = $lines('seeds');

        $plan = preg_match(self::ID_PATTERN, $planId) ? $svc->planVersion($planId) : null;
        if ($plan === null) {
            if ($this->isHtmx()) {
                http_response_code(200);
                $this->header('HX-Reswap', 'none');   // keep Setup as it is
                $this->toast("That plan wasn't found. Close Details and open Setup again.", 'error');
                return '';
            }
            return $this->redirectTo('/searches');
        }
        $back = '/datasets/' . rawurlencode($plan->datasetId) . '#details=setup';

        // What the search looks for (the plan review's "Looking for", understand_first): the kind one row is and what makes it count.
        if (!empty($_POST['understanding'])) {
            $kind = is_scalar($_POST['kind'] ?? null) ? (string) $_POST['kind'] : '';
            $criteria = is_scalar($_POST['criteria'] ?? null) ? (string) $_POST['criteria'] : '';
            try {
                $svc->editUnderstanding($planId, $kind, $criteria);
            } catch (\App\Lib\Harvester\Policy\ContentRefused | \App\Lib\Harvester\Policy\PolicyUnavailable | \App\Lib\Harvester\Service\AiActionRefused $e) {
                // Refused (or not checked): nothing saved; the field says why and keeps what was typed.
                if (!$this->isHtmx()) { return $this->redirectTo($back); }
                http_response_code(200);
                return $this->setupPane($svc, $plan->datasetId, ['errors' => ['understanding' => self::refusalField($e)],
                    'typed' => ['kind' => mb_substr($kind, 0, 80), 'criteria' => mb_substr($criteria, 0, \App\Lib\Harvester\Understanding\Assignment::MAX_CRITERIA)]]);
            } catch (\InvalidArgumentException $e) {
                if (!$this->isHtmx()) { return $this->redirectTo($back); }
                http_response_code(200);
                return $this->setupPane($svc, $plan->datasetId, ['errors' => ['understanding' => $e->getMessage()]]);
            } catch (\RuntimeException $e) {
                if (!$this->isHtmx()) { return $this->redirectTo($back); }
                http_response_code(200);
                return $this->setupPane($svc, $plan->datasetId, ['errors' => ['understanding' => 'The plan changed while you were editing. This is the current one; make your change again.']]);
            }
            if (!$this->isHtmx()) { return $this->redirectTo($back); }
            http_response_code(200);
            $this->toast('Saved what to look for.');
            return $this->setupPane($svc, $plan->datasetId, ['saved' => 'understanding']);
        }

        // A plan needs at least one keyword or seed URL to find anything.
        if ($queries === [] && $seeds === []) {
            if (!$this->isHtmx()) { return $this->redirectTo($back); }
            http_response_code(200);
            return $this->setupPane($svc, $plan->datasetId, ['errors' => ['plan' => 'Add at least one keyword or seed URL.'], 'editing' => 'plan']);
        }

        // While a pass runs, new keywords or seed URLs ask how to apply them (Apply this change).
        $termsChanged = $queries !== array_values(array_map('strval', (array) ($plan->body['queries'] ?? [])))
            || $seeds !== array_values(array_map('strval', (array) ($plan->body['seeds'] ?? [])));
        if ($termsChanged && ($ask = $this->askApply($svc, $plan->datasetId, 'plan')) !== null) { return $ask; }

        try {
            $pv = $svc->editPlanTerms($planId, $queries, $seeds);
        } catch (\App\Lib\Harvester\Policy\ContentRefused | \App\Lib\Harvester\Policy\PolicyUnavailable | \App\Lib\Harvester\Service\AiActionRefused $e) {
            // Keywords or seed URLs the usage policy refuses: nothing is saved; said on the field, the typed terms kept in it.
            if (!$this->isHtmx()) { return $this->redirectTo($back); }
            http_response_code(200);
            return $this->setupPane($svc, $plan->datasetId, ['errors' => ['plan' => self::refusalField($e)], 'editing' => 'plan',
                'typed' => ['queries' => $queries, 'seeds' => $seeds]]);
        } catch (\RuntimeException $e) {
            // Superseded since the form was opened (another save, a new version): show the current plan.
            if (!$this->isHtmx()) { return $this->redirectTo($back); }
            http_response_code(200);
            return $this->setupPane($svc, $plan->datasetId, ['errors' => ['plan' => 'The plan changed while you were editing. This is the current one; make your change again.'], 'editing' => 'plan']);
        }
        $dsId = $pv->datasetId;

        if (isset($_POST['schema']) && is_array($_POST['schema'])) {
            try {
                $ds = $svc->getDataset($dsId);
                $hasRuns = $this->runState($svc, $dsId)['hasRuns'];
                $schema = $this->parseSchemaPost(array_values($ds->schema), $hasRuns);
                if ($schema !== []) {
                    $svc->updateDataset($dsId, ['schema' => $schema] + $this->dedupPatch($ds, $this->uniqueKeyFromPost(array_values($ds->schema), $hasRuns)));
                }
            } catch (\Throwable $e) { /* best-effort; the plan body already saved */ }
        }
        if (isset($_POST['enrich'])) {
            try {
                $enrich = ((string) $_POST['enrich'] === 'off') ? 'off' : 'auto';
                $svc->patchDataset($dsId, static fn($ds): array => ['sources' => array_replace($ds->sources, ['enrich' => $enrich])]);
            } catch (\Throwable $e) { /* best-effort; the plan body already saved */ }
        }

        $applyErr = '';
        $applied = $termsChanged ? $this->applyChoice($svc, $dsId, 'plan', [], $applyErr) : '';
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($dsId) . ($applyErr !== '' ? '?err=' . $applyErr : '') . '#details=setup');
        }
        http_response_code(200);
        if ($applyErr !== '') { $this->toast($this->datasetError($applyErr), 'error'); }
        else { $this->toast($applied !== '' ? $applied : 'Keywords saved.'); }
        return $this->setupPane($svc, $dsId, ['saved' => 'plan']);
    }

    /**
     * Parse $_POST['schema'] into a validated schema field list. Shared by the standalone
     * schema route and the unified Plan editor. When the dataset has runs, names/types/roles
     * are locked (taken from $existing by index) and only validation + required are applied.
     *
     * @param list<array<string,mixed>> $existing  current schema fields (by index)
     * @return list<array<string,mixed>>
     */
    private function parseSchemaPost(array $existing, bool $hasRuns): array
    {
        $types  = ['string', 'phone', 'email', 'url', 'number', 'date'];
        $roles  = ['identity', 'contact', 'value', 'meta'];
        $vkinds = ['phone', 'email', 'url', 'price', 'date', 'geo'];
        $schema = [];
        foreach ((array) ($_POST['schema'] ?? []) as $i => $f) {
            if (!is_array($f)) { continue; }
            $vk = trim((string) ($f['validation'] ?? ''));
            $va = trim((string) ($f['validation_arg'] ?? ''));
            $validator = !in_array($vk, $vkinds, true) ? null
                : (($va !== '' && in_array($vk, ['phone', 'geo'], true)) ? $vk . ':' . $va : $vk);
            $required = !empty($f['required']);
            if ($hasRuns) {
                // Name/type/role locked — take them from the existing field at this index.
                $base = $existing[$i] ?? null;
                if (!is_array($base)) { continue; }
                $base['required']  = $required;
                $base['validator'] = $validator;
                $schema[] = $base;
            } else {
                $name = trim((string) ($f['name'] ?? ''));
                if ($name === '') { continue; }
                $schema[] = [
                    'name'      => $name,
                    'type'      => in_array($f['type'] ?? '', $types, true) ? $f['type'] : 'string',
                    'role'      => in_array($f['role'] ?? '', $roles, true) ? $f['role'] : 'value',
                    'required'  => $required,
                    'validator' => $validator,
                ];
            }
        }
        return $schema;
    }

    /**
     * POST /plans/{planId}/approve: approve a draft plan. HTMX gets the Setup pane; otherwise
     * "Approve & run" also starts the run (gated by the monthly LLM budgets) and lands on the
     * workbook, with a notice when the run couldn't start.
     */
    public function approvePlan(string $planId): string
    {
        $plan = preg_match(self::ID_PATTERN, $planId) ? RunServiceProvider::resolve()->planVersion($planId) : null;
        if ($plan === null) { return $this->approvePlanNow($planId); }   // not found: said as before
        return $this->aChange($plan->datasetId, fn(): string => $this->approvePlanNow($planId));
    }

    /** approvePlan, once it may go on (InFlightGuard). */
    private function approvePlanNow(string $planId): string
    {
        $svc = RunServiceProvider::resolve();
        $approved = $svc->approvePlan($planId);
        $dsId = $approved->datasetId;

        if ($this->isHtmx()) {
            http_response_code(200);
            return $this->setupPane($svc, $dsId);
        }

        $back = '/datasets/' . rawurlencode($dsId);
        if (\App\Lib\Edition\Extensions::operations()->readinessRefuse('approve and run')) { return $this->redirectTo($back . '?err=unavailable'); }
        if ($this->llmBudgetReached($svc)) { return $this->redirectTo($back . '?err=llm_budget'); }
        if ($this->datasetLlmBudgetReached($svc, $dsId)) { return $this->redirectTo($back . '?err=llm_budget_project'); }
        if (!empty($_POST['clear_data'])) {
            // The rows are kept first, as Start over keeps them (StartOverCopies): no copy, nothing cleared and no run.
            try { $svc->keepCopy($dsId, 'Approve and run'); }
            catch (\App\Lib\Harvester\Service\StartOverRefused) { return $this->redirectTo($back . '?err=clear_copy'); }
            try { $svc->clearRows($dsId); } catch (\Throwable $e) {}
        }
        try {
            // Inside the search state machine, so caps, pause, continuation and the stream all apply.
            $loop = $svc->searchLoop();
            $loop !== null ? $loop->start($dsId) : $svc->startRun($dsId);
        } catch (\Throwable $e) {
            return $this->redirectTo($back . '?err=run');
        }
        return $this->redirectTo($back);
    }

    // ── Details sheet ─────────────────────────────────────────────────────────

    /**
     * The Details panel's tabs, in order, in both editions (spec 2.4: Log first; the Plan tab follows it, from its own
     * address, PlanCardController). Activity says what happened in plain
     * words; Log has the engine's own lines, made safe to show by LogRedactor (hosted: no key,
     * no one else's email, no server path or address).
     */
    public const DETAIL_TABS = ['log' => 'Log', 'activity' => 'Activity', 'sources' => 'Sources', 'runs' => 'Runs', 'columns' => 'Columns', 'setup' => 'Setup',
        'changes' => 'Changes'];

    /**
     * GET /datasets/{id}/details/{tab}: one tab of the Details sheet, loaded lazily by HTMX.
     * Without HTMX it opens the sheet on that tab instead (a Log, which opens in its run's block: the search's page).
     * Unknown tabs are 404.
     */
    public function details(string $id, string $tab): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        if (!isset(self::DETAIL_TABS[$tab])) {
            throw new NotFoundException('Unknown details tab');
        }
        // What refreshes changed (the parked refresh_core): a view only while the switch is on.
        if ($tab === 'changes' && (!\App\Lib\Harvester\Refresh\RefreshSessions::on() || $svc->refresh() === null)) {
            throw new NotFoundException('Unknown details tab');
        }
        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id) . ($tab === 'log' ? '' : '#details=' . $tab));
        }
        try { $svc->reapStaleRuns($id); } catch (\RuntimeException $e) {}
        http_response_code(200);
        if ($tab === 'setup' && ($_GET['review'] ?? '') === 'duplicates') { return $this->duplicatesReview($svc, $id); }
        return $this->detailsPane($svc, $id, $tab);
    }

    /** Render one Details tab from fresh server state. */
    private function detailsPane(\App\Lib\Harvester\Service\RunService $svc, string $id, string $tab, array $extra = []): string
    {
        if ($tab === 'setup' || $tab === 'columns') {
            return $this->setupPane($svc, $id, $extra, $tab);
        }
        $ds = $svc->getDataset($id);
        $vars = ['ds' => $ds, 'datasetId' => $id];
        if ($tab === 'activity') {
            $vars['events'] = $this->searchEvents($svc, $ds);
        }
        if ($tab === 'log') {
            // The current search's planning steps and runs' lines (LogView, spec 2.4): ?copy=1 every line as text for Copy
            // log; ?before=key:seq the lines before that one, for "Show earlier lines".
            $redactor = \App\Lib\Harvester\Service\LogRedactor::forViewer($ds);
            // ?run=: one run's lines (the command center's run block, "Show the log").
            $only = is_string($_GET['run'] ?? null) && preg_match(self::ID_PATTERN, (string) $_GET['run']) ? (string) $_GET['run'] : null;
            // The reader's clock (tz: minutes east of UTC, the page's own): the copied lines say the times the Log shows.
            $tz = is_numeric($_GET['tz'] ?? null) ? max(-840, min(840, (int) $_GET['tz'])) : 0;
            if (($_GET['copy'] ?? '') === '1') { return $this->logText($svc, $ds, $redactor, $only, $tz); }
            $before = is_string($_GET['before'] ?? null) ? (string) $_GET['before'] : null;
            $log = \App\Lib\Harvester\Service\LogView::forSearch($svc, $ds, $before, \App\Lib\Harvester\Service\LogView::LIMIT, $only);
            $vars += ['events' => $log['events'], 'runNos' => $log['runNos'], 'more' => $log['more'], 'fragment' => $before !== null, 'redactor' => $redactor,
                'only' => $only];
        }
        if ($tab === 'activity') {
            try { $plan = $svc->getPlan($id); } catch (\RuntimeException $e) { $plan = null; }
            $feas = $plan?->feasibility ?? [];
            $vars['review']      = $svc->storedReview($id);
            $vars['feasibility'] = (($feas['verdict'] ?? 'pass') !== 'pass' || self::flagsCompetitiveResearch($feas))
                ? trim((string) ($feas['reason'] ?? '')) : '';
            $vars['competitive'] = self::flagsCompetitiveResearch($feas);
            $vars['hasRuns']     = $svc->runs($id) !== [];
            $vars['reviewError'] = (string) ($extra['reviewError'] ?? '');
            // A finished search's summary: what it found and what could come next.
            $vars['summary'] = ($ds->search['status'] ?? null) === 'done' && is_array($ds->search['summary'] ?? null) ? $ds->search['summary'] : null;
        }
        if ($tab === 'sources') {
            $vars['sources'] = $svc->sourcesFor($id);
        }
        if ($tab === 'changes') {
            // A refresh that ended untold is told first (RefreshSessions::finish: once); then the one asked (?search=), else the latest.
            try { $svc->refresh()?->finish($id); } catch (\Throwable $e) { error_log('SJ refresh: telling the changes of ' . $id . ' failed: ' . $e::class); }
            $sets = $svc->refresh()?->all($id) ?? [];
            $asked = is_string($_GET['search'] ?? null) && preg_match(self::ID_PATTERN, (string) $_GET['search']) ? (string) $_GET['search'] : null;
            $set = $sets[0] ?? null;
            foreach ($sets as $one) { if ($asked !== null && ($one['search'] ?? null) === $asked) { $set = $one; } }
            $vars['set'] = $set;
            $vars['sets'] = array_map(static fn(array $one): array => ['search' => (string) ($one['search'] ?? ''), 'at' => (string) ($one['at'] ?? ''),
                'by' => (string) ($one['by'] ?? ''), 'counts' => (array) ($one['counts'] ?? [])], $sets);
            $vars['estimate'] = \App\Lib\Harvester\Refresh\RefreshScheduling::estimate($svc, $ds);
        }
        if ($tab === 'runs') {
            // What each run spent, from the one spend truth with its sources made here (SpendRoot): its block's words.
            $vars['groups'] = (new \App\Lib\Harvester\Service\RunGroups($svc, \App\Lib\Harvester\Service\Spend\SpendRoot::datasets($svc)))->of($ds);
        }
        return (string) $this->renderPartial('_details_' . $tab, $vars, false);
    }

    /** Copy log: every line of the current search's Log as text, under its run's line (LogView). */
    private function logText(\App\Lib\Harvester\Service\RunService $svc, \App\Lib\Harvester\Domain\Dataset $ds, \App\Lib\Harvester\Service\LogRedactor $redactor, ?string $only = null, int $tzMinutes = 0): string
    {
        $log = \App\Lib\Harvester\Service\LogView::forSearch($svc, $ds, null, \App\Lib\Harvester\Service\LogView::COPY_MAX, $only);
        $out = [];
        $last = null;
        $seen = [];
        foreach ($log['events'] as $e) {
            $key = (string) ($e['runId'] ?? '');
            if ($key !== $last) {
                $last = $key;
                $out[] = \App\Lib\Harvester\Service\LogView::heading($key, isset($log['runNos'][$key]) ? (int) $log['runNos'][$key] : null,
                    isset($seen[$key]) && !\App\Lib\Harvester\Service\AssistLog::isAssist($key));
                $seen[$key] = true;
            }
            $out[] = \App\Lib\Harvester\Service\LogView::copyLine($e, $redactor, $tzMinutes);
        }
        $this->header('Content-Type', 'text/plain; charset=utf-8');
        return implode("\n", $out);
    }

    /**
     * The current search's events, oldest first: every pass of this search (a dataset from
     * before searches: its newest run). Capped to the most recent 400.
     *
     * @return list<array> RunEvent::toArray()
     */
    private function searchEvents(\App\Lib\Harvester\Service\RunService $svc, \App\Lib\Harvester\Domain\Dataset $ds): array
    {
        $runs = $svc->runs($ds->id);   // newest first
        $searchId = (string) ($ds->search['id'] ?? '');
        $passes = $ds->search === []
            ? array_slice($runs, 0, 1)
            : array_values(array_filter($runs, static fn($r) => ($r->summary['search_id'] ?? null) === $searchId));
        $events = [];
        foreach (array_reverse($passes) as $r) {
            foreach ($svc->runEvents($r->id, 0) as $e) { $events[] = $e->toArray(); }
        }
        return array_slice(\App\Lib\Harvester\Campaign\StepStarted::history($events, \App\Lib\Harvester\Campaign\StepStarted::goingRuns((array) $ds->search, $passes)), -400);
    }

    /**
     * The Setup and Columns tabs (they share one set of variables). $extra: errors (field => message) and posted (dataset values to re-show
     * after a validation error), saved (the group just saved: shows its confirmation line).
     */
    /** A content check's refusal (or failure) as a Setup field's error: its message as HTML, with the policy's and review's links. @return array{html: string} */
    private static function refusalField(\Throwable $e, string $class = 'msg err field'): array
    {
        // The AI's funds or budgets (checked before the content check on a search that ran) say it in the actions' own words.
        return ['html' => \App\Lib\Harvester\Policy\RefusalCopy::htmlOf($e, $class)];
    }

    private function setupPane(\App\Lib\Harvester\Service\RunService $svc, string $id, array $extra = [], string $tab = 'setup'): string
    {
        $ds = $svc->getDataset($id);
        $rs = $this->runState($svc, $id);
        try { $plan = $svc->getPlan($id); } catch (\RuntimeException $e) { $plan = null; }
        $status = (string) ($ds->search['status'] ?? '');
        $active = $rs['active'] || in_array($status, ['planning', 'running'], true);
        $dataset = $extra['posted'] ?? $ds->toArray();
        $limits = $ds->search !== [] ? \App\Lib\Harvester\Domain\SearchState::fromArray($ds->search)->limits : \App\Lib\Harvester\Domain\SearchState::defaultLimits();

        return (string) $this->renderPartial('_details_' . $tab, [
            'datasetId' => $id, 'ds' => $ds,   // the Dataset: the Columns pane's add form and hidden columns (_column_menu, mode 'add')
            'dataset'   => $dataset,
            'plan'      => $plan?->toArray(),
            'hasRuns'   => $rs['hasRuns'],
            'active'    => $active,
            'limits'    => $limits,
            'errors'    => (array) ($extra['errors'] ?? []),
            'saved'     => (string) ($extra['saved'] ?? ''),
            'editing'   => (string) ($extra['editing'] ?? ''),
            // What was typed in a form the content check refused (the plan's terms, the reading of the request): shown again.
            'typed'     => (array) ($extra['typed'] ?? []),
            'duplicatesMerged' => (int) ($extra['duplicatesMerged'] ?? 0),
            'duplicatesSkipped' => (int) ($extra['duplicatesSkipped'] ?? 0),
            'duplicatesDismissed' => isset($extra['duplicatesDismissed']) ? (int) $extra['duplicatesDismissed'] : null,
            // Review's dry run (duplicatesReview), shown at Duplicates with its merge and Dismiss; null otherwise.
            'review'    => is_array($extra['review'] ?? null) ? $extra['review'] : null,
            'dedupLine' => $this->dedupLine($svc, $id, array_values(array_filter(array_map('strval', $ds->dedupKey)))),
            'cacheTtl'  => $svc->pageCacheTtlDays(),
            'cacheTtlMax' => self::pageRetention()->maxSetting(),
            // An array, so the view layer passes it as it is (top-level strings arrive escaped).
            'startOver' => ($so = (new Workbook($svc))->startOverConfirm($id)) !== null ? ['confirm' => $so] : null,
            // What a refresh is expected to cost, said by the schedule before it is set (the parked refresh_core; null: off).
            'refreshEstimate' => \App\Lib\Harvester\Refresh\RefreshSessions::on() && $svc->refresh() !== null ? \App\Lib\Harvester\Refresh\RefreshScheduling::estimate($svc, $ds) : null,
            // The rules the self-check adjusted after this search's first run, in plain words, with their Undo (What, Plan).
            'adjusted'  => \App\Lib\Harvester\Service\AdjustedRules::ofSearch($ds, $svc->runs($id)),
        ] + $this->datasetRoutingVars($ds->toArray()), false);
    }
}
