<?php
namespace App\Test;

use App\Lib\Harvester\InvalidJobConfigException;
use App\Lib\Harvester\JobConfig;
use PHPUnit\Framework\TestCase;

class JobConfigTest extends TestCase
{
    public function test_loads_valid_config(): void
    {
        $cfg = JobConfig::fromFile(__DIR__ . '/fixtures/job_valid.yml');
        $this->assertSame('Find dentists in Austin', $cfg->objective());
        $this->assertCount(3, $cfg->schema());
        $this->assertSame('name', $cfg->schema()[0]->name);
        $this->assertTrue($cfg->schema()[0]->required);
        $this->assertSame('phone:US', $cfg->schema()[1]->validator);
        $this->assertSame(4000, $cfg->budget()['max_credits']);
        $this->assertSame('confirm', $cfg->planMode());
        $this->assertSame(['phone', 'name+address'], $cfg->dedupKey());
    }

    public function test_defaults_are_applied(): void
    {
        $cfg = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'a', 'type' => 'string']]]);
        $this->assertSame('confirm', $cfg->planMode());
        $this->assertSame('search', $cfg->sources()['mode']);
        $this->assertFalse($cfg->schema()[0]->required);
        $this->assertSame('med', $cfg->schema()[0]->priority);
    }

    public function test_rejects_config_without_schema(): void
    {
        $this->expectException(InvalidJobConfigException::class);
        JobConfig::fromFile(__DIR__ . '/fixtures/job_missing_schema.yml');
    }

    public function test_row_mode_defaults_to_collect_and_reads_monitor(): void
    {
        // Default: row_mode not specified → 'collect'
        $cfg = JobConfig::fromArray(['objective' => 'x', 'schema' => [['name' => 'a', 'type' => 'string']]]);
        $this->assertSame('collect', $cfg->rowMode(), 'rowMode() defaults to collect');

        // Explicit: row_mode: monitor → 'monitor'
        $cfg2 = JobConfig::fromArray([
            'objective' => 'x',
            'schema'    => [['name' => 'a', 'type' => 'string']],
            'row_mode'  => 'monitor',
        ]);
        $this->assertSame('monitor', $cfg2->rowMode(), 'rowMode() reads monitor from row_mode key');
    }
}
