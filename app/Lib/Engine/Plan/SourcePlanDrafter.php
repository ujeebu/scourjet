<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan;

use App\Lib\Engine\Log\PlanningEvents;
use App\Lib\Engine\Log\PlanningFacts;
use App\Lib\Engine\Memory\SourceMemory;
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\PlanVersion;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Llm\SpendProbe;
use App\Lib\Harvester\Service\PlanDrafter;

/**
 * Engine v2's planner (source-selection 6.1 and 6.2, the operator's steps 1 and 2): one call on the deciding model, the
 * strongest one, picks the tools, the search terms and the sites from the request, the setup's structure, the arsenal
 * and what past searches remember; then a tool for each site. Code checks the answer (PlanCheck); an answer that fails
 * the check is asked once more, then v1's planner drafts the plan, and the plan card says so. With the planning log on
 * (Engine\Log), each plan drafted is recorded: its ranked actions, the call's cost, a fallback and why.
 */
final class SourcePlanDrafter implements PlanDrafter
{
    public const PURPOSE = 'source_plan';

    public function __construct(
        private readonly Llm $llm,
        private readonly string $model,
        private readonly PlanDrafter $fallback,
        private readonly Arsenal $arsenal,
        private readonly ?SourceMemory $memory = null,
        /** Reviewed plans of similar requests, shown to the model (the plan review's learning); none by default. */
        private readonly ?PlanExamples $examples = null,
        /** The storage whose planning log records each plan drafted (Engine\Log; null: none). */
        private readonly ?string $logStorage = null,
        /** What earlier searches measured of reading hosts' pages, told to the model and applied by the check (the parked read_failure_feedback; null: off). */
        private readonly ?\App\Lib\Engine\Access\ReadFacts $reads = null,
        /** The playbook: its text in the prompt, the patterns the model names composed and checked (the parked playbook_parts; null: off). */
        private readonly ?Playbook\Playbooks $playbooks = null,
        /**
         * Where a search's quick first answer comes from (the parked scout_answer: Scout\Scout::source; null: none): its section in
         * the prompt, its cited addresses verified in the check, its cited pages in the plan (v2.scout) for the pass to read.
         */
        private readonly ?\App\Lib\Engine\Scout\ScoutSource $scout = null,
    ) {}

    public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array
    {
        $log = PlanningEvents::open($this->logStorage, $d->workspaceId, $d->id);
        $how = ['tries' => 0, 'why' => null, 'kind' => '', 'deciding_usd' => null];
        if ($log === null) { return $this->drafted($d, $previous, $hints, $how); }
        // The planning log is on: the call's answer is recorded with what it cost (its own probe: the AI it and a fallback spent).
        $probe = SpendProbe::start();
        $search = is_string($d->search['id'] ?? null) && $d->search['id'] !== '' ? (string) $d->search['id'] : null;
        try {
            $body = $this->drafted($d, $previous, $hints, $how, $probe);
        } catch (\Throwable $e) {
            $usd = $probe->stop();
            $log->write('plan', ['dataset_id' => $d->id, 'error_type' => PlanningEvents::errorType($e), 'tries' => $how['tries'],
                'cost_usd' => round($usd, 6), 'calls' => $probe->calls(), 'fallback' => $how['why'] !== null, 'fallback_kind' => $how['kind'] ?: null], $search);
            throw $e;
        }
        $usd = $probe->stop();
        try {
            $log->write('plan', PlanningFacts::plan($d, $body, $usd, $probe->calls(), $how['tries'], $how['why'], $how['kind'])
                + ($how['deciding_usd'] !== null ? ['deciding_usd' => round((float) $how['deciding_usd'], 6)] : []), $search);
        } catch (\Throwable $e) {
            $log->failed($e);
        }
        return $body;
    }

