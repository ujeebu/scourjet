<?php

declare(strict_types=1);

namespace App\Test\Engine\Contract;

use App\Lib\Engine\Contract\ColumnSpec;
use App\Lib\Engine\Contract\Condition;
use App\Lib\Engine\Contract\JobContract;
use App\Lib\Engine\Contract\RelationSpec;
use App\Lib\Harvester\Understanding\Assignment;
use PHPUnit\Framework\TestCase;

final class JobContractTest extends TestCase
{
    private function contract(?array $columns = null, string $kind = 'software company'): JobContract
    {
        return new JobContract(
            kind: $kind,
            qualifiers: ['selling HR tools'],
            conditions: [new Condition('has a pricing page', true), new Condition('has a blog', false)],
            relation: new RelationSpec('users of', Assignment::OTHER_KIND, 'Acme'),
            columns: $columns ?? [new ColumnSpec('name', 'name', true), new ColumnSpec('phone', 'phone', false, true), new ColumnSpec('siren', 'registry_id', false, registry: 'siren')],
            place: 'Lyon',
            languages: ['fr', 'en'],
            targetRows: 50,
            findAll: true,
            refresh: 'weekly',
            region: 'FR',
        );
    }

    public function test_a_contract_round_trips_through_an_array(): void
    {
        $c = $this->contract();
        $this->assertEquals($c, JobContract::fromArray($c->toArray()));
        $this->assertEquals($c->toArray(), JobContract::fromArray(json_decode(json_encode($c->toArray()), true))->toArray());
    }

    public function test_a_contract_without_a_relation_round_trips(): void
    {
        $c = new JobContract('shop', [], [], null, [new ColumnSpec('name', 'name', true)], '', [], 10);
        $this->assertFalse($c->findAll);
        $this->assertNull($c->refresh);
        $this->assertEquals($c, JobContract::fromArray($c->toArray()));
    }

    public function test_unknown_keys_are_ignored_when_reading_an_array(): void
    {
        $a = $this->contract()->toArray();
        $a['something_else'] = 1;
        $this->assertEquals($this->contract(), JobContract::fromArray($a));
    }

    public function test_a_contract_is_built_from_an_assignment(): void
    {
        $a = new Assignment(kind: 'software company', criteria: 'Paris, Lyon', relation: 'customers of', subject: 'Acme', direction: Assignment::OTHER_KIND);
        $cols = [new ColumnSpec('name', 'name', true)];
        $c = JobContract::fromAssignment($a, $cols, 'France', ['fr'], 25);
        $this->assertSame('software company', $c->kind);
        $this->assertSame(['Paris, Lyon'], $c->qualifiers);
        $this->assertSame([], $c->conditions);
        $this->assertEquals(new RelationSpec('customers of', Assignment::OTHER_KIND, 'Acme'), $c->relation);
        $this->assertSame($cols, $c->columns);
        $this->assertSame('France', $c->place);
        $this->assertSame(['fr'], $c->languages);
        $this->assertSame(25, $c->targetRows);
        $this->assertSame('FR', $c->region, 'the region is resolved from the place through the country names data');
    }

    public function test_the_region_comes_from_a_country_named_in_the_place_in_any_contract_language(): void
    {
        $a = new Assignment(kind: 'dentist');
        $cols = [new ColumnSpec('name', 'name', true)];
        $this->assertSame('MA', JobContract::fromAssignment($a, $cols, 'Casablanca, Maroc', ['fr'], 5)->region);
        $this->assertSame('NO', JobContract::fromAssignment($a, $cols, 'Vestland, Norge', ['nb'], 5)->region);
        $this->assertSame('', JobContract::fromAssignment($a, $cols, 'Casablanca', ['fr'], 5)->region, 'no country named: no region');
        $this->assertSame('', JobContract::fromAssignment($a, $cols, 'France or Spain', ['en'], 5)->region, 'two countries: no single region');
        $this->assertSame('DE', JobContract::fromAssignment($a, $cols, 'Pfalz', ['de'], 5, 'de')->region, 'a region given wins');
    }

