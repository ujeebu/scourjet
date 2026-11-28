<?php
namespace App\Lib\Harvester\Domain;

final class FeedbackDraft
{
    /**
     * @param string $summary          High-level summary from the LLM critic
     * @param string $blanketGuidance  General directives for the next run
     * @param array  $patternRules     Generalizable field-matching rules
     * @param array  $rowMarks         Per-row marks (row_id, action, reason)
     */
    public function __construct(
        public readonly string $summary,
        public readonly string $blanketGuidance,
        public readonly array $patternRules,
        public readonly array $rowMarks,
    ) {}

    public static function fromArray(array $a): self
    {
        return new self(
            summary:         (string) ($a['summary'] ?? ''),
            blanketGuidance: (string) ($a['blanket_guidance'] ?? $a['blanketGuidance'] ?? ''),
            patternRules:    array_values((array) ($a['pattern_rules'] ?? $a['patternRules'] ?? [])),
            rowMarks:        array_values((array) ($a['row_marks'] ?? $a['rowMarks'] ?? [])),
        );
    }

    public function toArray(): array
    {
        return [
            'summary'          => $this->summary,
            'blanket_guidance' => $this->blanketGuidance,
            'pattern_rules'    => $this->patternRules,
            'row_marks'        => $this->rowMarks,
        ];
    }
}
