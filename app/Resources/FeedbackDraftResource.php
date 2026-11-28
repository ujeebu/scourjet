<?php

namespace App\Resources;

use Taphra\ApiResource;

class FeedbackDraftResource extends ApiResource
{
    public function transform(array $row): array
    {
        // FeedbackDraft::toArray() uses snake_case keys:
        // summary, blanket_guidance, pattern_rules, row_marks
        return [
            'summary'         => $row['summary'],
            'blanketGuidance' => $row['blanket_guidance'] ?? ($row['blanketGuidance'] ?? ''),
            'patternRules'    => $row['pattern_rules'] ?? ($row['patternRules'] ?? []),
            'rowMarks'        => $row['row_marks'] ?? ($row['rowMarks'] ?? []),
        ];
    }
}
