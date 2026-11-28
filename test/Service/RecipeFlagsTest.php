<?php
namespace App\Test\Service;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{FillStore, Normalizer};
use App\Lib\Harvester\Enrich\RowPages;
use App\Lib\Harvester\Service\Engine\RecipeFlags;
use PHPUnit\Framework\TestCase;

/** When a recipe fails a check, the values it read since its last agreeing check are flagged unverified on their rows. */
final class RecipeFlagsTest extends TestCase
{
    public function test_the_values_read_on_the_suspect_pages_are_flagged_and_count_for_nothing(): void
    {
        $src = static fn(string $v, string $url): array => [['value' => $v, 'host' => 'dir.test', 'url' => $url, 'at' => '2026-11-01T00:00:00Z', 'via' => 'detail']];
        $store = new class([
            new DatasetRow('r1', 'd', 1, ['name' => 'Dr A', 'phone' => '0522000001'], [], [], 80, 'pending', null, 'k1',
                ['name' => $src('Dr A', 'https://dir.test/list'), 'phone' => $src('0522000001', 'https://dir.test/p/a')]),
            new DatasetRow('r2', 'd', 1, ['name' => 'Dr B', 'phone' => '0522000002'], [], [], 80, 'pending', null, 'k2',
                ['name' => $src('Dr B', 'https://dir.test/list'), 'phone' => $src('0522000002', 'https://dir.test/p/b')]),
        ]) implements FillStore {
            public function __construct(public array $rows) {}
            public function schema(): array { return []; }
            public function objective(): string { return ''; }
            public function constraints(): array { return []; }
            public function rows(): array { return $this->rows; }
            public function allRows(): array { return $this->rows; }
            public function normalizer(): Normalizer { return new Normalizer(); }
            public function attemptKey(): string { return 'k'; }
            public function update(string $rowId, callable $change): ?DatasetRow
            {
                foreach ($this->rows as $i => $r) {
                    if ($r->id === $rowId) { return $this->rows[$i] = $change($r); }
                }
                return null;
            }
        };

        $flagged = RecipeFlags::flagger($store)('dir.test', ['https://dir.test/p/a']);

        $this->assertSame(1, $flagged);
        $this->assertFalse(RowPages::isVerified($store->rows[0], 'phone'), 'the phone the failed recipe read counts for nothing');
        $this->assertTrue(RowPages::isVerified($store->rows[0], 'name'), 'a value from another page is left alone');
        $this->assertTrue(RowPages::isVerified($store->rows[1], 'phone'));
        $this->assertSame('0522000001', $store->rows[0]->fields['phone'], 'kept, flagged: the user still sees it');
    }
}
