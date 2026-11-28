<?php
namespace App\Test;

use App\Lib\Harvester\ConfigSynthesizer;
use App\Lib\Harvester\Llm\FakeLlm;
use PHPUnit\Framework\TestCase;

class ConfigSynthesizerProvidersTest extends TestCase
{
    public function test_available_instances_are_passed_to_the_llm_and_selection_returned(): void
    {
        $llm = (new FakeLlm())->pushExtract([
            'objective' => 'Find dentists',
            'schema' => [['name' => 'name', 'type' => 'string']],
            'providers' => ['serp' => ['serper', 'ujeebu-prod'], 'scrape' => ['ujeebu-prod']],
        ]);
        $synth = new ConfigSynthesizer($llm, 'sonnet');
        $available = ['serp' => ['ujeebu-prod', 'serper'], 'scrape' => ['ujeebu-prod'], 'extract' => ['ujeebu-prod']];

        $cfg = $synth->synthesize('dentists in austin', $available);

        $this->assertSame(['serp' => ['serper', 'ujeebu-prod'], 'scrape' => ['ujeebu-prod']], $cfg['providers']);
        $this->assertStringContainsString('serper', $llm->lastUserMessage());
    }
}
