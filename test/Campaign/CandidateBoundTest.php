<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Campaign\{CampaignScheduler, PassTally};
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Row;
use PHPUnit\Framework\TestCase;

/**
 * A pass collects candidates (thin rows not tried yet, open leads) up to a multiple of its row
 * target, then only fills them; a thin row counts toward the target once its wanted columns were
 * tried. Made-up rows.
 */
final class CandidateBoundTest extends TestCase
{
    private PassTally $tally;

    protected function setUp(): void
    {
        $this->tally = new PassTally([new Field('name', 'string', true, 'high', 'identity'), new Field('city', 'string'), new Field('website', 'url')]);
    }

    private function scheduler(array $budget = []): CampaignScheduler
    {
        return CampaignScheduler::forBudget(array_merge(['max_credits' => 100, 'max_iterations' => 3, 'target_rows' => 3], $budget),
            new CostMeter(), $this->tally, null, static fn(): int => 0, null, null);
    }

    private function thin(string $name): void
    {
        $this->tally->inserted(new Row(['name' => $name, 'website' => 'https://' . strtolower($name) . '.test'], [], 0.0, 'new'), false, true);
    }

    private static function schema(): array
    {
        return [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'city', 'type' => 'string'], ['name' => 'website', 'type' => 'url']];
    }

    public function test_the_pass_fills_while_its_thin_rows_and_queued_leads_are_twice_its_target(): void
    {
        $s = $this->scheduler();
        foreach (['Alpha', 'Beta', 'Gamma', 'Delta'] as $n) { $this->thin($n); }
        $this->assertFalse($s->fillFirst(1), '4 thin rows and 1 lead are under 2 x 3');
        $this->assertTrue($s->fillFirst(2), '4 thin rows and 2 leads reach 2 x 3');
        $this->assertTrue($s->filling());
        $this->tally->settleThin();
        $this->assertFalse($s->fillFirst(2), 'the rows in hand had their fill: collecting goes on');
    }

    public function test_no_bound_without_a_row_target_or_with_the_bound_off(): void
    {
        foreach (['Alpha', 'Beta', 'Gamma', 'Delta', 'Eps', 'Zeta', 'Eta'] as $n) { $this->thin($n); }
        $this->assertFalse($this->scheduler(['target_rows' => 0])->fillFirst(10));
        $this->assertFalse($this->scheduler(['candidates_per_target' => 0])->fillFirst(10));
    }

    public function test_a_thin_row_counts_toward_the_target_once_its_wanted_columns_were_tried(): void
    {
        $this->thin('Alpha');
        $this->assertSame(0, $this->tally->counted());
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Alpha', 'website' => 'https://alpha.test'], [], [], 50, 'pending', null, 'name:alpha');
        $this->tally->saved($row, self::schema());
        $this->assertSame(0, $this->tally->counted(), 'not tried yet');
        $tried = $row->with(['notes' => ['attempts' => ['city' => ['fill' => ['read' => 'k1']]]]]);
        $this->tally->saved($tried, self::schema());
        $this->tally->saved($tried, self::schema());
        $this->assertSame(1, $this->tally->counted(), 'counted once, by its name: the stored row has the sink\'s own key');
        $this->assertSame(0, $this->tally->thin());
    }
}
