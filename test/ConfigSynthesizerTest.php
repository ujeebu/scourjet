<?php
namespace App\Test;

use App\Lib\Harvester\ConfigSynthesizer;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Llm\FakeLlm;
use PHPUnit\Framework\TestCase;

class ConfigSynthesizerTest extends TestCase
{
    public function test_synthesizes_jobconfig_from_prompt(): void
    {
        $llm = (new FakeLlm())->pushExtract([
            'objective' => 'Find dentists in Austin',
            'schema' => [
                ['name' => 'name',  'type' => 'string', 'required' => true,  'priority' => 'high'],
                ['name' => 'phone', 'type' => 'phone',  'required' => true,  'priority' => 'high', 'validator' => 'phone:US'],
            ],
            'sources' => ['mode' => 'search', 'location' => 'Austin, TX'],
            'dedup_key' => ['phone', 'name+address'],
        ]);
        $syn = new ConfigSynthesizer($llm, 'claude-sonnet-4-6');

        $cfg = $syn->synthesizeConfig('Find dentists in Austin with name and phone');

        $this->assertInstanceOf(JobConfig::class, $cfg);
        $this->assertSame('Find dentists in Austin', $cfg->objective());
        $this->assertCount(2, $cfg->schema());
        $this->assertSame('phone:US', $cfg->schema()[1]->validator);
        $this->assertStringContainsString('Find dentists in Austin with name and phone', $llm->promptText(0));
    }

    public function test_capability_fed_and_domain_agnostic_prompt(): void {
        $llm = (new FakeLlm())->pushExtract(['objective'=>'x','schema'=>[['name'=>'name','type'=>'string']]]);
        $available = ['serp'=>['ujeebu-prod','serper'],'scrape'=>['ujeebu-prod'],'extract'=>['ujeebu-qa']];
        $caps = "ujeebu.serp params: search_type[text,news,shopping]; ujeebu.extract: type[auto]";
        (new ConfigSynthesizer($llm, 'sonnet'))->synthesize('track RTX 4070 prices', $available, $caps);
        $prompt = strtolower($llm->lastSystemMessage().' '.$llm->lastUserMessage());
        $this->assertStringContainsString('search_type', $prompt);          // capability surface present
        $this->assertStringContainsString('row_mode', $prompt);             // told about collect|monitor
        foreach (['dentist','lead','business directory','specialt'] as $banned) {
            $this->assertStringNotContainsString($banned, $prompt, "synthesizer prompt must not bake in '$banned'");
        }
    }

    public function test_row_mode_survives_synthesis(): void {
        $llm = (new FakeLlm())->pushExtract(['objective'=>'x','schema'=>[['name'=>'name','type'=>'string']],'row_mode'=>'monitor']);
        $cfg = (new ConfigSynthesizer($llm,'sonnet'))->synthesize('p');
        $this->assertSame('monitor', $cfg['row_mode']);
    }

    public function test_synthesizer_prompt_mentions_role_and_identity(): void {
        $llm = (new FakeLlm())->pushExtract(['objective'=>'x','schema'=>[['name'=>'name','type'=>'string']]]);
        (new ConfigSynthesizer($llm, 'sonnet'))->synthesize('find products');
        $system = $llm->lastSystemMessage();
        $this->assertStringContainsString('role', $system, 'system prompt must mention role');
        $this->assertStringContainsString('identity', $system, 'system prompt must explain identity role');
    }

    public function test_synthesized_field_role_passes_through_to_jobconfig(): void {
        $llm = (new FakeLlm())->pushExtract([
            'objective' => 'Track TV prices',
            'schema' => [
                ['name' => 'title', 'type' => 'string', 'required' => true, 'priority' => 'high', 'role' => 'identity'],
                ['name' => 'price', 'type' => 'price',  'required' => true, 'priority' => 'high', 'role' => 'value'],
            ],
        ]);
        $cfg = (new ConfigSynthesizer($llm, 'sonnet'))->synthesizeConfig('Track TV prices');
        $fields = $cfg->schema();
        $this->assertSame('identity', $fields[0]->role, 'title field role should be identity');
        $this->assertSame('value',    $fields[1]->role, 'price field role should be value');
    }
}
