<?php
namespace Test\Domain;

use App\Lib\Harvester\Domain\{DatasetStatus, PlanStatus, RunStatus, RunStage, WorkspaceContext, Template};
use PHPUnit\Framework\TestCase;

final class DomainPrimitivesTest extends TestCase
{
    public function test_enums_have_expected_string_values(): void
    {
        $this->assertSame('draft', DatasetStatus::Draft->value);
        $this->assertSame('approved', PlanStatus::Approved->value);
        $this->assertSame('halted', RunStatus::Halted->value);
        $this->assertSame('discover', RunStage::Discover->value);
    }

    public function test_workspace_default(): void
    {
        $w = WorkspaceContext::default();
        $this->assertSame('default', $w->id);
        $this->assertSame('community', $w->plan);
    }

    public function test_template_round_trips_through_array(): void
    {
        $t = new Template('local_business_leads', 'Local business leads', [['name' => 'phone', 'role' => 'contact']], ['dabadoc.com']);
        $back = Template::fromArray($t->toArray());
        $this->assertSame('local_business_leads', $back->key);
        $this->assertSame('phone', $back->schema[0]['name']);
        $this->assertSame(['dabadoc.com'], $back->sources);
    }
}
