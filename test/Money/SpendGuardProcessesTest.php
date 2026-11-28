<?php
namespace App\Test\Money;

use App\Lib\Harvester\Money\{CreditRate, SpendGuard};
use App\Test\Production\TempDir;
use App\Test\Support\MoneyTestKit;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Several processes reserving on one search's guard at once never pass its allowance. */
final class SpendGuardProcessesTest extends TestCase
{
    use MoneyTestKit;

    private string $dir;

    protected function setUp(): void { $this->dir = TempDir::make('sj_guardp_'); }

    protected function tearDown(): void { TempDir::remove($this->dir, 'sj_guardp_'); }

    #[Group('money-gate')]
    public function test_four_processes_reserving_at_once_never_pass_the_allowance(): void
    {
        $file = $this->dir . '/guards/ds1/s1.json';
        $g = new SpendGuard($file);
        $g->grant(50000, new CreditRate(0.001, 0.5));
        $out = $this->inParallel(4, 'test/Support/guard-worker.php', [$file, 1]);
        $settled = 0;
        foreach ($out as $i => $line) {
            $this->assertMatchesRegularExpression('/^settled \d+ refused \d+$/', $line, "worker $i");
            $settled += (int) explode(' ', $line)[1];
        }
        $g = new SpendGuard($file);
        $this->assertLessThanOrEqual(50000, $g->spent());
        $this->assertSame(0, $g->reserved());
        $this->assertSame($settled, $g->spent(), 'every credit a worker settled is in the guard, once');
        $this->assertGreaterThan(0, array_sum(array_map(static fn(string $l): int => (int) explode(' ', $l)[3], $out)), 'the allowance was reached: some steps were refused');
    }
}
