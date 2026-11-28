<?php

declare(strict_types=1);

namespace App\Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{EntityIndex, ModelDuplicates};
use App\Test\Support\FakeModels;
use PHPUnit\Framework\TestCase;

/** The model's close names, decided by rules (the parked model_dedupe). The embeddings are the fake's character trigrams, or a test's own. */
final class ModelDuplicatesTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'Channel', 'type' => 'string', 'required' => true, 'role' => 'identity'],
        ['name' => 'Channel link', 'type' => 'url', 'role' => 'contact'],
        ['name' => 'Subscribers', 'type' => 'number'],
    ];

    protected function setUp(): void
    {
        ModelDuplicates::forget();
    }

    private static function row(string $id, array $fields, string $state = 'pending'): DatasetRow
    {
        $seen = ['host' => 'www.youtube.com', 'url' => 'https://www.youtube.com/watch?v=' . $id, 'at' => '2026-11-25T09:00:00Z'];
        $fs = [];
        foreach ($fields as $k => $v) { if ($v !== '') { $fs[$k] = [['value' => $v] + $seen]; } }
        return new DatasetRow($id, 'ds1', 1, $fields, $seen, [], 50, $state, null, 'raw:' . $id, $fs, [$seen]);
    }

    /** @param list<DatasetRow> $rows */
    private static function plan(array $rows, ?FakeModels $models = null, array $schema = self::SCHEMA): array
    {
        $index = EntityIndex::fromRows($rows, $schema, null);
        return (new ModelDuplicates($models ?? new FakeModels(), $schema, $index))->plan($rows);
    }

    public function test_the_same_channel_read_on_several_video_pages_is_one_entity_whatever_its_counts_say(): void
    {
        $plan = self::plan([
            self::row('a', ['Channel' => "Tom's Coffee Corner", 'Subscribers' => '392000']),
            self::row('b', ['Channel' => 'James Hoffmann', 'Subscribers' => '5200000']),
            self::row('c', ['Channel' => "Tom's Coffee Corner", 'Subscribers' => '255000']),
            self::row('d', ['Channel' => "TOM'S COFFEE CORNER", 'Subscribers' => '966000']),
        ]);
        $this->assertSame([['a', 'c', 'model_same_name'], ['a', 'd', 'model_same_name']], array_map(static fn(array $m): array => [$m['keep'], $m['merged'], $m['via']], $plan));
        $this->assertSame(["Tom's Coffee Corner", "Tom's Coffee Corner"], $plan[0]['identities']);
    }

    public function test_two_channel_links_tell_one_name_apart(): void
    {
        $plan = self::plan([
            self::row('a', ['Channel' => 'Coffee Kev', 'Channel link' => 'https://www.youtube.com/channel/UCaaaa1111']),
            self::row('b', ['Channel' => 'Coffee Kev', 'Channel link' => 'https://www.youtube.com/channel/UCbbbb2222']),
            self::row('c', ['Channel' => 'Coffee Kev', 'Channel link' => 'https://youtube.com/channel/UCbbbb2222/']),
        ]);
        $this->assertSame([['b', 'c']], array_map(static fn(array $m): array => [$m['keep'], $m['merged']], $plan), 'two channel pages: two channels; one page written two ways: one');
    }

    public function test_numbers_in_the_names_tell_them_apart(): void
    {
        $plan = self::plan([
            self::row('a', ['Channel' => 'Coffee Festival 2026']),
            self::row('b', ['Channel' => 'Coffee Festival 2027']),
        ]);
        $this->assertSame([], $plan);
    }

    public function test_another_identity_column_that_differs_keeps_two_programmes_of_one_name_apart(): void
    {
        $schema = [
            ['name' => 'Programme', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'University', 'type' => 'string', 'role' => 'identity'],
        ];
        $plan = self::plan([
            self::row('a', ['Programme' => 'Data Science and Big Data', 'University' => 'University of Amsterdam']),
            self::row('b', ['Programme' => 'Data Science and Big Data', 'University' => 'Eindhoven University of Technology']),
            self::row('c', ['Programme' => 'Data Science and Big Data', 'University' => 'University of Amsterdam']),
        ], null, $schema);
        $this->assertSame([['a', 'c']], array_map(static fn(array $m): array => [$m['keep'], $m['merged']], $plan));
    }

    public function test_a_name_inside_another_with_only_a_company_form_beyond_it_is_one_entity(): void
    {
        $models = (new FakeModels())->embedWith(static fn(string $t): array => [1.0, str_contains($t, 'academy') ? 0.3 : 0.1]);   // all close
        $plan = self::plan([
            self::row('a', ['Channel' => 'Personio']),
            self::row('b', ['Channel' => 'Personio GmbH']),
            self::row('c', ['Channel' => 'Personio Academy']),
        ], $models);
        $this->assertSame([['a', 'b', 'model_nested']], array_map(static fn(array $m): array => [$m['keep'], $m['merged'], $m['via']], $plan),
            '"Academy" is a word of its own: another entity');
    }

    public function test_two_names_in_two_scripts_are_one_entity_when_the_model_puts_them_close_and_a_key_agrees(): void
    {
        $models = (new FakeModels())->embedWith(static fn(string $t): array => match (true) {
            str_contains($t, 'ichiran') || str_contains($t, '一蘭') => [1.0, 0.05, 0.0],
            default => [0.0, 0.0, 1.0],
        });
        $plan = self::plan([
            self::row('a', ['Channel' => 'Ichiran Shibuya', 'Channel link' => 'https://ichiran.test/shibuya']),
            self::row('b', ['Channel' => '一蘭 渋谷店', 'Channel link' => 'https://ichiran.test/shibuya']),
            self::row('c', ['Channel' => 'Ichiran Ueno', 'Channel link' => 'https://ichiran-ueno.example/']),
        ], $models);
        $this->assertSame([['a', 'b', 'model_variant']], array_map(static fn(array $m): array => [$m['keep'], $m['merged'], $m['via']], $plan));
    }

    public function test_close_names_with_nothing_backing_them_stay_apart(): void
    {
        $models = (new FakeModels())->embedWith(static fn(string $t): array => [1.0, 0.0]);   // every name alike
        $plan = self::plan([
            self::row('a', ['Channel' => 'Espai Yoga Barcelona']),
            self::row('b', ['Channel' => 'Yoga Barcelona']),
            self::row('c', ['Channel' => 'Coffee with April']),
            self::row('d', ['Channel' => 'Coffee with Kev']),
        ], $models);
        $this->assertSame([], $plan, 'a word of its own ("Espai") and two other names: no merge without a key');
    }

    public function test_two_products_of_one_brand_stay_apart_and_one_model_written_two_ways_is_one(): void
    {
        $schema = [
            ['name' => 'Brand', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'Model', 'type' => 'string', 'role' => 'value'],
            ['name' => 'Price (EUR)', 'type' => 'price', 'role' => 'value'],
            ['name' => 'topic', 'type' => 'string', 'role' => 'value'],
        ];
        $plan = self::plan([
            self::row('a', ['Brand' => 'Mova', 'Model' => 'V70 Ultra Complete', 'Price (EUR)' => '699']),
            self::row('b', ['Brand' => 'Mova', 'Model' => 'Z70 Ultra Roller Complete', 'Price (EUR)' => '699']),
            self::row('c', ['Brand' => 'Ecovacs', 'Model' => 'DEEBOT T90S PRO OMNI Vacuum Cleaner Robot Wet & Dry']),
            self::row('d', ['Brand' => 'Ecovacs', 'Model' => 'Deebot X1 Plus']),
            self::row('e', ['Brand' => 'Pearl', 'Model' => 'PCR-8900.app (Sichler)']),
            self::row('f', ['Brand' => 'Pearl', 'Model' => 'Sichler Hobot PCR-8900.app', 'Price (EUR)' => '199', 'topic' => 'Saugroboter']),
            self::row('g', ['Brand' => 'Pearl', 'Model' => 'PCR-8900.app', 'topic' => 'robot vacuum cleaners with mopping, app control and a long battery']),
        ], null, $schema);
        $this->assertSame([['e', 'f'], ['e', 'g']], array_map(static fn(array $m): array => [$m['keep'], $m['merged']], $plan),
            'another model (V70, Z70; X1, T90S) is another product; the price and a topic tell nothing');
    }

    public function test_a_rank_in_the_name_column_leaves_the_naming_to_the_next_column(): void
    {
        $schema = [
            ['name' => 'Rank', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'Restaurant', 'type' => 'string', 'role' => 'value'],
            ['name' => 'City', 'type' => 'string', 'role' => 'location'],
        ];
        $plan = self::plan([
            self::row('a', ['Rank' => '1', 'Restaurant' => 'Maido', 'City' => 'Lima']),
            self::row('b', ['Rank' => '2', 'Restaurant' => 'Asador Etxebarri', 'City' => 'Axpe']),
            self::row('c', ['Rank' => '1', 'Restaurant' => 'Maido', 'City' => 'Lima']),
            self::row('d', ['Rank' => '1', 'Restaurant' => 'Quintonil', 'City' => 'Mexico City']),
        ], null, $schema);
        $this->assertSame([['a', 'c']], array_map(static fn(array $m): array => [$m['keep'], $m['merged']], $plan), 'the same rank is no entity; the same restaurant is');
    }

    public function test_one_place_written_two_ways_is_no_place_apart_and_two_cities_are(): void
    {
        $schema = [
            ['name' => 'Name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'location', 'type' => 'string', 'role' => 'location'],
        ];
        $plan = self::plan([
            self::row('a', ['Name' => 'Geranium', 'location' => 'Østerbro, Copenhagen (eighth floor of Parken national stadium)']),
            self::row('b', ['Name' => 'Geranium', 'location' => 'Copenhagen']),
            self::row('c', ['Name' => 'Data Science and Big Data', 'location' => 'Utrecht']),
            self::row('d', ['Name' => 'Data Science and Big Data', 'location' => 'Maastricht']),
        ], null, $schema);
        $this->assertSame([['a', 'b']], array_map(static fn(array $m): array => [$m['keep'], $m['merged']], $plan));
    }

    public function test_a_cut_row_is_left_to_the_resolver(): void
    {
        $plan = self::plan([
            self::row('a', ['Channel' => 'Lance Hedrick'], 'cut'),
            self::row('b', ['Channel' => 'Lance Hedrick']),
        ]);
        $this->assertSame([], $plan);
    }

    public function test_the_model_down_plans_nothing_and_says_why(): void
    {
        $models = (new FakeModels())->down('connection refused');
        $rows = [self::row('a', ['Channel' => 'Lance Hedrick']), self::row('b', ['Channel' => 'Lance Hedrick'])];
        $d = new ModelDuplicates($models, self::SCHEMA, EntityIndex::fromRows($rows, self::SCHEMA, null));
        $this->assertSame([], $d->plan($rows));
        $this->assertSame('connection refused', $d->failure);
    }

    public function test_names_are_embedded_once_a_process(): void
    {
        $models = new FakeModels();
        $rows = [self::row('a', ['Channel' => 'Lance Hedrick']), self::row('b', ['Channel' => 'lance hedrick']), self::row('c', ['Channel' => 'Kyle Rowsell'])];
        self::plan($rows, $models);
        self::plan($rows, $models);
        $this->assertSame([['lance hedrick', 'kyle rowsell']], $models->callsOf('embed'), 'the folded names, once each, once a process');
    }
}
