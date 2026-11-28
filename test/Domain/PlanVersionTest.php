<?php
namespace Test\Domain;

use App\Lib\Harvester\Domain\{PlanVersion, PlanStatus};
use PHPUnit\Framework\TestCase;

final class PlanVersionTest extends TestCase
{
    private function pv(array $body): PlanVersion
    {
        return new PlanVersion('p1', 'd1', 1, 1, $body, PlanStatus::Draft, ['source' => 'llm'], [], [], null, null);
    }

    public function test_hash_is_stable_regardless_of_key_order(): void
    {
        $a = $this->pv(['queries' => ['x', 'y'], 'seeds' => ['s']]);
        $b = $this->pv(['seeds' => ['s'], 'queries' => ['x', 'y']]);
        $this->assertSame($a->hash(), $b->hash(), 'same body, any key order => same hash');
    }

    public function test_hash_changes_when_body_changes(): void
    {
        $this->assertNotSame($this->pv(['queries' => ['x']])->hash(), $this->pv(['queries' => ['x', 'z']])->hash());
    }

    public function test_round_trips_and_with_patches(): void
    {
        $p = $this->pv(['queries' => ['x']]);
        $approved = $p->with(['status' => PlanStatus::Approved, 'approvedAt' => '2026-06-20T00:00:00Z']);
        $this->assertSame(PlanStatus::Approved, $approved->status);
        $back = PlanVersion::fromArray($approved->toArray());
        $this->assertSame('p1', $back->id);
        $this->assertSame(PlanStatus::Approved, $back->status);
    }
}
