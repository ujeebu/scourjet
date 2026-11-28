<?php
namespace App\Lib\Harvester\Gate;

use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Row;
use App\Lib\Harvester\Steering\SteeringProfile;

/**
 * Deterministic keeper. No LLM. Trusts the targeted source + validators: keeps any
 * named row, applies the steering profile's hard exclude-rules for free, and decides
 * escalation (a required/high-priority field is missing and there's a URL to fetch).
 * The LLM judge is reserved for applying learned human preferences on top of this.
 */
final class RowGate
{
    /** @param list<string> $escalationFields fields whose absence (with a url present) triggers escalation */
    public function __construct(
        private readonly JobConfig $config,
        private readonly SteeringProfile $steering,
        private readonly array $escalationFields = [],
    ) {}

    public function assess(Row $row): GateDecision
    {
        if (!$this->hasIdentity($row)) {
            $identityFields = array_filter($this->config->schema(), static fn($f) => $f->role === 'identity');
            $reason = $identityFields !== [] ? 'no identity field' : 'no name';
            return new GateDecision(false, false, $reason);
        }
        if ($this->steering->shouldExclude($row->data)) {
            return new GateDecision(false, false, 'steering exclude rule');
        }

        $escalate = false;
        if ($row->detailUrl() !== null) {
            foreach ($this->escalationFields as $fn) {
                if (empty($row->data[$fn])) {
                    $escalate = true;
                    break;
                }
            }
        }
        return new GateDecision(true, $escalate);
    }

    /**
     * Returns true when the row has at least one non-empty identity value.
     * Uses schema identity-role fields when declared; falls back to the legacy `name` check
     * for configs that pre-date role support.
     */
    private function hasIdentity(Row $row): bool
    {
        $identityFields = array_filter($this->config->schema(), static fn($f) => $f->role === 'identity');
        if ($identityFields !== []) {
            foreach ($identityFields as $f) {
                if (!empty($row->data[$f->name])) {
                    return true;
                }
            }
            return false;
        }
        // Back-compat: no identity-role fields declared — use the legacy 'name' key.
        return !empty($row->data['name']);
    }
}
