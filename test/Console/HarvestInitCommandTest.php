<?php
namespace App\Test\Console;

use App\Console\HarvestInitCommand;
use App\Lib\Harvester\Llm\FakeLlm;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class HarvestInitCommandTest extends TestCase
{
    public function test_writes_job_yaml_from_prompt(): void
    {
        $llm = (new FakeLlm())->pushExtract([
            'objective' => 'Find dentists in Austin',
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true, 'priority' => 'high']],
            'sources' => ['mode' => 'search'],
            'dedup_key' => ['name'],
        ]);
        $out = sys_get_temp_dir() . '/harvest_init_' . uniqid() . '.yml';
        $cmd = new HarvestInitCommand($llm);
        $tester = new CommandTester($cmd);
        $tester->execute(['--prompt' => 'Find dentists in Austin', '--out' => $out]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertFileExists($out);
        $yaml = \Symfony\Component\Yaml\Yaml::parseFile($out);
        unlink($out);
        $this->assertSame('Find dentists in Austin', $yaml['objective']);
        $this->assertSame('name', $yaml['schema'][0]['name']);
    }
}
