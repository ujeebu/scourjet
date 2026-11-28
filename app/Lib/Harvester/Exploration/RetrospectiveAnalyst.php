<?php
namespace App\Lib\Harvester\Exploration;

use App\Lib\Harvester\Llm\Llm;

/**
 * Turns a run's retrospective (deterministic outcome data) into an updated
 * ExplorationProfile — proposing structurally-different new avenues and marking
 * drained sources to avoid. One LLM call per run end.
 */
final class RetrospectiveAnalyst
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'exhausted_sources' => ['type' => 'array', 'items' => ['type' => 'string']],
            'untapped_avenues' => ['type' => 'array', 'items' => ['type' => 'string']],
            'coverage_notes' => ['type' => 'string'],
            'avoid_queries' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        // No 'required' — ExplorationProfile::fromArray defaults; a missing field must not crash.
    ];

    public function __construct(private readonly Llm $llm, private readonly string $model) {}

    /** @param array<string,mixed> $retrospective */
    public function analyze(string $objective, array $retrospective, ExplorationProfile $prior): ExplorationProfile
    {
        $system = 'You analyze a web-harvest run that has finished (often on a plateau — it ran out of NEW '
            . 'results, not budget). The retrospective lists `sources` (domains that produced rows), '
            . '`tried_queries`, coverage gaps, and the target `languages`. Decide: '
            . '(1) exhausted_sources — domains already fully harvested, to deprioritize; '
            . '(2) untapped_avenues — concrete, ready-to-run search queries pursuing STRUCTURALLY DIFFERENT '
            . 'directions (other sources/domains, registries or authorities, finer-grained or alternate query angles, '
            . 'individual record pages). IMPORTANT: write avenues/queries in the target '
            . 'LANGUAGES (use the languages of the objective\'s scope), NOT English. Do NOT re-propose tried_queries or '
            . 'minor rephrasings of them — those already ran; if a tried query pattern clearly yielded little '
            . '(its source is not in `sources`), put it in avoid_queries. Be genuinely novel each cycle. '
            . 'Also note coverage_notes (thin fields). Merge with the prior exploration profile.';
        $user = "OBJECTIVE: {$objective}\n"
            . 'RUN RETROSPECTIVE: ' . json_encode($retrospective, JSON_UNESCAPED_UNICODE) . "\n"
            . 'PRIOR EXPLORATION PROFILE: ' . json_encode($prior->toArray(), JSON_UNESCAPED_UNICODE) . "\n";

        $out = $this->llm->extract(self::SCHEMA, [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ], ['model' => $this->model]);

        return ExplorationProfile::fromArray($out);
    }
}
