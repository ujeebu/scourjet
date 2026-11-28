<?php
namespace Test\Strictness;

use App\Lib\Harvester\Strictness;
use App\Lib\Harvester\Validators\RuleBreaker;
use PHPUnit\Framework\TestCase;

/** The strictness rules as named switches: on in production, one turned off by the environment for a replay. */
final class StrictnessTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv(Strictness::ENV);
    }

    public function test_every_rule_is_on_unless_the_environment_turns_it_off(): void
    {
        foreach (array_keys(Strictness::rules()) as $rule) { $this->assertTrue(Strictness::on($rule), $rule); }
        putenv(Strictness::ENV . '=range_cut, leads');
        $this->assertFalse(Strictness::on('range_cut'));
        $this->assertFalse(Strictness::on('leads'));
        $this->assertTrue(Strictness::on('breaker'));
    }

    public function test_the_named_rules_are_the_ones_the_change_discipline_bisects(): void
    {
        foreach (['leads', 'range_cut', 'entity_kind', 'topic_relevance', 'own_website', 'attribution', 'breaker', 'location_cut', 'item_cut'] as $rule) {
            $this->assertArrayHasKey($rule, Strictness::rules());
            $this->assertNotSame('', Strictness::rules()[$rule]['what']);
            $this->assertTrue(Strictness::rules()[$rule]['on'], "$rule is on in the committed config");
        }
    }

    public function test_an_unknown_rule_is_a_mistake_not_a_silent_on(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Strictness::on('no_such_rule');
    }

    public function test_an_unknown_name_in_the_environment_is_refused(): void
    {
        putenv(Strictness::ENV . '=range_cuts');
        $this->expectException(\InvalidArgumentException::class);
        Strictness::on('leads');
    }

    public function test_the_breaker_switched_off_never_trips(): void
    {
        $on = new RuleBreaker();
        for ($i = 0; $i < 12; $i++) { $on->seen('retailer_name', ['contains' => 'store'], true); }
        $this->assertSame(['retailer_name'], $on->tripped());

        putenv(Strictness::ENV . '=breaker');
        $off = new RuleBreaker();
        for ($i = 0; $i < 12; $i++) { $off->seen('retailer_name', ['contains' => 'store'], true); }
        $this->assertSame([], $off->tripped());
    }
}