    public function test_an_unknown_region_is_reported(): void
    {
        $c = new JobContract('shop', [], [], null, [new ColumnSpec('name', 'name', true)], '', [], 5, region: 'XX');
        $this->assertCount(1, $c->errors());
        $this->assertStringContainsString('region', $c->errors()[0]);
    }

    public function test_a_column_keeps_its_registry_scheme_and_person_flag_through_an_array(): void
    {
        $col = new ColumnSpec('ceo_linkedin', 'url', false, registry: '', person: true);
        $this->assertEquals($col, ColumnSpec::fromArray($col->toArray()));
        $this->assertTrue(ColumnSpec::fromArray(['name' => 'x', 'type' => 'url', 'person' => true])->person);
        $this->assertSame('siren', ColumnSpec::fromArray(['name' => 'x', 'type' => 'registry_id', 'registry' => 'siren'])->registry);
    }

    public function test_an_assignment_without_a_relation_or_criteria_gives_neither(): void
    {
        $c = JobContract::fromAssignment(new Assignment(kind: 'dentist', criteria: '  '), [], '', [], 5);
        $this->assertSame([], $c->qualifiers);
        $this->assertNull($c->relation);
    }

    public function test_an_unsaid_direction_is_kept_and_is_not_an_error(): void
    {
        $a = new Assignment(kind: 'firm', relation: 'suppliers of', subject: 'Acme', direction: '');
        $c = JobContract::fromAssignment($a, [new ColumnSpec('name', 'name', true)], '', [], 5);
        $this->assertSame('', $c->relation->direction);
        $this->assertSame([], $c->errors());
    }

    public function test_a_contract_without_a_kind_names_the_problem(): void
    {
        $c = $this->contract(kind: ' ');
        $this->assertStringContainsString('what one row is', implode(' ', $c->errors()));
    }

    public function test_a_contract_without_a_column_names_the_problem(): void
    {
        $errors = $this->contract(columns: [])->errors();
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('column', $errors[0]);
    }

    public function test_a_person_column_without_a_role_column_names_the_problem(): void
    {
        $errors = $this->contract(columns: [new ColumnSpec('name', 'name', true), new ColumnSpec('owner', 'person', false)])->errors();
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('role', $errors[0]);
        $this->assertSame([], $this->contract(columns: [new ColumnSpec('owner', 'person', false), new ColumnSpec('title', 'role', false)])->errors());
    }

    public function test_an_unknown_column_type_and_direction_are_reported(): void
    {
        $c = new JobContract('shop', [], [], new RelationSpec('users of', 'sideways', 'Acme'), [new ColumnSpec('x', 'colour', true)], '', [], 5);
        $this->assertCount(2, $c->errors());
    }

    public function test_a_valid_contract_has_no_errors_and_no_error_uses_dashes_or_exclamations(): void
    {
        $this->assertSame([], $this->contract()->errors());
        $bad = new JobContract('', [], [], new RelationSpec('x', 'sideways', 'y'), [new ColumnSpec('x', 'colour', true), new ColumnSpec('p', 'person', true)], '', [], 5);
        foreach ($bad->errors() as $e) {
            $this->assertDoesNotMatchRegularExpression('/[!\x{2013}\x{2014}]/u', $e);
        }
    }

    public function test_person_columns_are_listed(): void
    {
        $c = $this->contract(columns: [
            new ColumnSpec('name', 'name', true),
            new ColumnSpec('owner', 'person', false),
            new ColumnSpec('title', 'role', false),
            new ColumnSpec('site', 'url', true),
        ]);
        $this->assertSame(['owner', 'title'], $c->personColumns());
    }

    public function test_person_columns_include_flagged_and_person_named_columns(): void
    {
        $c = $this->contract(columns: [
            new ColumnSpec('name', 'name', true),
            new ColumnSpec('profile', 'url', false, person: true),
            new ColumnSpec('ceo_name', 'text', false),
            new ColumnSpec('contact_email', 'email', false),
            new ColumnSpec('site', 'url', true),
        ]);
        $this->assertSame(['profile', 'ceo_name', 'contact_email'], $c->personColumns());
        $this->assertSame(['name', 'site'], array_map(static fn (ColumnSpec $col) => $col->name, $c->graphColumns()));
    }
}
