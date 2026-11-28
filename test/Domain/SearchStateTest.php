<?php
namespace Test\Domain;

use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, SearchState};
use PHPUnit\Framework\TestCase;

final class SearchStateTest extends TestCase
{
    public function test_fresh_state_is_planning_with_default_limits(): void
    {
        $s = SearchState::fresh([]);
        $this->assertSame('planning', $s->status);
        $this->assertSame(0, $s->passes);
        $this->assertSame(SearchState::defaultLimits(), $s->limits);
        $this->assertNotSame('', $s->id);
        $this->assertTrue($s->isActive());
    }

    public function test_round_trips_through_array(): void
    {
        $s = SearchState::fresh(['max_rows' => 50])->with([
            'status' => 'waiting', 'stopReason' => null, 'activeSeconds' => 12, 'passes' => 2,
            'credits' => 7.5, 'rows' => 30, 'error' => 'boom',
            'pending' => ['est_credits' => 4.5, 'est_seconds' => 60, 'crosses' => 'credits', 'step' => 'enrich'],
            'passLog' => ['r1' => ['rows' => 30, 'credits' => 7.5, 'seconds' => 12]],
        ]);
        $this->assertSame(50, $s->limits['max_rows']);
        $this->assertFalse($s->isActive());
        $this->assertEquals($s, SearchState::fromArray($s->toArray()));
        $this->assertSame($s->toArray(), SearchState::fromArray($s->toArray())->toArray());
        $this->assertSame(['r1' => ['rows' => 30, 'credits' => 7.5, 'seconds' => 12]], SearchState::fromArray($s->toArray())->passLog);
        $this->assertSame([], SearchState::fresh([])->passLog);
    }

    public function test_unknown_status_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SearchState::fresh([])->with(['status' => 'bogus']);
    }

    public function test_dataset_persists_search_field(): void
    {
        $d = new Dataset('d', 'w', 'n', 't', 'o', [], [], [], [], [], [], DatasetStatus::Draft, []);
        $this->assertSame([], $d->search);
        $s = SearchState::fresh([]);
        $d2 = Dataset::fromArray($d->with(['search' => $s->toArray()])->toArray());
        $this->assertSame($s->toArray(), $d2->search);

        $old = $d->toArray();
        unset($old['search']);
        $this->assertSame([], Dataset::fromArray($old)->search);
    }
}
