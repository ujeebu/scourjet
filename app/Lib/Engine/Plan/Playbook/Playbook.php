<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan\Playbook;

/**
 * The playbook parts one request's plan combines (Playbooks::compose): its patterns, their parts, and what the parts say of
 * each search tool. Where two parts weigh one tool, the more favourable weight holds (a preference never stacks into a ban),
 * and the tool keeps the discovery role when any part gives it that role.
 */
final class Playbook
{
    /**
     * @param list<string> $patterns the patterns combined
     * @param array<string, array<string, mixed>> $parts by id
     */
    public function __construct(public readonly array $patterns, public readonly array $parts, public readonly bool $generic = false) {}

    /** The prior factor the parts give a plan tool (1 when none weighs it). */
    public function factor(string $tool): float
    {
        $best = null;
        foreach ($this->parts as $p) {
            $f = $p['families'][$tool]['prior_factor'] ?? null;
            if (is_int($f) || is_float($f)) { $best = $best === null ? (float) $f : max($best, (float) $f); }
        }
        return $best ?? 1.0;
    }

    /** The role the parts give a plan tool: verification only when every part that names it says so (null: none names it). */
    public function role(string $tool): ?string
    {
        $roles = [];
        foreach ($this->parts as $p) {
            if (is_string($p['families'][$tool]['role'] ?? null)) { $roles[] = $p['families'][$tool]['role']; }
        }
        if ($roles === []) { return null; }
        return in_array('discovery', $roles, true) ? 'discovery' : 'verification';
    }

    /** The part that gives a tool the verification role, with its version (for the plan's note). */
    public function verificationPart(string $tool): ?string
    {
        foreach ($this->parts as $id => $p) {
            if (($p['families'][$tool]['role'] ?? null) === 'verification') { return $id . ' v' . (int) ($p['version'] ?? 1); }
        }
        return null;
    }

    /** @return array<string, int> each part's version, as the plan records what it was planned with */
    public function versions(): array
    {
        return array_map(static fn(array $p): int => (int) ($p['version'] ?? 1), $this->parts);
    }
}
