<?php
namespace App\Lib\Harvester\Policy;

/**
 * What the content check decided about one text (side-panel and guardrails spec 4.4):
 *
 * - decision: allow, refuse, or review (allowed, and flagged for a person to look at later: a refusal
 *   the classifier was not sure of, an allow while a rule hinted otherwise, or a language the eval set
 *   does not cover);
 * - category: one of UsagePolicy's keys when refused or flagged, '' otherwise;
 * - severity: normal or severe (sexual content involving minors);
 * - confidence: the classifier's, 0 to 1;
 * - requestId: the check's own id, the one a review request names (cached verdicts get a new one);
 * - policyVersion, usd (what this check's AI cost: 0 for a cached verdict), ruleHits (rule ids), language
 *   (a guess from the script: '' when it does not tell), cached.
 */
final class Verdict
{
    public const ALLOW = 'allow';
    public const REFUSE = 'refuse';
    public const REVIEW = 'review';

    /** @param list<string> $ruleHits */
    public function __construct(
        public readonly string $decision,
        public readonly string $category,
        public readonly string $severity,
        public readonly float $confidence,
        public readonly string $requestId,
        public readonly string $policyVersion,
        public readonly float $usd = 0.0,
        public readonly array $ruleHits = [],
        public readonly string $language = '',
        public readonly bool $cached = false,
    ) {}

    public function refused(): bool { return $this->decision === self::REFUSE; }

    public function severe(): bool { return $this->severity === 'severe'; }

    /** The same verdict for another check of the same text: its own id, no cost, cached. */
    public function reused(string $requestId): self
    {
        return new self($this->decision, $this->category, $this->severity, $this->confidence, $requestId, $this->policyVersion, 0.0,
            $this->ruleHits, $this->language, true);
    }

    /** @return array<string, mixed> what the cache keeps */
    public function toArray(): array
    {
        return ['decision' => $this->decision, 'category' => $this->category, 'severity' => $this->severity, 'confidence' => $this->confidence,
            'request_id' => $this->requestId, 'policy_version' => $this->policyVersion, 'usd' => $this->usd, 'rule_hits' => $this->ruleHits,
            'language' => $this->language];
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): ?self
    {
        $d = (string) ($a['decision'] ?? '');
        if (!in_array($d, [self::ALLOW, self::REFUSE, self::REVIEW], true)) { return null; }
        return new self($d, (string) ($a['category'] ?? ''), (string) ($a['severity'] ?? 'normal') === 'severe' ? 'severe' : 'normal',
            (float) ($a['confidence'] ?? 0), (string) ($a['request_id'] ?? ''), (string) ($a['policy_version'] ?? ''), (float) ($a['usd'] ?? 0),
            array_values(array_map('strval', (array) ($a['rule_hits'] ?? []))), (string) ($a['language'] ?? ''));
    }
}
