<?php
namespace App\Lib\Harvester\Judge;

final class Verdict
{
    /** @param list<string> $missingFields */
    public function __construct(
        public readonly float $completeness,
        public readonly bool $onTarget,
        public readonly bool $plausible,
        public readonly float $confidence,
        public readonly array $missingFields,
        public readonly bool $escalate,
        public readonly string $subject = '',
        public readonly float $subjectConfidence = 0.0,
        public readonly string $subjectQuote = '',
        public readonly string $subjectReason = '',
    ) {}

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(
            completeness: (float) ($a['completeness'] ?? 0),
            onTarget: (bool) ($a['on_target'] ?? false),
            plausible: (bool) ($a['plausible'] ?? false),
            confidence: (float) ($a['confidence'] ?? 0),
            missingFields: array_values(array_map('strval', (array) ($a['missing_fields'] ?? []))),
            escalate: (bool) ($a['escalate'] ?? false),
            // Whether the row is about the request's subject (SubjectCheck): yes, no or unsure; '' unanswered.
            subject: in_array($a['on_subject'] ?? null, ['yes', 'no', 'unsure'], true) ? (string) $a['on_subject'] : '',
            subjectConfidence: (float) ($a['subject_confidence'] ?? 0),
            subjectQuote: is_scalar($a['subject_quote'] ?? null) ? trim((string) $a['subject_quote']) : '',
            subjectReason: is_scalar($a['subject_reason'] ?? null) ? trim((string) $a['subject_reason']) : '',
        );
    }
}
