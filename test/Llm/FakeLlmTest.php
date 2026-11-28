<?php
namespace App\Test\Llm;

use App\Lib\Harvester\Llm\FakeLlm;
use PHPUnit\Framework\TestCase;

class FakeLlmTest extends TestCase
{
    public function test_returns_queued_responses_and_records_calls(): void
    {
        $llm = (new FakeLlm())
            ->pushComplete('hello')
            ->pushExtract(['ok' => true]);

        $this->assertSame('hello', $llm->complete([['role' => 'user', 'content' => 'hi']], ['model' => 'm']));
        $this->assertSame(['ok' => true], $llm->extract(['type' => 'object'], [['role' => 'user', 'content' => 'x']]));

        $this->assertCount(2, $llm->calls);
        $this->assertSame('complete', $llm->calls[0]['kind']);
        $this->assertSame('extract', $llm->calls[1]['kind']);
        $this->assertSame('m', $llm->calls[0]['opts']['model']);
    }
}