    /**
     * The plan: the deciding model's, checked, asked once more when it fails the checks; else v1's, saying why.
     *
     * @param array{tries: int, why: ?string, kind: string, deciding_usd: ?float} $how what happened, for the planning log
     * @return array<string, mixed>
     */
    private function drafted(Dataset $d, ?PlanVersion $previous, string $hints, array &$how, ?SpendProbe $probe = null): array
    {
        $max = max(1, (int) Thresholds::get('plan.max_actions'));
        // The tools of this search's providers (hosted: Ujeebu's; self-hosted: the ones configured), and its request for the
        // sites listed (the parked tools_relevant_sites): told to the model, checked, and written into the plan body.
        $arsenal = $this->arsenal->forSearch($d);
        // A quick first answer to the request (scout_answer; none: the prompt and the plan are as they were).
        $scout = $this->scoutAnswer($d);
        $messages = SourcePlanPrompt::messages($d, $arsenal, $this->memory?->lines($d) ?? [], $max, $previous, $hints, $this->examples($d),
            $this->reads?->lines() ?? [], $this->playbooks?->promptText(), $scout);
        // A pass's credits: the search's credit limit, or the engine's default pass with no limit (SearchState::NO_CREDIT_LIMIT).
        $passCredits = !empty($d->budget[\App\Lib\Harvester\Domain\SearchState::NO_CREDIT_LIMIT]) ? \App\Lib\Harvester\JobConfig::DEFAULT_MAX_CREDITS : (int) ($d->budget['max_credits'] ?? 0);
        $check = new PlanCheck($arsenal, $max, $this->reads, $passCredits, $scout !== null && $scout->searched ? $scout->citedKeys() : []);
        $request = $d->objective . ' ' . implode(' ', array_map('strval', (array) ($d->sources['seed_urls'] ?? [])));
        // Its output room, so its worst cost is a real one (plan.max_output_tokens): an answer cut there fails and v1's planner drafts.
        $opts = ['model' => $this->model, 'temperature' => 0.0, 'max_tokens' => max(1, (int) Thresholds::get('plan.max_output_tokens'))];
        $why = 'no answer';
        $kind = 'no_answer';
        for ($try = 0; $try < 2; $try++) {
            $how['tries'] = $try + 1;
            try {
                $answer = $this->llm->extract(SourcePlanPrompt::schema($this->playbooks !== null, $arsenal->crawls(), $arsenal->dataApis() !== []), $messages, $opts);
            } catch (\Throwable $e) {
                $why = 'the planning model failed (' . $e::class . ')';
                $kind = 'model_failed';
                break;
            }
            if ($answer === []) { $why = 'the planning model gave no answer'; $kind = 'no_answer'; break; }
            $plan = SourcePlan::fromAnswer($answer);
            // The patterns the model named, composed (unknown ones left out, none: the generic one): the check applies their parts.
            $book = $this->playbooks?->compose($plan->patterns);
            $plan = $check->check($book !== null ? $plan->withPatterns($book->patterns) : $plan, $request, $book, self::ownLanguage($d));
            if (!$check->retry()) {
                return self::withScout($plan->toBody($d->sources, self::base($d), $arsenal, $this->model), $scout);
            }
            $why = 'its plan failed the checks: ' . implode('; ', $check->notes() ?: ['too few usable actions']);
            $kind = 'checks_failed';
            $messages[] = ['role' => 'assistant', 'content' => (string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
            $messages[] = ['role' => 'user', 'content' => 'That plan failed the checks (' . implode('; ', $check->notes() ?: ['too few usable actions'])
                . '). Answer again, using only the tools and sites listed.'];
        }
        // v1's planner drafts it instead, and the plan says so.
        $how = ['why' => $why, 'kind' => $kind, 'deciding_usd' => $probe?->usd()] + $how;
        $body = $this->fallback->draft($d, $previous, $hints);
        $body['v2'] = ['model' => $this->model, 'fallback' => 'Planned by the earlier planner: ' . $why];
        // The first answer's rows are candidates whichever planner planned: their pages are read in the pass all the same.
        return self::withScout($body, $scout);
    }

    /**
     * The search's quick first answer, with scout_answer on and a source: null when off, none, or its source failed (planning
     * never fails for it; the log says why).
     */
    private function scoutAnswer(Dataset $d): ?\App\Lib\Engine\Scout\ScoutAnswer
    {
        if ($this->scout === null || !\App\Lib\Engine\Scout\Scout::on()) { return null; }
        try {
            $a = $this->scout->answer($d);
        } catch (\Throwable $e) {
            error_log('SJ source plan: the first answer was left out: ' . $e::class . ': ' . $e->getMessage());
            return null;
        }
        return $a !== null && $a->rows !== [] ? $a : null;
    }

    /**
     * The plan body with the first answer's cited pages for the pass to read (v2.scout: Scout\ScoutAnswer::toBody, at most
     * scout.max_pages); as it is without one.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function withScout(array $body, ?\App\Lib\Engine\Scout\ScoutAnswer $scout): array
    {
        if ($scout === null) { return $body; }
        $body['v2'] = (array) ($body['v2'] ?? []) + ['scout' => $scout->toBody(max(0, (int) Thresholds::get('scout.max_pages')))];
        return $body;
    }

    /**
     * The reviewed plans of requests like this one: none when there is no source, and none when it cannot be read (planning
     * never fails for the review's files; the log says why).
     *
     * @return list<array{request: string, fixes: list<array{part: string, proposed: string, take: string}>}>
     */
    private function examples(Dataset $d): array
    {
        if ($this->examples === null) { return []; }
        try {
            return $this->examples->for($d);
        } catch (\Throwable $e) {
            error_log('SJ source plan: the reviewed examples were left out: ' . $e::class . ': ' . $e->getMessage());
            return [];
        }
    }

    /** The search's own language: the one its actions with no language of their own are searched in (serp_lang, its first). */
    private static function ownLanguage(Dataset $d): string
    {
        $l = $d->sources['serp_lang'] ?? $d->sources['request_language'] ?? '';
        return is_array($l) ? (string) (reset($l) ?: '') : (is_scalar($l) ? (string) $l : '');
    }

    /** What the body keeps of the setup's structure (entity type and terms, the request's reading, the item). @return array<string, mixed> */
    private static function base(Dataset $d): array
    {
        $s = $d->sources;
        return array_filter([
            'entity_type' => is_string($s['entity_type'] ?? null) ? $s['entity_type'] : null,
            'entity_terms' => is_array($s['entity_terms'] ?? null) ? array_values($s['entity_terms']) : null,
            'understanding' => is_array($s['understanding'] ?? null) ? $s['understanding'] : null,
            'item' => is_array($s['item'] ?? null) ? $s['item'] : null,
        ], static fn($v): bool => $v !== null);
    }
}
