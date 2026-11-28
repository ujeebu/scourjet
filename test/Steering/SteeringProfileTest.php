<?php
namespace App\Test\Steering;

use App\Lib\Harvester\Steering\SteeringProfile;
use PHPUnit\Framework\TestCase;

class SteeringProfileTest extends TestCase
{
    public function test_round_trips_through_array_and_exposes_judge_context(): void
    {
        $p = SteeringProfile::fromArray([
            'guidance' => 'Prefer independent practices.',
            'exclude_rules' => [['field' => 'category', 'equals' => 'dental lab']],
            'positives' => [['name' => 'Cabinet Good']],
            'negatives' => [['name' => 'Lab Bad']],
        ]);
        $this->assertSame('Prefer independent practices.', $p->guidance);
        $this->assertCount(1, $p->excludeRules);

        $ctx = $p->judgeContext();
        $this->assertSame('Prefer independent practices.', $ctx['guidance']);
        $this->assertSame([['name' => 'Cabinet Good']], $ctx['positives']);

        $this->assertSame($p->toArray(), SteeringProfile::fromArray($p->toArray())->toArray());
        $this->assertTrue($p->shouldExclude(['category' => 'Dental Lab']));
    }

    public function test_empty_profile_is_safe(): void
    {
        $p = SteeringProfile::empty();
        $this->assertSame('', $p->guidance);
        $this->assertSame([], $p->excludeRules);
        $this->assertSame([], $p->judgeContext()['negatives']);
    }

    public function test_reextract_rules_round_trips(): void
    {
        $rules = [['field' => 'name', 'contains' => '.ma', 'note' => 'host-like name']];
        $p = SteeringProfile::fromArray(['reextract_rules' => $rules]);
        $arr = $p->toArray();

        $this->assertArrayHasKey('reextract_rules', $arr);
        $this->assertSame($rules, $arr['reextract_rules']);
        $this->assertSame($rules, $p->reextractRules);

        // Verify full round-trip
        $p2 = SteeringProfile::fromArray($arr);
        $this->assertSame($rules, $p2->reextractRules);
    }

    public function test_empty_profile_has_empty_reextract_rules(): void
    {
        $p = SteeringProfile::empty();
        $this->assertSame([], $p->reextractRules);
    }

    public function test_reextract_rules_absent_in_array_defaults_to_empty(): void
    {
        $p = SteeringProfile::fromArray(['guidance' => 'no rules here']);
        $this->assertSame([], $p->reextractRules);
        $this->assertArrayHasKey('reextract_rules', $p->toArray());
        $this->assertSame([], $p->toArray()['reextract_rules']);
    }
}
