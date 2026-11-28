<?php
namespace App\Test\Provider;

use App\Lib\Harvester\Provider\FallbackSerpProvider;
use App\Lib\Harvester\Provider\SerpProvider;
use PHPUnit\Framework\TestCase;

class FallbackProviderTest extends TestCase
{
    private function serp(callable $fn): SerpProvider
    {
        return new class($fn) implements SerpProvider {
            public function __construct(private $fn) {}
            public function search(string $query, array $opts = []): array { return ($this->fn)($query, $opts); }
        };
    }

    public function test_first_failure_falls_through_to_next(): void
    {
        $a = $this->serp(fn() => throw new \RuntimeException('503'));
        $b = $this->serp(fn() => [['title' => 'B', 'link' => 'https://b.test', 'description' => null, 'position' => 1]]);
        $rows = (new FallbackSerpProvider([$a, $b]))->search('q');
        $this->assertSame('https://b.test', $rows[0]['link']);
    }

    public function test_valid_empty_result_is_success_not_failover(): void
    {
        $a = $this->serp(fn() => []);
        $b = $this->serp(fn() => throw new \RuntimeException('should not be called'));
        $this->assertSame([], (new FallbackSerpProvider([$a, $b]))->search('q'));
    }

    public function test_all_fail_propagates_last_error(): void
    {
        $a = $this->serp(fn() => throw new \RuntimeException('a'));
        $b = $this->serp(fn() => throw new \RuntimeException('b'));
        $this->expectException(\RuntimeException::class);
        (new FallbackSerpProvider([$a, $b]))->search('q');
    }
}
