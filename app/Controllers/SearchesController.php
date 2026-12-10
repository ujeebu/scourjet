<?php

namespace App\Controllers;

use App\Lib\Harvester\Service\{RunServiceProvider, SearchListing};
use App\Lib\Harvester\Service\Spend\SpendRoot;

/**
 * Searches: the list of everything the workspace has searched for, the POST that starts a
 * new one from a prompt, and the JSON feed behind the Ctrl/Cmd+K palette.
 */
class SearchesController extends AppController
{
    public function index(): string
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        // ?status=running: the searches planning or running now (the top bar's "2 running" links here).
        $status = ($_GET['status'] ?? '') === 'running' ? 'running' : '';
        $svc = RunServiceProvider::resolve();
        // Each row says what its search spent, in its page's words (the one spend truth, made here: SpendRoot).
        $listing = new SearchListing($svc, SpendRoot::datasets($svc));
        $all = $listing->all($this->resolveWorkspace(), $q);
        $running = array_values(array_filter($all, static fn(array $s): bool => in_array($s['status'], SearchListing::RUNNING, true)));
        $this->viewTitle = ($status === 'running' ? 'Running searches' : 'Searches') . ' · ScourJet';
        return $this->page('index', [
            'searches' => $status === 'running' ? $running : $all,
            'q'        => $q,
            'status'   => $status,
            'runningN' => count($running),
        ]);
    }

    /**
     * GET /searches/{id}/row: one list row, for the row's own polling while it is active (286 when the search is gone); with
     * ?on=home, in Home's look (Your searches).
     */
    public function row(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $row = (new SearchListing($svc, SpendRoot::datasets($svc)))->one($this->resolveWorkspace(), $id);
        if ($row === null) {
            http_response_code(286);   // htmx: stop polling; the empty body removes the deleted search's row
            return '';
        }
        return (string) $this->renderPartial(($_GET['on'] ?? '') === 'home' ? '_home_row' : '_row', ['s' => $row], false);
    }

    /** The longest prompt carried back to the home screen in its address, after a refused start (a budget, readiness). */
    public const PROMPT_BACK_MAX = 2000;

    /**
     * The most of a request kept for Home's box on the server (PolicyFlash) after the content check refused it, could not check
     * it, or found it too long: the longest request Home takes (RunService::assertRequestLength: 12,000), so it comes back whole.
     */
    public const FLASH_PROMPT_MAX = 12000;

    /**
     * Home with a message, and what was typed back in place: the prompt, the row and credit limits,
     * the time limit when it is not the default, and the columns, from the posted form ($post: the
     * POST body). Used by the refusals here and by HostedGate's refusal of a start the balance can't cover.
     * @param array<string,mixed> $post
     */
    /**
     * Whether the home form's $k field (max_rows, ask_credits) asks for no limit: sent, with no figure in it (emptied, or a word
     * such as "no limit"). A form that did not send the field keeps the default.
     * @param array<string, mixed> $limits
     */
    public static function noLimit(array $limits, string $k): bool
    {
        return array_key_exists($k, $limits) && is_scalar($limits[$k]) && preg_match('/[1-9]/', (string) $limits[$k]) !== 1;
    }

    public static function backUrl(string $error, array $post): string
    {
        $q = ['error' => $error];
        $prompt = trim((string) ($post['prompt'] ?? ''));
        if ($prompt !== '') { $q['prompt'] = mb_substr($prompt, 0, self::PROMPT_BACK_MAX); }
        $limits = is_array($post['limits'] ?? null) ? $post['limits'] : [];
        foreach (['max_rows', 'ask_credits'] as $k) {
            $n = (int) preg_replace('/[^\d]/', '', (string) ($limits[$k] ?? ''));
            if ($n > 0) { $q[$k] = $n; } elseif (self::noLimit($limits, $k)) { $q[$k] = 'none'; }
        }
        $seconds = self::postedSeconds($limits);
        if (is_int($seconds) && $seconds !== \App\Lib\Harvester\Domain\TimeLimit::DEFAULT_SECONDS) { $q['max_seconds'] = $seconds; }
        // A time that could not be read comes back as it was typed, to be corrected.
        if ($seconds === false && is_scalar($limits['stop_after'] ?? null)) { $q['stop_after'] = mb_substr(trim((string) $limits['stop_after']), 0, 24); }
        $cols = array_values(array_filter(array_map(static fn($c): string => mb_substr(trim((string) $c), 0, 80), is_array($post['columns'] ?? null) ? $post['columns'] : [])));
        if ($cols !== []) { $q['columns'] = array_slice($cols, 0, 30); }
        return '/?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The run's time limit the form posted, in seconds: "Stop after" as typed (limits[stop_after], TimeLimit::parse: "45 min",
     * "2 h"), else limits[max_seconds] in seconds (a script's); null when none was given, false when it cannot be read or is
     * not from TimeLimit::MIN_SECONDS to TimeLimit::MAX_SECONDS. @param array<mixed> $limits
     */
    public static function postedSeconds(array $limits): int|false|null
    {
        if (array_key_exists('stop_after', $limits)) {
            $typed = $limits['stop_after'];
            if ($typed === null || (is_string($typed) && trim($typed) === '')) { return null; }
            $n = \App\Lib\Harvester\Domain\TimeLimit::parse($typed);
            return $n !== null && $n >= \App\Lib\Harvester\Domain\TimeLimit::MIN_SECONDS && $n <= \App\Lib\Harvester\Domain\TimeLimit::MAX_SECONDS ? $n : false;
        }
        $v = $limits['max_seconds'] ?? null;
        if ($v === null || (is_string($v) && trim($v) === '')) { return null; }
        if (!is_scalar($v) || preg_match('/^\d{1,6}$/', trim((string) $v)) !== 1) { return false; }
        $n = (int) trim((string) $v);
        return $n >= \App\Lib\Harvester\Domain\TimeLimit::MIN_SECONDS && $n <= \App\Lib\Harvester\Domain\TimeLimit::MAX_SECONDS ? $n : false;
    }

    private static function back(string $error, string $prompt): string
    {
        return self::backUrl($error, $_POST + ['prompt' => $prompt]);
    }

    /**
     * Home after the content check refused the request (or could not check it, or it is too long): what backUrl would carry
     * (the prompt, the limits, the columns) plus $extra, kept on the server for this workspace (PolicyFlash); the URL holds
     * only its token. The prompt comes back whole (up to FLASH_PROMPT_MAX), not cut to PROMPT_BACK_MAX. @param array<string, string> $extra
     */
    private function flashBack(string $error, string $prompt, array $extra = []): string
    {
        parse_str((string) parse_url(self::back($error, $prompt), PHP_URL_QUERY), $q);
        // The whole text as typed, not its first 2,000 characters: it is changed or shortened rather than typed again.
        $q['prompt'] = mb_substr(trim($prompt), 0, self::FLASH_PROMPT_MAX);
        $token = \App\Lib\Harvester\Policy\PolicyFlash::app()->put($this->resolveWorkspace()->id, $q + $extra);
        return '/?' . http_build_query(['error' => $error] + ($token !== '' ? ['back' => $token] : []), '', '&', PHP_QUERY_RFC3986);
    }

    public function create(): string
    {
        $prompt = trim((string) ($_POST['prompt'] ?? ''));
        if ($prompt === '') {
            return $this->redirectTo('/?error=empty');
        }
        $svc  = RunServiceProvider::resolve();
        $hint = trim((string) ($_POST['template_hint'] ?? ''));
        if ($hint !== '' && !in_array($hint, array_map(static fn($t) => $t->key, $svc->templates()), true)) {
            $hint = '';
        }
        $posted = is_array($_POST['limits'] ?? null) ? $_POST['limits'] : [];
        $limits = [];
        foreach (['max_rows', 'ask_credits'] as $k) {
            $n = (int) preg_replace('/[^\d]/', '', (string) ($posted[$k] ?? ''));
            if ($n > 0) { $limits[$k] = $n; }
            // The field emptied (or "no limit" typed): that limit lifted (SearchState::NO_ROW_LIMIT, NO_CREDIT_LIMIT); time never is.
            elseif (self::noLimit($posted, $k)) { $limits[$k === 'max_rows' ? \App\Lib\Harvester\Domain\SearchState::NO_ROW_LIMIT : \App\Lib\Harvester\Domain\SearchState::NO_CREDIT_LIMIT] = true; }
        }
        // The run's time limit ("Stop after"): refused when it cannot be read or is not from a minute to 72 hours, as the API
        // refuses it; saved (marked as set: TimeLimit::onBudget) only when it is not the default, so a search left at the
        // default sets none and keeps whatever the default becomes.
        $seconds = self::postedSeconds($posted);
        if ($seconds === false) {
            return $this->redirectTo(self::back('time_limit', $prompt));
        }
        if ($seconds !== null && $seconds !== \App\Lib\Harvester\Domain\TimeLimit::DEFAULT_SECONDS) { $limits['max_seconds'] = $seconds; }
        // Hosted and not ready (no AI key, no php for the workers): refused before the search is made, and logged.
        if (\App\Lib\Edition\Extensions::operations()->readinessRefuse('new search')) {
            return $this->redirectTo(self::back('unavailable', $prompt));
        }
        // Planning a new search spends LLM calls: refuse it once the monthly LLM budget is spent.
        if ($svc->llmBudget()?->workspaceReached($this->resolveWorkspace()->id)) {
            return $this->redirectTo(self::back('llm_budget', $prompt));
        }
        try {
            $ds = $svc->createFromPrompt($this->resolveWorkspace(), $prompt, $hint !== '' ? $hint : null, $limits,
                is_array($_POST['columns'] ?? null) ? $_POST['columns'] : []);
        } catch (\App\Lib\Harvester\Policy\ContentRefused $e) {
            // The usage policy refuses it (the content check): nothing was made. Home says why, with the request kept in the box:
            // kept on the server (PolicyFlash), never in the URL. Longer than the check reads: said plainly (too_long).
            // Longer than Home takes (12,000 characters, the check's own limit: RunService::assertRequestLength): said with that limit.
            return $this->redirectTo($e->tooLong() ? $this->flashBack('too_long', $prompt, ['limit' => (string) $e->limit])
                : $this->flashBack('refused', $prompt, ['category' => $e->category(), 'check' => $e->requestId()]));
        } catch (\App\Lib\Harvester\Policy\PolicyUnavailable) {
            // The check could not decide: it fails closed, nothing was made. The text was not checked, so it stays off the URL too.
            return $this->redirectTo($this->flashBack('policy_unavailable', $prompt));
        } catch (\InvalidArgumentException) {
            return $this->redirectTo('/?error=empty');
        }
        return $this->redirectTo('/datasets/' . $ds->id);
    }

    /** GET /searches/palette.json: [{id, name, state, rows}] for the palette. */
    public function palette(): string
    {
        $out = [];
        foreach ((new SearchListing(RunServiceProvider::resolve()))->all($this->resolveWorkspace()) as $s) {
            $out[] = ['id' => $s['id'], 'name' => $s['label'], 'state' => $s['pill'], 'rows' => $s['rows']];
        }
        return $this->json($out);
    }
}
