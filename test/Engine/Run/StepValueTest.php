<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\RowValue;
use App\Lib\Engine\Run\StepOutcome;
use App\Lib\Engine\Run\StepValue;
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Entity\Normalizer;
use App\Lib\Harvester\Entity\RowChanges;
use PHPUnit\Framework\TestCase;

final class StepValueTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'phone', 'type' => 'phone'],
        ['name' => 'city', 'type' => 'string'],
        ['name' => 'founded', 'type' => 'number'],
        ['name' => 'source_page', 'type' => 'url', 'role' => 'meta'],
    ];

    private static function row(string $id, array $fields, array $fieldSources = []): DatasetRow
    {
        return DatasetRow::fromArray(['id' => $id, 'datasetId' => 'd1', 'cycle' => 1, 'fields' => $fields, 'source' => [], 'validation' => [],
            'qualityScore' => 50, 'reviewState' => 'pending', 'reviewReason' => null, 'dedupKey' => $id, 'fieldSources' => $fieldSources]);
    }

    /** The search's stored rows in memory: each save takes the next rev, as the row repository does. */
    private static function store(): FillStore&RowChanges
    {
        return new class(self::SCHEMA) implements FillStore, RowChanges {
            /** @var array<string, DatasetRow> */
            public array $rows = [];
            private int $rev = 0;

            public function __construct(private readonly array $schema) {}

            public function save(DatasetRow $r): void { $this->rows[$r->id] = $r->with(['rev' => ++$this->rev]); }

            public function rowRev(): int { return $this->rev; }

            public function savedSince(int $rev): array { return array_values(array_filter($this->rows, static fn(DatasetRow $r): bool => $r->rev > $rev)); }

            public function schema(): array { return $this->schema; }
            public function objective(): string { return ''; }
            public function constraints(): array { return []; }
            public function rows(): array { return array_values($this->rows); }
            public function allRows(): array { return array_values($this->rows); }
            public function normalizer(): Normalizer { return new Normalizer([], [], false); }
            public function attemptKey(): string { return 'k'; }
            public function update(string $rowId, callable $change): ?DatasetRow { return null; }
        };
    }

    public function test_a_row_is_worth_the_share_of_the_wanted_columns_it_fills(): void
    {
        $v = RowValue::of(self::SCHEMA, ['founded']);
        // The columns the table shows are wanted, a meta one too (the planner marks a requested website meta); the column
        // the person hid is not; the identity counts like any other.
        $this->assertSame(['name', 'phone', 'city', 'source_page'], $v->wanted());
        $this->assertSame(2 / 4, $v->fill(self::row('a', ['name' => 'One', 'source_page' => 'https://x.test/1'])));
        $this->assertSame(3 / 4, $v->fill(self::row('b', ['name' => 'Two', 'phone' => '+1 555 0100', 'city' => 'Springfield'])));
        // A value its page never showed (only ever flagged unverified) does not count.
        $unverified = self::row('c', ['name' => 'Three', 'city' => 'Shelbyville'], ['city' => [['value' => 'Shelbyville', 'flags' => [\App\Lib\Harvester\Read\Traceability::FLAG]]]]);
        $this->assertSame(1 / 4, $v->fill($unverified));
    }

    public function test_a_steps_value_is_the_fill_of_the_rows_it_saved(): void
    {
        $store = self::store();
        $store->save(self::row('old', ['name' => 'Before', 'phone' => '1', 'city' => 'A', 'founded' => 1990]));
        $value = StepValue::start($store);
        // The step: one bare name inserted, one row merged into and filled.
        $store->save(self::row('new', ['name' => 'Bare name']));
        $store->save(self::row('merged', ['name' => 'Merged', 'phone' => '2', 'city' => 'B', 'founded' => 2001, 'source_page' => 'https://x.test/m']));
        // Five wanted columns: the bare name fills one, the merged row all five.
        $this->assertSame(0.2 + 1.0, $value->after(2), 'the row saved before the step is not its own');
        $this->assertSame(1.0, $value->after(1), 'never more than the rows the step kept');
        $this->assertSame(0.0, $value->after(0));
        $this->assertSame(0.0, StepValue::start($store)->after(3), 'rows counted but none saved: worth nothing');
    }

    public function test_a_row_that_fails_the_requests_own_checks_is_worth_nothing(): void
    {
        $store = self::store();
        // The request's checks on a stored row: here, a founding year before 2000 is outside the range it names.
        $fails = static fn(DatasetRow $r): bool => (int) ($r->fields['founded'] ?? 3000) < 2000;
        $value = StepValue::start($store, [], $fails);
        $plain = StepValue::start($store);
        $store->save(self::row('out', ['name' => 'Old', 'phone' => '1', 'city' => 'A', 'founded' => 1990, 'source_page' => 'https://x.test/o']));
        $store->save(self::row('in', ['name' => 'New', 'phone' => '2', 'city' => 'B', 'founded' => 2001, 'source_page' => 'https://x.test/n']));
        $this->assertSame(1.0, $value->after(2), 'the row outside the range fills the request nowhere');
        $this->assertSame(2.0, $plain->after(2), 'no checks given: as before');
    }

    /**
     * A row the pass stored past its row target (keep_accepted_rows: the rest of a page read and paid for) is no result: held,
     * no page read for it this pass, and cut at the pass end unless it then ranks among the results. It is worth nothing to its
     * source's score, so a source of rows that all end up cut scores 0 (RowTargetChecksTest), not the stored rows' fill.
     */
    public function test_a_row_stored_past_the_row_target_is_worth_nothing_to_its_source(): void
    {
        $store = self::store();
        $past = static fn(DatasetRow $r): bool => ($r->fields['name'] ?? '') === 'Past the target';
        $value = StepValue::start($store, [], null, $past);
        $store->save(self::row('in', ['name' => 'Before the target', 'phone' => '1', 'city' => 'A', 'founded' => 2001, 'source_page' => 'https://x.test/i']));
        $store->save(self::row('past', ['name' => 'Past the target', 'phone' => '2', 'city' => 'B']));
        $this->assertSame(1.0, $value->after(2), 'the row before the target alone');
        $this->assertCount(2, $value->savedRows(), 'both rows saved all the same');
    }

    public function test_a_step_with_no_row_store_counts_each_row_at_the_default_fill(): void
    {
        $value = StepValue::start(null)->after(4);
        $this->assertNull($value);
        $o = new StepOutcome(10.0, 4, 1, 0, true, true, $value);
        $this->assertSame(4 * (float) Thresholds::get('action.default_fill'), $o->value);
        $this->assertSame(4.0, (new StepOutcome(10.0, 4, 1, 0, true, true, 9.0))->value, 'capped at its rows');
    }
}
