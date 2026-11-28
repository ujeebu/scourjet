<?php
namespace App\Test\Validators;

use App\Lib\Harvester\Validators\RuleBreaker;
use PHPUnit\Framework\TestCase;

/** The field rules' circuit breaker. Fixtures are made up. */
final class RuleBreakerTest extends TestCase
{
    public function test_a_rule_trips_at_eighty_percent_of_at_least_ten_values(): void
    {
        $b = new RuleBreaker();
        foreach (range(1, 9) as $i) { $b->seen('name', ['contains' => 'x'], true); }
        $this->assertFalse($b->isOff('name'), 'nine values are too few');
        $b->seen('name', ['contains' => 'x'], false);
        $this->assertTrue($b->isOff('name'), '9 of 10 rejected');
        $this->assertSame(['name'], $b->tripped());
        $this->assertSame([], $b->tripped(), 'handed out once');

        $c = new RuleBreaker();
        foreach (range(1, 20) as $i) { $c->seen('code', ['regex' => '^A'], $i % 3 !== 0); }
        $this->assertFalse($c->isOff('code'), 'two thirds is under 80%');
    }

    public function test_switch_off_moves_the_rule_out_of_the_schema_and_says_why(): void
    {
        $schema = [
            ['name' => 'retailer', 'type' => 'string', 'rules' => ['contains' => 'store', 'hint' => ['A']]],
            ['name' => 'price', 'type' => 'price', 'rules' => ['min' => 0]],
        ];
        $out = RuleBreaker::switchOff($schema, ['retailer' => ['rules' => ['contains' => 'store'], 'seen' => 40, 'rejected' => 38]], '2026-11-14T10:00:00Z');

        $this->assertSame(['hint' => ['A']], $out[0]['rules']);
        $this->assertSame([['rules' => ['contains' => 'store'], 'at' => '2026-11-14T10:00:00Z', 'why' => 'rejected 38 of 40 values read for the column']], $out[0]['rules_off']);
        $this->assertSame($schema[1], $out[1], 'other fields untouched');
    }
}
