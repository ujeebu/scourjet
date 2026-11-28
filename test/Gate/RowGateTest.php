<?php
namespace App\Test\Gate;

use App\Lib\Harvester\Gate\RowGate;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Row;
use App\Lib\Harvester\Steering\SteeringProfile;
use PHPUnit\Framework\TestCase;

class RowGateTest extends TestCase
{
    private function gate(array $escalationFields, ?SteeringProfile $steering = null): RowGate
    {
        $config = JobConfig::fromArray([
            'objective' => 'x',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true]],
        ]);
        return new RowGate($config, $steering ?? SteeringProfile::empty(), $escalationFields);
    }

    /** Build a gate whose schema uses a non-English identity field. */
    private function gateWithIdentityField(string $identityFieldName, array $escalationFields = []): RowGate
    {
        $config = JobConfig::fromArray([
            'objective' => 'x',
            'schema' => [
                ['name' => $identityFieldName, 'type' => 'string', 'required' => true, 'role' => 'identity'],
                ['name' => 'telefon', 'type' => 'phone', 'role' => 'contact'],
            ],
        ]);
        return new RowGate($config, SteeringProfile::empty(), $escalationFields);
    }

    public function test_drops_rows_without_a_name(): void
    {
        $d = $this->gate(['phone'])->assess(new Row(data: ['phone' => '+15125550142']));
        $this->assertFalse($d->keep);
    }

    public function test_applies_steering_exclude_rules(): void
    {
        $steering = SteeringProfile::fromArray(['exclude_rules' => [['field' => 'category', 'contains' => 'lab']]]);
        $d = $this->gate(['phone'], $steering)->assess(new Row(data: ['name' => 'X', 'category' => 'Dental Lab']));
        $this->assertFalse($d->keep);
    }

    public function test_escalates_only_when_an_escalation_field_is_missing_and_url_present(): void
    {
        $gate = $this->gate(['phone', 'email']);

        // missing phone + has url -> escalate
        $d1 = $gate->assess(new Row(data: ['name' => 'A', 'url' => 'https://x/a', 'email' => 'a@x.example']));
        $this->assertTrue($d1->keep);
        $this->assertTrue($d1->escalate);

        // all escalation fields present -> no escalation
        $d2 = $gate->assess(new Row(data: ['name' => 'B', 'url' => 'https://x/b', 'phone' => '+15125550142', 'email' => 'b@x.example']));
        $this->assertTrue($d2->keep);
        $this->assertFalse($d2->escalate);

        // missing phone but NO url -> can't escalate
        $d3 = $gate->assess(new Row(data: ['name' => 'C']));
        $this->assertTrue($d3->keep);
        $this->assertFalse($d3->escalate);
    }

    // ── Fix 1 identity-role tests ─────────────────────────────────────────────

    /**
     * Schema with a non-English identity field `titel`.
     * Row has `titel` set but NO `name` key → should be kept.
     */
    public function test_identity_role_non_english_field_keeps_row_when_filled(): void
    {
        $gate = $this->gateWithIdentityField('titel');
        $d = $gate->assess(new Row(data: ['titel' => 'Dr. Schmidt Praxis', 'url' => 'https://x.test/s']));
        $this->assertTrue($d->keep, 'Row with a filled identity-role field (titel) should be kept');
        $this->assertSame('', $d->reason);
    }

    /**
     * Same schema, but `titel` is empty — row must be rejected with 'no identity field'.
     */
    public function test_identity_role_non_english_field_drops_row_when_empty(): void
    {
        $gate = $this->gateWithIdentityField('titel');
        $d = $gate->assess(new Row(data: ['titel' => '', 'telefon' => '+4930123456']));
        $this->assertFalse($d->keep);
        $this->assertSame('no identity field', $d->reason);
    }

    /**
     * Back-compat: schema where the identity field IS named `name` — the gate still works
     * correctly (existing tests must be unbroken).
     */
    public function test_back_compat_name_field_keeps_row_when_name_is_present(): void
    {
        // The base gate() helper uses schema with name=name and role auto-inferred to 'identity'.
        $gate = $this->gate([]);
        $d = $gate->assess(new Row(data: ['name' => 'Austin Dental']));
        $this->assertTrue($d->keep);
    }

    /**
     * Back-compat: schema where the identity field IS named `name` — empty name drops row.
     */
    public function test_back_compat_name_field_drops_row_when_name_is_absent(): void
    {
        $gate = $this->gate(['phone']);
        $d = $gate->assess(new Row(data: ['phone' => '+15125550142']));
        $this->assertFalse($d->keep);
    }
}
