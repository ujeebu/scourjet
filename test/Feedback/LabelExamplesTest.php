<?php
namespace App\Test\Feedback;

use App\Lib\Harvester\Feedback\LabelExamples;
use PHPUnit\Framework\TestCase;

class LabelExamplesTest extends TestCase
{
    private static function l(string $id, string $at, array $over): array
    {
        return $over + ['id' => $id, 'at' => $at, 'dataset' => 'd', 'row' => $id, 'column' => 'phone', 'mark' => 'cell', 'code' => 'other_entity',
            'value' => '0522 11 22 33', 'text' => '', 'host' => 'dir.example', 'layout' => '/shops/{id}', 'entity_type' => 'shop',
            'field_type' => 'phone', 'field_types' => ['shop_name' => 'text:shop_name', 'phone' => 'phone'], 'fields' => ['shop_name' => 'X']];
    }

    private static function x(array $labels, string $dataset = 'd'): LabelExamples
    {
        return new LabelExamples($labels, 'shop', ['shop_name' => 'text:shop_name', 'phone' => 'phone'], $dataset);
    }

    public function test_no_labels_give_no_lines(): void
    {
        $x = self::x([]);
        $this->assertTrue($x->isEmpty());
        $this->assertSame([], $x->forRead('https://dir.example/shops/a-1'));
        $this->assertSame([], $x->forJudge('https://dir.example/shops/a-1'));
    }

    public function test_the_same_layout_comes_first_then_the_same_entity_type_and_field_kind_and_never_another_entity_type(): void
    {
        $labels = [
            self::l('e', '2026-11-01T00:00:02Z', ['host' => 'other.example', 'layout' => '/x', 'value' => 'entity match']),
            self::l('h', '2026-11-01T00:00:01Z', ['entity_type' => 'hotel', 'value' => 'layout match']),
            self::l('k', '2026-11-01T00:00:03Z', ['host' => 'other.example', 'layout' => '/x', 'entity_type' => 'hotel', 'value' => 'kind only']),
            self::l('f', '2026-11-01T00:00:04Z', ['host' => 'other.example', 'layout' => '/x', 'field_type' => 'email', 'column' => 'email', 'value' => 'other kind']),
            // Judging marks are not reading lines.
            self::l('j', '2026-11-01T00:00:09Z', ['mark' => 'cut', 'code' => 'outside_area', 'column' => null, 'value' => 'Far shop']),
        ];
        $this->assertSame([
            '- On dir.example/shops/{id}: the phone "layout match" belonged to another entry or to the site itself, not to the entry it was given to.',
            '- On other.example/x: a phone value belonged to another entry or to the site itself, not to the entry it was given to.',
        ], self::x($labels)->forRead('https://www.dir.example/shops/a-1'), 'another host\'s line names no value');
    }

    public function test_at_most_five_lines_latest_first_without_repeats(): void
    {
        $labels = [];
        for ($i = 0; $i < 8; $i++) {
            $labels[] = self::l("c$i", sprintf('2026-11-01T00:00:%02dZ', $i), ['code' => 'wrong_value', 'value' => "v$i", 'row' => "r$i"]);
        }
        $labels[] = self::l('dup', '2026-11-01T00:00:59Z', ['code' => 'wrong_value', 'value' => 'v7', 'row' => 'other']);
        $lines = self::x($labels)->forRead('https://dir.example/shops/z-9');
        $this->assertCount(5, $lines);
        $this->assertSame('- On dir.example/shops/{id}: the phone "v7" was wrong.', $lines[0]);
        $this->assertSame('- On dir.example/shops/{id}: the phone "v3" was wrong.', $lines[4]);
        $this->assertSame($lines, self::x(array_reverse($labels))->forRead('https://dir.example/shops/z-9'), 'deterministic');
    }

    public function test_cuts_about_what_one_search_wants_stay_in_its_dataset(): void
    {
        $row = ['column' => null, 'field_type' => null];
        $labels = [
            self::l('a', '2026-11-01T00:00:01Z', ['mark' => 'cut', 'code' => 'not_entity', 'value' => 'All shops in town', 'dataset' => 'older'] + $row),
            self::l('b', '2026-11-01T00:00:02Z', ['mark' => 'keep', 'code' => 'verified', 'value' => 'Shop A', 'dataset' => 'older'] + $row),
            self::l('c', '2026-11-01T00:00:03Z', ['mark' => 'cut', 'code' => 'duplicate', 'value' => 'Shop B'] + $row),
            self::l('d', '2026-11-01T00:00:04Z', ['mark' => 'cut', 'code' => 'other', 'text' => '', 'value' => 'Shop C'] + $row),
            self::l('e', '2026-11-01T00:00:05Z', ['mark' => 'cut', 'code' => 'other', 'text' => 'a "wholesaler"', 'value' => 'Shop D'] + $row),
            self::l('f', '2026-11-01T00:00:06Z', ['mark' => 'cut', 'code' => 'outside_area', 'value' => 'Shop E', 'dataset' => 'older'] + $row),
            self::l('g', '2026-11-01T00:00:07Z', ['mark' => 'cut', 'code' => 'wrong_entity', 'value' => 'Shop F', 'dataset' => 'older'] + $row),
        ];
        $this->assertSame([
            "- On dir.example/shops/{id}: \"Shop D\" was cut: a 'wholesaler'.",
            '- On dir.example/shops/{id}: "Shop A" was checked and is right.',
            '- On dir.example/shops/{id}: "All shops in town" was not an entry (a category, a directory or a list page).',
        ], self::x($labels)->forJudge('https://dir.example/shops/q-1'));
        $this->assertCount(4, self::x($labels, 'older')->forJudge('https://dir.example/shops/q-1'), "the older search's own cuts count there");
    }

    public function test_only_the_labels_lines_can_come_from_are_kept_for_a_pass_and_without_their_fields(): void
    {
        $labels = [
            self::l('a', '2026-11-01T00:00:01Z', []),
            self::l('b', '2026-11-01T00:00:02Z', ['mark' => 'cut', 'code' => 'duplicate', 'column' => null]),
            self::l('c', '2026-11-01T00:00:03Z', ['mark' => 'cut', 'code' => 'outside_area', 'column' => null, 'dataset' => 'older']),
            self::l('d', '2026-11-01T00:00:04Z', ['entity_type' => 'hotel', 'host' => 'h.example']),
        ];
        $kept = self::x($labels)->labels();
        $this->assertSame(['a', 'd'], array_column($kept, 'id'), 'a duplicate cut and another search\'s area cut give no line');
        $this->assertArrayNotHasKey('fields', $kept[0]);
    }
}
