<?php
namespace App\Lib\Harvester\Steering;

use App\Lib\Harvester\Llm\Llm;

/**
 * Post-cycle review: ScourJet's own LLM looks at what a finished cycle collected -
 * field coverage, where rows came from, signs of plateau - and proposes how the
 * NEXT cycle could do better (new queries, seed sources, notes). Derived purely
 * from the cycle's data and objective (no operator input). On-demand, so it only
 * spends when the user asks; the user edits the output before it drafts a plan.
 */
final class CycleReviewer
{
    public function __construct(private readonly Llm $llm, private readonly string $model) {}

    /**
     * @param array<string,mixed> $stats {rows:int, coverage_pct:array<string,int>, sources:array<string,int>}
     * @param list<array<string,mixed>> $sampleRows
     * @param list<string> $currentQueries
     * @param list<string> $excludedHosts hosts ScourJet cannot mine (social/maps/blocklist)
     * @param array{kept_hosts?:list<string>, cut_hosts?:list<string>, cut_reasons?:list<string>, guidance?:string} $feedback
     *        the operator's keep/cut signal on already-collected rows — the strongest steer there is
     * @return array{insights:list<string>, suggested_queries:list<string>, suggested_seeds:list<string>, notes:string}
     */
    /** @param int $maxTokens the answer's output room (0: the client's own); a longer answer is cut and fails */
    public function review(string $objective, array $schemaFields, array $stats, array $sampleRows, array $currentQueries, array $excludedHosts = [], array $feedback = [], int $maxTokens = 0): array
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'insights'          => ['type' => 'array', 'items' => ['type' => 'string']],
                'suggested_queries' => ['type' => 'array', 'items' => ['type' => 'string']],
                'suggested_seeds'   => ['type' => 'array', 'items' => ['type' => 'string']],
                'notes'             => ['type' => 'string'],
            ],
            'required' => ['insights', 'suggested_queries'],
        ];

        $system = 'You review a finished web-data harvest cycle and advise how the NEXT cycle could collect more, '
            . 'higher-quality, on-target rows. Be concrete and specific to the objective and what was actually collected. '
            . 'insights: 2-5 short factual observations (coverage gaps vs the schema, which sources produced rows, signs of '
            . 'plateau/exhaustion). '
            . 'suggested_queries / suggested_seeds MUST be ACTIONABLE for this engine, which mines structured DIRECTORIES, '
            . 'registries and listing sites - NOT social media or maps. NEVER suggest excluded_hosts or any social/map host '
            . '(LinkedIn, Facebook, Instagram, X/Twitter, YouTube, TikTok, Pinterest, Google/Apple Maps, Waze) - the engine '
            . 'cannot extract rows from them. The hosts in stats.sources are ALREADY mined/drained; do not re-suggest them - '
            . 'propose DIFFERENT, new directories/registries/association lists, nearby areas, or language/synonym variants. '
            . 'Never repeat current_queries. suggested_seeds: specific NEW directory/listing URLs worth seeding directly. '
            . 'notes: optional schema/field advice (e.g. a field rarely available on these sources). Do not invent data. '
            . 'OPERATOR FEEDBACK (if present) is the strongest signal: feedback.kept_hosts are sources the operator '
            . 'judged GOOD - lean toward more sources of that kind and similar queries. feedback.cut_hosts are sources '
            . 'they REJECTED - avoid them and anything similar, and treat feedback.cut_reasons as quality criteria to '
            . 'screen suggestions against. feedback.guidance is their note - honor it.';

        $context = [
            'objective'       => $objective,
            'schema_fields'   => $schemaFields,
            'stats'           => $stats,
            'already_mined_hosts' => array_keys((array) ($stats['sources'] ?? [])),
            'excluded_hosts'  => array_values($excludedHosts),
            'current_queries' => $currentQueries,
            'sample_rows'     => array_slice($sampleRows, 0, 12),
        ];
        // Only attach feedback keys that carry signal, so the model isn't handed empty arrays.
        $fb = array_filter([
            'kept_hosts'  => array_values((array) ($feedback['kept_hosts'] ?? [])),
            'cut_hosts'   => array_values((array) ($feedback['cut_hosts'] ?? [])),
            'cut_reasons' => array_values((array) ($feedback['cut_reasons'] ?? [])),
            'guidance'    => trim((string) ($feedback['guidance'] ?? '')),
        ], static fn($v): bool => $v !== [] && $v !== '');
        if ($fb !== []) { $context['feedback'] = $fb; }

        $out = $this->llm->extract($schema, [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => "CYCLE DATA:\n" . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)],
        ], ['model' => $this->model] + ($maxTokens > 0 ? ['max_tokens' => $maxTokens] : []));

        $list = static fn($v): array => array_values(array_filter(array_map(
            static fn($x): string => trim((string) $x),
            is_array($v) ? $v : []
        ), static fn(string $s): bool => $s !== ''));

        return [
            'insights'          => $list($out['insights'] ?? []),
            'suggested_queries' => $list($out['suggested_queries'] ?? []),
            'suggested_seeds'   => $list($out['suggested_seeds'] ?? []),
            'notes'             => trim((string) ($out['notes'] ?? '')),
        ];
    }
}
