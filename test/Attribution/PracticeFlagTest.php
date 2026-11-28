<?php
namespace Test\Attribution;

use App\Lib\Harvester\Attribution\{Attribution, SharedValues};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{EntityKeys, Normalizer};
use App\Lib\Harvester\Service\Workbook;
use PHPUnit\Framework\TestCase;

/** A practice's contact kept on each of its practitioners: named in the cell bar, never a merge key. Made-up fixtures. */
final class PracticeFlagTest extends TestCase
{
    private const SCHEMA = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'], ['name' => 'email', 'type' => 'email', 'role' => 'contact']];

    private static function row(string $id, string $name): DatasetRow
    {
        $seen = ['host' => 'clinique-lespins.example', 'url' => 'https://clinique-lespins.example/'];
        return new DatasetRow($id, 'ds', 1, ['name' => $name, 'phone' => '+212661223344', 'email' => 'contact@clinique-lespins.example'], $seen, [], 50, 'pending', null, $id,
            ['name' => [['value' => $name] + $seen], 'phone' => [['value' => '+212661223344', 'flags' => [Attribution::PRACTICE]] + $seen],
             'email' => [['value' => 'contact@clinique-lespins.example', 'flags' => [Attribution::PRACTICE]] + $seen]], [$seen]);
    }

    public function test_the_cell_bar_names_a_practice_contact(): void
    {
        $grid = Workbook::gridRow(self::row('r1', 'Dr. Amal Idrissi'), ['name', 'phone', 'email']);
        $this->assertSame([[], [Attribution::PRACTICE], [Attribution::PRACTICE]], $grid['cell_flags']);
        $this->assertTrue($grid['complete'], 'a practice contact fills its cell');
    }

    public function test_a_practice_contact_forms_no_merge_key(): void
    {
        $n = Normalizer::forLocation('Morocco');
        $r = self::row('r1', 'Dr. Amal Idrissi');
        $keys = EntityKeys::of($r->fields, self::SCHEMA, $n, [], $r->fieldSources);
        $this->assertArrayNotHasKey('phone', $keys->strong, 'two practitioners of one practice share it: no key');
        $this->assertArrayNotHasKey('email', $keys->strong);
    }

    public function test_the_replay_flags_a_practice_contact_without_removing_it(): void
    {
        $r = self::row('r1', 'Dr. Amal Idrissi');
        $plain = $r->with(['fieldSources' => ['phone' => [['value' => '+212661223344', 'host' => 'clinique-lespins.example', 'url' => 'https://clinique-lespins.example/']]]]);
        $flagged = SharedValues::apply($plain, [['row' => 'r1', 'field' => 'phone', 'value' => '+212661223344', 'host' => 'clinique-lespins.example',
            'url' => 'https://clinique-lespins.example/', 'action' => 'practice', 'reason' => Attribution::PRACTICE]], ['phone' => 'phone']);
        $this->assertSame('+212661223344', $flagged->fields['phone']);
        $this->assertSame([Attribution::PRACTICE], $flagged->fieldSources['phone'][0]['flags']);
    }
}
