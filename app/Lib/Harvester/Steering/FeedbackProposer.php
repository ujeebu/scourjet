<?php
namespace App\Lib\Harvester\Steering;

use App\Lib\Harvester\Feedback\RowAggregates;
use App\Lib\Harvester\Llm\Llm;

/**
 * AI critic that produces systemic data-quality feedback over aggregate statistics + a sample.
 * Never receives the full row set — only the pre-computed aggregates (which cap the sample at 30).
 */
final class FeedbackProposer
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'summary' => ['type' => 'string'],
            'blanket_guidance' => ['type' => 'string'],
            'pattern_rules' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'action'   => ['type' => 'string'],
                        'field'    => ['type' => 'string'],
                        'equals'   => ['type' => 'string'],
                        'contains' => ['type' => 'string'],
                        'reason'   => ['type' => 'string'],
                    ],
                    'required' => ['action', 'reason'],
                ],
            ],
            'row_marks' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'row_id' => ['type' => 'integer'],
                        'action' => ['type' => 'string'],
                        'reason' => ['type' => 'string'],
                    ],
                    'required' => ['row_id', 'action', 'reason'],
                ],
            ],
        ],
        'required' => ['summary', 'blanket_guidance', 'pattern_rules', 'row_marks'],
    ];

    public function __construct(private readonly Llm $llm, private readonly string $model) {}

    /**
     * @param list<array<string,mixed>> $rows
     * @param list<string> $schemaFieldNames
     * @param array{ai_row_feedback:string,ai_row_threshold:int,max_ai_rows:int} $feedbackConfig
     * @param int $maxTokens the answer's output room (0: the client's own); a longer answer is cut and fails
     * @return array{summary:string, blanket_guidance:string,
     *               pattern_rules:list<array<string,mixed>>, row_marks:list<array<string,mixed>>}
     */
    public function propose(
        string $objective,
        array  $rows,
        array  $schemaFieldNames,
        array  $feedbackConfig,
        int    $maxTokens = 0
    ): array {
        $agg = RowAggregates::of($rows, $schemaFieldNames);

        $mode     = $feedbackConfig['ai_row_feedback'] ?? 'auto';
        $threshold = (int) ($feedbackConfig['ai_row_threshold'] ?? 300);
        $maxRows  = (int) ($feedbackConfig['max_ai_rows'] ?? 50);

        $rowLevel = match ($mode) {
            'on'   => true,
            'off'  => false,
            default => $agg['count'] <= $threshold,  // 'auto'
        };

        $system = 'You are a data-quality critic for a web-harvested dataset. '
            . 'From the AGGREGATE STATS and a SAMPLE (not the full set), identify systemic quality issues '
            . 'and propose: (1) pattern_rules — generalizable rules with action ∈ exclude|correct|boost '
            . '(e.g. correct rows whose name resembles the site host; exclude off-target rows); '
            . '(2) blanket_guidance — general directives for the next run (e.g. vary SERP terms, prefer ...); '
            . '(3) a concise summary. '
            . 'Only when row-level marking is requested, also propose row_marks for specific suspicious rows.';

        // Build the candidate suspicious row indices for row-level marking
        $suspiciousIndices = [];
        if ($rowLevel) {
            // Collect name_like_host indices
            foreach ($agg['name_like_host'] as $idx) {
                $suspiciousIndices[$idx] = true;
            }
            // Collect dup_group members
            foreach ($agg['dup_groups'] as $group) {
                foreach ($group as $idx) {
                    $suspiciousIndices[$idx] = true;
                }
            }
            // Collect lowest-coverage rows: rows missing the most fields
            $coverages = [];
            foreach ($rows as $idx => $row) {
                $missing = 0;
                foreach ($schemaFieldNames as $field) {
                    $val = $row[$field] ?? null;
                    if ($val === null || $val === '' || $val === false) {
                        $missing++;
                    }
                }
                if ($missing > 0) {
                    $coverages[$idx] = $missing;
                }
            }
            arsort($coverages);
            foreach (array_slice(array_keys($coverages), 0, 20) as $idx) {
                $suspiciousIndices[$idx] = true;
            }
        }

        $user = "OBJECTIVE: {$objective}\n"
            . "ROW_LEVEL_MARKING_REQUESTED: " . ($rowLevel ? 'yes' : 'no') . "\n"
            . "AGGREGATE_STATS: " . json_encode($agg, JSON_UNESCAPED_UNICODE) . "\n"
            . ($rowLevel
                ? "SUSPICIOUS_ROW_INDICES (subset to consider for row_marks): "
                    . json_encode(array_keys($suspiciousIndices), JSON_UNESCAPED_UNICODE) . "\n"
                : '');

        $out = $this->llm->extract(self::SCHEMA, [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ], ['model' => $this->model] + ($maxTokens > 0 ? ['max_tokens' => $maxTokens] : []));

        /** @var list<array<string,mixed>> $patternRules */
        $patternRules = (array) ($out['pattern_rules'] ?? []);
        /** @var list<array<string,mixed>> $rowMarks */
        $rowMarks = (array) ($out['row_marks'] ?? []);

        if (!$rowLevel) {
            $rowMarks = [];
        } elseif (count($rowMarks) > $maxRows) {
            $rowMarks = array_slice($rowMarks, 0, $maxRows);
        }

        return [
            'summary'          => (string) ($out['summary'] ?? ''),
            'blanket_guidance' => (string) ($out['blanket_guidance'] ?? ''),
            'pattern_rules'    => array_values($patternRules),
            'row_marks'        => array_values($rowMarks),
        ];
    }
}
