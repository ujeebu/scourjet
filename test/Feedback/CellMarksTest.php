<?php
namespace App\Test\Feedback;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Feedback\CellMarks;
use PHPUnit\Framework\TestCase;

class CellMarksTest extends TestCase
{
    private const SRC = ['host' => 'dir.example', 'url' => 'https://dir.example/a', 'at' => '2026-11-01T00:00:00Z'];

    private static function row(array $fields, array $marks = []): DatasetRow
    {
        $sources = [];
        foreach ($fields as $k => $v) { $sources[$k] = [['value' => $v] + self::SRC]; }
        return new DatasetRow('r1', 'd1', 1, $fields, [], [], 0, 'pending', null, 'k', $sources, cellMarks: $marks);
    }

    public static function codes(): array
    {
        return [['wrong_value'], ['wrong_column'], ['other_entity']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codes')]
    public function test_every_cell_mark_takes_the_value_and_its_sources_out_and_clearing_puts_them_back(string $code): void
    {
        $r = CellMarks::mark(self::row(['name' => 'A', 'phone' => '0522 11 22 33']), 'phone', $code, 'not theirs', 100, 'phone');
        $this->assertArrayNotHasKey('phone', $r->fields, 'out of export, coverage and keys');
        $this->assertArrayNotHasKey('phone', $r->fieldSources, 'no merge key comes from it');
        $m = $r->cellMarks['phone'];
        $this->assertSame([$code, 'not theirs', '0522 11 22 33', 100, '0522 11 22 33', 'phone'], [$m['code'], $m['text'], $m['value'], $m['at'], $m['removed'], $m['kind']]);
        $this->assertSame('0522 11 22 33', $m['sources'][0]['value'], 'kept in history');

        $back = CellMarks::mark($r, 'phone', 'clear');
        $this->assertSame('0522 11 22 33', $back->fields['phone']);
        $this->assertSame(self::row(['name' => 'A', 'phone' => '0522 11 22 33'])->fieldSources, $back->fieldSources);
        $this->assertSame([], $back->cellMarks);
    }

    public function test_a_wrong_column_value_moves_with_its_sources_and_clearing_moves_it_back(): void
    {
        $r = CellMarks::mark(self::row(['name' => 'A', 'phone' => 'a@b.example']), 'phone', 'wrong_column', '', 100, 'phone', 'email');
        $this->assertSame('a@b.example', $r->fields['email']);
        $this->assertSame('a@b.example', $r->fieldSources['email'][0]['value']);
        $this->assertArrayNotHasKey('phone', $r->fields);
        $this->assertSame('email', $r->cellMarks['phone']['moved_to']);

        $back = CellMarks::mark($r, 'phone', 'clear');
        $this->assertSame('a@b.example', $back->fields['phone']);
        $this->assertArrayNotHasKey('email', $back->fields);
        $this->assertArrayNotHasKey('email', $back->fieldSources);
    }

    public function test_a_merge_never_brings_a_removed_value_back_in_any_format(): void
    {
        $marked = CellMarks::mark(self::row(['name' => 'A', 'phone' => '0522 11 22 33']), 'phone', 'other_entity', '', 1, 'phone');
        // The merge refilled the phone with the same number written another way, and a website.
        $merged = $marked->with(['fields' => ['name' => 'A', 'phone' => '+212-522-112233', 'site' => 'a.com'], 'cellMarks' => [],
            'fieldSources' => ['phone' => [['value' => '+212-522-112233'] + self::SRC]]]);
        $kept = CellMarks::keep($merged, $marked);
        $this->assertArrayNotHasKey('phone', $kept->fields);
        $this->assertArrayNotHasKey('phone', $kept->fieldSources);
        $this->assertSame('a.com', $kept->fields['site']);
        $this->assertCount(2, $kept->cellMarks['phone']['sources'], 'the new sighting joins the history');
        $this->assertArrayNotHasKey('stale', $kept->cellMarks['phone']);
    }

    public function test_a_different_incoming_value_takes_the_cell_and_the_mark_no_longer_applies(): void
    {
        $marked = CellMarks::mark(self::row(['phone' => '0522 11 22 33']), 'phone', 'wrong_value', '', 1, 'phone');
        $other = CellMarks::keep($marked->with(['fields' => ['phone' => '0600 00 00 00'], 'cellMarks' => []]), $marked);
        $this->assertSame('0600 00 00 00', $other->fields['phone']);
        $this->assertTrue($other->cellMarks['phone']['stale']);
        // A stale mark still keeps the old value out.
        $again = CellMarks::keep($other->with(['fieldSources' => ['phone' => [['value' => '0522112233'] + self::SRC]]]), $other);
        $this->assertSame([], $again->fieldSources['phone'] ?? []);
    }
}
