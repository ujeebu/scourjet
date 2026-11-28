<?php
namespace App\Test\Validators;

use App\Lib\Harvester\Validators\PlanRules;
use PHPUnit\Framework\TestCase;

/** A drafted schema's rules, checked at plan time. Fixtures are made up. */
final class PlanRulesTest extends TestCase
{
    public function test_a_rule_the_columns_own_examples_fail_is_set_aside(): void
    {
        $f = PlanRules::checked(['name' => 'shop_name', 'type' => 'string', 'rules' => ['contains' => 'store', 'max' => 80]], ['Alpha Outlet', 'Beta Store']);

        $this->assertSame(['max' => 80], $f['rules']);
        $this->assertSame([['rules' => ['contains' => 'store'], 'why' => 'the column\'s own example "Alpha Outlet" fails it']], $f['rules_off']);
    }

    public function test_a_rule_that_restates_the_column_name_is_set_aside(): void
    {
        $f = PlanRules::checked(['name' => 'retailer_name', 'type' => 'string', 'rules' => ['contains' => 'retailer']], []);

        $this->assertArrayNotHasKey('rules', $f);
        $this->assertSame([['rules' => ['contains' => 'retailer'], 'why' => 'it restates the column name']], $f['rules_off']);
    }

    public function test_rules_the_examples_pass_and_the_requests_own_ranges_stay(): void
    {
        $field = ['name' => 'code', 'type' => 'string', 'rules' => ['regex' => '^10\.\d{4,}/\S+$']];
        $this->assertSame($field, PlanRules::checked($field, ['10.1000/xyz123']));

        $range = ['name' => 'subscribers', 'type' => 'number', 'rules' => ['min' => 100000]];
        $this->assertSame($range, PlanRules::checked($range, ['45K'], ['min' => 100000]), 'the user asked for it');
    }

    /**
     * A country rule compares countries: "FR", "France" and "française" name one country, so the drafter's example written as a code
     * keeps the rule, and a value of another country still fails it (the French exhibitors of a show held in the United States).
     */
    public function test_a_country_rule_is_kept_when_the_example_names_the_same_country_another_way(): void
    {
        $field = ['name' => 'Pays', 'type' => 'string', 'rules' => ['contains' => 'France']];
        $this->assertSame($field, PlanRules::checked($field, ['FR']));
        $v = new \App\Lib\Harvester\Validators\RuleValidator(['contains' => 'France'], 'string');
        foreach (['FR', 'France', 'française', 'Paris, France'] as $ok) { $this->assertTrue($v->validate($ok)->valid, $ok); }
        foreach (['United States', 'US', 'Germany'] as $no) { $this->assertFalse($v->validate($no)->valid, $no); }
        $this->assertFalse((new \App\Lib\Harvester\Validators\RuleValidator(['contains' => 'store'], 'string'))->validate('FR')->valid, 'a rule that names no country is as before');
    }
}
