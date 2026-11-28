<?php
namespace App\Test\Exploration;

use App\Lib\Harvester\Exploration\ExplorationProfile;
use App\Lib\Harvester\Exploration\ExplorationStore;
use App\Lib\Harvester\Exploration\RetrospectiveAnalyst;
use App\Lib\Harvester\Llm\FakeLlm;
use PHPUnit\Framework\TestCase;

class ExplorationTest extends TestCase
{
    public function test_profile_roundtrip_and_has_content(): void
    {
        $this->assertFalse(ExplorationProfile::empty()->hasContent());
        $p = ExplorationProfile::fromArray([
            'exhausted_sources' => ['localpages.example', 'usdirectory.example'],
            'untapped_avenues' => ['bizdirectory.example directory', 'ADA dentist registry'],
            'coverage_notes' => 'email thin',
        ]);
        $this->assertTrue($p->hasContent());
        $this->assertSame($p->toArray(), ExplorationProfile::fromArray($p->toArray())->toArray());
    }

    public function test_file_store_save_load(): void
    {
        $path = sys_get_temp_dir() . '/expl_' . uniqid() . '.json';
        $store = new ExplorationStore($path);
        $this->assertFalse($store->load()->hasContent());

        $store->save(new ExplorationProfile(exhaustedSources: ['x.com'], untappedAvenues: ['try y.com']));
        $loaded = $store->load();
        @unlink($path);
        $this->assertSame(['x.com'], $loaded->exhaustedSources);
        $this->assertSame(['try y.com'], $loaded->untappedAvenues);
    }

    public function test_analyst_builds_profile_from_retrospective(): void
    {
        $llm = (new FakeLlm())->pushExtract([
            'exhausted_sources' => ['localpages.example', 'usdirectory.example'],
            'untapped_avenues' => ['search per-neighborhood: "dental office Downtown"', 'bizdirectory.example/us'],
            'coverage_notes' => 'address/email low',
        ]);
        $retro = [
            'stop_reason' => 'plateau',
            'total_rows' => 208,
            'sources' => [['domain' => 'usdirectory.example', 'rows' => 140, 'max_page' => 8], ['domain' => 'localpages.example', 'rows' => 22, 'max_page' => 1]],
            'tried_queries' => ['dentist directory Austin'],
        ];
        $profile = (new RetrospectiveAnalyst($llm, 'sonnet'))->analyze('Find dentists in Austin', $retro, ExplorationProfile::empty());

        $this->assertContains('localpages.example', $profile->exhaustedSources);
        $this->assertContains('bizdirectory.example/us', $profile->untappedAvenues);
        $this->assertStringContainsString('plateau', $llm->promptText(0));
    }
}
