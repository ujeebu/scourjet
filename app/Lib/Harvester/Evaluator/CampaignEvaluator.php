<?php
namespace App\Lib\Harvester\Evaluator;

use App\Lib\Harvester\Llm\Llm;

final class CampaignEvaluator
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'next_queries' => ['type' => 'array', 'items' => ['type' => 'string']],
            'diminishing_returns' => ['type' => 'boolean'],
            'notes' => ['type' => 'string'],
        ],
        // No 'required' — EvaluatorVerdict::fromArray defaults; a missing field must not crash a run.
    ];

    public function __construct(private readonly Llm $llm, private readonly string $model) {}

    /**
     * @param array<string,mixed> $stats e.g. {total_rows, iteration}
     * @param array<string,mixed> $context e.g. {used_queries, sample_rows}
     */
    public function evaluate(string $objective, array $stats, array $context = []): EvaluatorVerdict
    {
        $system = 'You steer a web-data harvest. Given the objective and progress so far, propose NEW, '
            . 'non-duplicate search queries that would surface more on-target results (e.g. synonyms, '
            . 'language variants, alternate phrasings, untapped sources). PROGRESS includes per-field "coverage" '
            . '(fraction of rows that have each field). If a required/important field has LOW coverage '
            . '(e.g. phone near 0), prefer queries/sources likely to expose that field (directories that '
            . 'publish phone numbers, the businesses\' own sites). If coverage looks exhausted across the '
            . 'board, set diminishing_returns=true and return an empty next_queries.';
        $user = "OBJECTIVE: {$objective}\n"
            . 'PROGRESS: ' . json_encode($stats, JSON_UNESCAPED_UNICODE) . "\n"
            . 'CONTEXT: ' . json_encode($context, JSON_UNESCAPED_UNICODE) . "\n";

        $out = $this->llm->extract(self::SCHEMA, [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ], ['model' => $this->model]);

        return EvaluatorVerdict::fromArray($out);
    }
}
