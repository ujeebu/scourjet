<?php
namespace Test\Reveal;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{MergePolicy, Normalizer};
use App\Lib\Harvester\Reveal\PremiumRelay;
use App\Lib\Harvester\Service\Workbook;
use PHPUnit\Framework\TestCase;

/** A revealed relay number is flagged, stored with its flag, loses to a direct number, and is named in the cell bar. */
final class PremiumRelayTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'required' => false],
    ];
    private const RELAY = ['phone' => [PremiumRelay::FLAG]];

    private static function seen(string $host, string $via = ''): array
    {
        return ['host' => $host, 'url' => "https://$host/p", 'at' => '2026-11-13T09:00:00Z'] + ($via !== '' ? ['via' => $via] : []);
    }

    private static function policy(): MergePolicy
    {
        return new MergePolicy(self::SCHEMA, Normalizer::forLocation('FR'));
    }

    private static function row(array $fields = ['name' => 'Example Firm', 'phone' => '']): DatasetRow
    {
        return new DatasetRow('r1', 'd1', 1, $fields, ['host' => 'dir-a.example', 'url' => 'https://dir-a.example/p'], [], 50, 'pending', null, 'k1');
    }

    public function test_numbers_in_a_premium_range_are_premium(): void
    {
        $p = PremiumRelay::installed();
        $this->assertTrue($p->isPremium('+33 8 99 00 00 01'));
        $this->assertTrue($p->isPremium('0033 899 000 001'));
        $this->assertTrue($p->isPremium('0899 00 00 01', ['FR']));
        $this->assertFalse($p->isPremium('0899 00 00 01'), 'a national number means nothing without its country');
        $this->assertFalse($p->isPremium('+33 1 00 00 00 01'));
        $this->assertFalse($p->isPremium('01 00 00 00 01', ['FR']));
        $this->assertTrue($p->isPremium('+44 909 000 0000'));
        $this->assertSame(['phone'], $p->flagged(['phone' => '0899 00 00 01', 'name' => '0899'], ['phone' => 'phone', 'name' => 'string'], [], ['FR']));
        $this->assertSame(['phone'], $p->flagged(['phone' => '01 00 00 00 01'], ['phone' => 'phone'], ['01 00 00 00 01 (0,80 €/min)']), 'shown with surcharge wording');
        $this->assertSame([], $p->flagged(['phone' => '01 00 00 00 01'], ['phone' => 'phone'], [], ['FR']));
    }

    public function test_a_flagged_value_is_stored_with_its_flag_and_fills_an_empty_field(): void
    {
        $m = self::policy()->merge(self::row(), ['phone' => '0899 00 00 01'], ['host' => 'dir-a.example', 'url' => 'https://dir-a.example/detail/1', 'at' => '2026-11-13T09:00:00Z', 'via' => 'reveal', 'flags' => self::RELAY], $filled);

        $this->assertSame(['phone'], $filled);
        $this->assertSame('0899 00 00 01', $m->fields['phone']);
        $this->assertSame([PremiumRelay::FLAG], $m->fieldSources['phone'][0]['flags']);
        $this->assertSame('reveal', $m->fieldSources['phone'][0]['via']);
        $this->assertSame(['https://dir-a.example/p'], array_column($m->sources, 'url'), 'a reveal read the entity\'s own page: no listing it was seen on');
    }

    public function test_a_relay_number_loses_to_a_direct_one_whatever_their_support(): void
    {
        $relay = self::policy()->merge(self::row(), ['phone' => '0899 00 00 01'], self::seen('dir-a.example', 'reveal') + ['flags' => self::RELAY]);
        $relay = self::policy()->merge($relay, ['phone' => '0899 00 00 01'], self::seen('dir-b.example', 'reveal') + ['flags' => self::RELAY]);

        // One direct number, seen once, takes the cell from a relay seen twice.
        $direct = self::policy()->merge($relay, ['phone' => '01 00 00 00 01'], self::seen('dir-c.example'));
        $this->assertSame('01 00 00 00 01', $direct->fields['phone']);
        $this->assertCount(3, $direct->fieldSources['phone'], 'the relay stays in provenance');

        // A relay never takes the cell from a direct number, however often it is seen.
        $kept = self::policy()->merge($direct, ['phone' => '0899 00 00 01'], self::seen('dir-d.example', 'reveal') + ['flags' => self::RELAY]);
        $kept = self::policy()->merge($kept, ['phone' => '0899 00 00 01'], self::seen('dir-e.example', 'reveal') + ['flags' => self::RELAY]);
        $this->assertSame('01 00 00 00 01', $kept->fields['phone']);

        // Two rows of one entity folded together: the direct number wins either way.
        $this->assertSame('01 00 00 00 01', self::policy()->absorb($relay, $direct->with(['id' => 'r2']))->fields['phone']);
        $this->assertSame('01 00 00 00 01', self::policy()->absorb($direct, $relay->with(['id' => 'r2']))->fields['phone']);
    }

    public function test_a_value_also_seen_without_the_flag_is_no_relay(): void
    {
        $m = self::policy()->merge(self::row(), ['phone' => '0899 00 00 01'], self::seen('dir-a.example', 'reveal') + ['flags' => self::RELAY]);
        $m = self::policy()->merge($m, ['phone' => '0899 00 00 01'], self::seen('dir-b.example'));
        $cols = ['name', 'phone'];

        $this->assertArrayNotHasKey('cell_flags', Workbook::gridRow($m, $cols));
        $flagged = self::policy()->merge(self::row(), ['phone' => '0899 00 00 01'], self::seen('dir-a.example', 'reveal') + ['flags' => self::RELAY]);
        $this->assertSame([[], [PremiumRelay::FLAG]], Workbook::gridRow($flagged, $cols)['cell_flags']);
        $this->assertArrayNotHasKey('cell_flags', Workbook::gridRow(self::row(['name' => 'X', 'phone' => '01']), $cols), 'rows without flags keep their shape');
    }

    public function test_a_relay_only_value_is_no_entity_key_and_lends_no_support(): void
    {
        $n = Normalizer::forLocation('FR');
        $relay = ['host' => 'dir-a.example', 'url' => 'https://dir-a.example/p/1', 'at' => 'x', 'flags' => [PremiumRelay::FLAG]];
        $keys = \App\Lib\Harvester\Entity\EntityKeys::of(['name' => 'Example Firm', 'phone' => '0899 00 00 01'], self::SCHEMA, $n, [],
            ['phone' => [['value' => '0899 00 00 01'] + $relay, ['value' => '01 00 00 00 01', 'host' => 'dir-b.example', 'url' => 'https://dir-b.example/p']]]);
        $this->assertSame([$n->phone('01 00 00 00 01')], $keys->strong['phone'], 'a relay number is shared by many entities: never their key');
        $this->assertSame(['dir-b.example'], $keys->hosts, 'nor a source that backs the entity');

        // A value seen directly once and as a relay on two other hosts has the support of one host.
        $row = self::policy()->merge(self::row(['name' => 'Example Firm', 'phone' => '01 00 00 00 01']), ['phone' => '01 00 00 00 01'], self::seen('dir-a.example'));
        foreach (['dir-c.example', 'dir-d.example'] as $h) {
            $row = self::policy()->merge($row, ['phone' => '01 00 00 00 77'], self::seen($h, 'reveal') + ['flags' => self::RELAY]);
        }
        $row = self::policy()->merge($row, ['phone' => '01 00 00 00 77'], self::seen('dir-e.example'));
        $this->assertSame('01 00 00 00 01', $row->fields['phone'], 'one direct source each: the stored value stays');
    }
}
