<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\WeakRows;
use App\Lib\Harvester\Campaign\PassTally;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Row;
use PHPUnit\Framework\TestCase;

/**
 * Weak rows (few of the request's value columns) count toward the target up to a share of it, then wait; a family whose
 * rows fill the request never waits; a request with no value columns has no weak rows; releasing counts the waiting rows.
 */
final class WeakRowsTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'Name', 'role' => 'identity'], ['name' => 'Website', 'role' => 'meta'],
        ['name' => 'Founding year', 'role' => 'value'], ['name' => 'Funding stage', 'role' => 'value'],
    ];

    private static function row(string $name, array $more = []): Row
    {
        return new Row(['Name' => $name, 'Website' => 'https://' . strtolower($name) . '.test'] + $more, ['url' => 'https://maps.test/' . $name]);
    }

    public function test_a_weak_familys_rows_count_up_to_its_share_then_wait(): void
    {
        $w = WeakRows::forSchema(self::SCHEMA);
        $w->start(10);
        $w->step('search:maps');
        $waits = array_map(static fn(int $i): ?string => $w->defers(self::row("Place$i")), range(1, 8));
        $this->assertSame([null, null, null, null, null, 'search:maps', 'search:maps', 'search:maps'], $waits, 'half of the target of 10 counts');
        $this->assertSame(['search:maps'], $w->drainHeld());
        $this->assertSame([], $w->drainHeld(), 'said once');
        $this->assertTrue($w->weak('search:maps'));
    }

    public function test_a_family_whose_rows_fill_the_request_never_waits(): void
    {
        $w = WeakRows::forSchema(self::SCHEMA);
        $w->start(4);
        $w->step('page:directory.test');
        foreach (range(1, 6) as $i) {
            $this->assertNull($w->defers(self::row("Co$i", ['Founding year' => '2020', 'Funding stage' => 'Seed'])));
        }
        $this->assertFalse($w->weak('page:directory.test'));
    }

    public function test_rows_found_outside_a_step_and_requests_with_no_value_columns_never_wait(): void
    {
        $w = WeakRows::forSchema(self::SCHEMA);
        $w->start(2);
        $w->step(null);
        foreach (range(1, 4) as $i) { $this->assertNull($w->defers(self::row("Backlog$i"))); }
        $places = WeakRows::forSchema([['name' => 'Name', 'role' => 'identity'], ['name' => 'Address', 'role' => 'contact'], ['name' => 'Website', 'role' => 'meta']]);
        $places->start(2);
        $places->step('search:maps');
        foreach (range(1, 4) as $i) { $this->assertNull($places->defers(self::row("Studio$i")), 'a name, an address and a website are the whole request'); }
    }

    public function test_a_hidden_value_column_is_not_asked_and_a_released_family_counts_from_then_on(): void
    {
        $w = WeakRows::forSchema(self::SCHEMA, ['Funding stage']);
        $w->start(2);
        $w->step('search:maps');
        $this->assertNull($w->defers(self::row('A')));
        $this->assertSame('search:maps', $w->defers(self::row('B')));
        $this->assertSame('search:maps', $w->defers(self::row('C', ['Founding year' => '2019'])), 'one of three rows dated: still weak on average, it waits');
        $this->assertSame(['search:maps'], $w->releaseAll());
        $this->assertNull($w->defers(self::row('D')), 'released: it counts');
        $this->assertSame([], $w->holding());
    }

    public function test_the_tally_keeps_waiting_rows_out_of_the_target_until_their_family_is_released(): void
    {
        $tally = new PassTally([new Field('Name', 'string', true, 'identity'), new Field('Founding year', 'number', false, 'value')]);
        $w = WeakRows::forSchema(self::SCHEMA);
        $w->start(4);
        $w->step('search:maps');
        $tally->deferWhen($w->defers(...));
        foreach (range(1, 5) as $i) { $tally->inserted(self::row("P$i")); }
        $this->assertSame([5, 2], [$tally->total(), $tally->counted()], 'stored, two counted (half of 4), three wait');
        $this->assertSame(['search:maps' => 3], $tally->waiting());
        $this->assertSame(3, $tally->releaseDeferred('search:maps'));
        $this->assertSame(5, $tally->counted());
        $this->assertSame(['maps.test' => 5], $tally->countedBy());
        $this->assertSame([], $tally->waiting());
    }
}
