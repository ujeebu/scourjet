<?php
namespace Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\MergePolicy;
use App\Lib\Harvester\Entity\Normalizer;
use PHPUnit\Framework\TestCase;

final class MergePolicyTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'required' => false],
        ['name' => 'website', 'type' => 'url', 'role' => 'contact', 'required' => false],
    ];

    private static function seen(string $host, string $at = '2026-11-12T09:00:00Z'): array
    {
        return ['host' => $host, 'url' => "https://$host/p", 'at' => $at];
    }

    private static function policy(): MergePolicy
    {
        return new MergePolicy(self::SCHEMA, Normalizer::forLocation('MA'));
    }

    public function test_merge_never_discards_conflicting_value(): void
    {
        $a = self::seen('dir-a.example');
        $row = new DatasetRow('r1', 'd1', 3, ['name' => 'Karim Benali', 'phone' => '0522 12 34 56', 'website' => ''],
            ['host' => 'dir-a.example'], ['ok' => true], 70, 'cut', 'user cut', 'k1',
            ['name' => [['value' => 'Karim Benali'] + $a], 'phone' => [['value' => '0522 12 34 56'] + $a]], [$a]);

        // One source with another phone: the stored value stays, the other is kept in provenance.
        $m1 = self::policy()->merge($row, ['name' => 'karim benali', 'phone' => '0522 99 88 77', 'website' => 'https://clinic-one.example'], self::seen('dir-b.example'), $filled);
        $this->assertSame(['website'], $filled);
        $this->assertSame('0522 12 34 56', $m1->fields['phone']);
        $this->assertSame(['0522 12 34 56', '0522 99 88 77'], array_column($m1->fieldSources['phone'], 'value'));
        $this->assertSame('cut', $m1->reviewState, 'review marks are never changed');
        $this->assertSame('user cut', $m1->reviewReason);
        $this->assertSame(['id' => 'r1', 'cycle' => 3, 'dedupKey' => 'k1'], ['id' => $m1->id, 'cycle' => $m1->cycle, 'dedupKey' => $m1->dedupKey]);
        $this->assertSame('2026-11-12T09:00:00Z', $m1->updatedAt);

        // A second source confirms the other phone: it now outnumbers the stored one and takes the cell;
        // the old value is still in provenance.
        $m2 = self::policy()->merge($m1, ['phone' => '+212522998877'], self::seen('dir-c.example'), $filled2);
        $this->assertSame([], $filled2);
        $this->assertSame('+212522998877', $m2->fields['phone']);
        $values = array_column($m2->fieldSources['phone'], 'value');
        $this->assertContains('0522 12 34 56', $values);
        $this->assertCount(3, $values);
        $this->assertSame('cut', $m2->reviewState);

        // Seeing the same page again adds no confirmation.
        $m3 = self::policy()->merge($m2, ['phone' => '+212522998877'], self::seen('dir-c.example', '2026-11-12T10:00:00Z'));
        $this->assertCount(3, $m3->fieldSources['phone']);
        $this->assertCount(3, $m3->sources);
    }

    public function test_a_listing_seen_again_with_the_entity_page_link_adds_it_and_a_detail_read_is_no_source(): void
    {
        $a = self::seen('dir-a.example');
        $row = new DatasetRow('r1', 'd1', 1, ['name' => 'Karim Benali', 'phone' => ''], ['host' => 'dir-a.example'], [], 50, 'pending', null, 'k1',
            ['name' => [['value' => 'Karim Benali'] + $a]], [$a]);

        // The same listing page, read again, now links the entity's own page there.
        $m = self::policy()->merge($row, ['name' => 'Karim Benali'], $a + ['detail_url' => 'https://dir-a.example/karim'], $filled);
        $this->assertCount(1, $m->sources);
        $this->assertSame('https://dir-a.example/karim', $m->sources[0]['detail_url']);

        // A detail read records its value with its page, but the page is no listing the entity was seen on.
        $d = self::policy()->merge($m, ['phone' => '0522 12 34 56'], ['url' => 'https://dir-a.example/karim', 'via' => 'detail'], $filled);
        $this->assertSame(['phone'], $filled);
        $this->assertSame('detail', $d->fieldSources['phone'][0]['via']);
        $this->assertCount(1, $d->sources);
    }

    public function test_old_row_without_field_sources_gets_them_from_its_source(): void
    {
        $row = new DatasetRow('r1', 'd1', 1, ['name' => 'Karim Benali', 'phone' => ''],
            ['host' => 'dir-a.example', 'url' => 'https://dir-a.example/list'], [], 50, 'kept', null, 'k1');
        $m = self::policy()->merge($row, ['name' => 'Karim Benali', 'phone' => '0522123456'], self::seen('dir-b.example'), $filled);
        $this->assertSame(['phone'], $filled);
        $this->assertSame(['dir-a.example', 'dir-b.example'], array_column($m->fieldSources['name'], 'host'));
        $this->assertSame(['dir-a.example', 'dir-b.example'], array_column($m->sources, 'host'));
        $this->assertSame('kept', $m->reviewState);
    }

    public function test_a_value_read_only_on_pages_in_another_language_gives_way_to_one_read_in_the_search_s(): void
    {
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true], ['name' => 'program', 'type' => 'string', 'role' => 'value', 'required' => false]];
        $policy = new MergePolicy($schema, Normalizer::forLocation(null));
        $es = self::seen('blog-es.example') + ['lang' => 'es'];
        $row = new DatasetRow('r1', 'd1', 1, ['name' => 'Quillnet', 'program' => 'Programa de revendedores'], ['host' => 'blog-es.example'], [], 60, 'pending', null, 'k1',
            ['name' => [['value' => 'Quillnet'] + $es], 'program' => [['value' => 'Programa de revendedores'] + $es]], [$es]);
        // One page each: the value read in the search's language takes the cell; the other stays in its sources, noted.
        $m = $policy->merge($row, ['name' => 'Quillnet', 'program' => 'White-label reseller program'], self::seen('reviews-a.example'));
        $this->assertSame('White-label reseller program', $m->fields['program']);
        $this->assertSame(['es', null], array_map(static fn(array $e): ?string => $e['lang'] ?? null, $m->fieldSources['program']));
        $this->assertSame('es', $m->sources[0]['lang'] ?? null);
        // Never the other way round.
        $en = self::seen('reviews-a.example');
        $row = new DatasetRow('r2', 'd1', 1, ['name' => 'Quillnet', 'program' => 'White-label reseller program'], ['host' => 'reviews-a.example'], [], 60, 'pending', null, 'k2',
            ['program' => [['value' => 'White-label reseller program'] + $en]], [$en]);
        $this->assertSame('White-label reseller program', $policy->merge($row, ['program' => 'Programa de revendedores'], $es)->fields['program']);
        // A value stored before such notes: the address of its page names its language, read only when the search names its own.
        $old = ['host' => 'blog-es.example', 'url' => 'https://blog-es.example/es/blog/resellers/', 'at' => '2026-11-12T09:00:00Z'];
        $row = new DatasetRow('r3', 'd1', 1, ['name' => 'Quillnet', 'program' => 'Programa de revendedores'], ['host' => 'blog-es.example'], [], 60, 'pending', null, 'k3',
            ['program' => [['value' => 'Programa de revendedores'] + $old]], [$old]);
        $this->assertSame('White-label reseller program', (new MergePolicy($schema, Normalizer::forLocation(null), ['en']))->merge($row, ['program' => 'White-label reseller program'], self::seen('reviews-a.example'))->fields['program']);
        $this->assertSame('Programa de revendedores', $policy->merge($row, ['program' => 'White-label reseller program'], self::seen('reviews-a.example'))->fields['program']);
        $this->assertSame('Programa de revendedores', (new MergePolicy($schema, Normalizer::forLocation(null), ['en', 'es']))->merge($row, ['program' => 'White-label reseller program'], self::seen('reviews-a.example'))->fields['program']);
    }

    public function test_a_source_that_gave_a_value_flagged_shared_backs_nothing(): void
    {
        $a = self::seen('dir-a.example');
        $row = new DatasetRow('r1', 'd1', 1, ['name' => 'Karim Benali', 'phone' => '0522 12 34 56'], ['host' => 'dir-a.example'], [], 60, 'pending', null, 'k1',
            ['name' => [['value' => 'Karim Benali'] + $a], 'phone' => [['value' => '0522 12 34 56'] + $a]], [$a]);
        // Another phone, from one plain source and one that gave it to three entities or more.
        $b = self::seen('dir-b.example');
        $row = $row->with(['fieldSources' => ['name' => $row->fieldSources['name'],
            'phone' => [...$row->fieldSources['phone'], ['value' => '0522 99 88 77'] + $b]]]);
        $m = self::policy()->merge($row, ['phone' => '0522 99 88 77'], self::seen('dir-c.example') + ['flags' => ['phone' => ['shared']]], $filled);
        $this->assertSame('0522 12 34 56', $m->fields['phone'], 'the shared sighting does not outnumber the stored phone');
    }

    public function test_a_practice_merged_into_its_practitioner_keeps_the_practitioners_name(): void
    {
        $schema = [...self::SCHEMA, ['name' => 'practice', 'type' => 'string', 'role' => 'value', 'required' => false]];
        $policy = new MergePolicy($schema, Normalizer::forLocation('MA'));
        $a = self::seen('dir-a.example');
        $b = self::seen('dir-b.example');
        $practice = new DatasetRow('r1', 'd1', 1, ['name' => 'Lagoon Studio', 'phone' => '0522 12 34 56'], ['host' => 'dir-a.example'], [], 60, 'pending', null, 'k1',
            ['name' => [['value' => 'Lagoon Studio'] + $a], 'phone' => [['value' => '0522 12 34 56'] + $a]], [$a]);
        $person = new DatasetRow('r2', 'd1', 1, ['name' => 'Dr. Nadia Elfassi', 'phone' => '0522 12 34 56'], ['host' => 'dir-b.example'], [], 60, 'pending', null, 'k2',
            ['name' => [['value' => 'Dr. Nadia Elfassi'] + $b], 'phone' => [['value' => '0522 12 34 56'] + $b]], [$b]);

        // Whichever row is kept, the name is the practitioner's; the practice's name goes to the practice column.
        foreach ([$policy->absorb($practice, $person, $filled), $policy->absorb($person, $practice, $filled2)] as $m) {
            $this->assertSame('Dr. Nadia Elfassi', $m->fields['name']);
            $this->assertSame('Lagoon Studio', $m->fields['practice']);
            $this->assertEqualsCanonicalizing(['Lagoon Studio', 'Dr. Nadia Elfassi'], array_column($m->fieldSources['name'], 'value'));
        }
        $this->assertContains('practice', $filled);
        // A listing of the practice merged into the practitioner's row: the same.
        $m = $policy->merge($person, ['name' => 'Lagoon Studio', 'phone' => '0522 12 34 56'], $a);
        $this->assertSame('Dr. Nadia Elfassi', $m->fields['name']);
        $this->assertSame('Lagoon Studio', $m->fields['practice']);
        // Without a practice column the practice's name stays in the name's sources only.
        $m = self::policy()->absorb($practice, $person);
        $this->assertSame('Dr. Nadia Elfassi', $m->fields['name']);
        $this->assertArrayNotHasKey('practice', $m->fields);
        // One person written two ways is left as it is.
        $m = self::policy()->merge($person, ['name' => 'Nadia Elfassi'], $a);
        $this->assertSame('Dr. Nadia Elfassi', $m->fields['name']);
    }

    public function test_sources_that_disagree_on_a_number_are_flagged_and_a_fuller_address_is_kept(): void
    {
        $schema = [
            ['name' => 'Name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'Address', 'type' => 'string', 'role' => 'contact'],
            ['name' => 'Michelin stars', 'type' => 'number', 'role' => 'value'],
            ['name' => 'Price', 'type' => 'price', 'role' => 'value'],
        ];
        $policy = new MergePolicy($schema, Normalizer::forLocation('Copenhagen'));
        $a = self::seen('www.visitcopenhagen.com');
        $b = self::seen('thenordicnomad.com');
        $row = new DatasetRow('r1', 'd1', 1, ['Name' => 'Kadeau', 'Address' => 'Wildersgade 10B', 'Michelin stars' => '2', 'Price' => '1800 DKK'],
            ['host' => 'thenordicnomad.com'], [], 60, 'pending', null, 'k1',
            ['Name' => [['value' => 'Kadeau'] + $b], 'Address' => [['value' => 'Wildersgade 10B'] + $b], 'Michelin stars' => [['value' => '2'] + $b, ['value' => '2.0'] + $a],
                'Price' => [['value' => '1800 DKK'] + $b]], [$b, $a]);
        $m = $policy->merge($row, ['Name' => 'Kadeau', 'Address' => 'Wildersgade 10B, 1408 København, Denmark', 'Michelin stars' => '3', 'Price' => '1650 DKK'],
            self::seen('maps.google.com'));
        $this->assertSame('2', $m->fields['Michelin stars'], 'the value two sources give');
        foreach ($m->fieldSources['Michelin stars'] as $e) { $this->assertContains(MergePolicy::DISAGREE, $e['flags'] ?? []); }
        $this->assertSame('Wildersgade 10B, 1408 København, Denmark', $m->fields['Address'], 'the address that holds the stored one and says more');
        foreach (['Address', 'Price', 'Name'] as $f) {
            foreach ($m->fieldSources[$f] as $e) { $this->assertNotContains(MergePolicy::DISAGREE, $e['flags'] ?? [], $f . ': no number of the entity\'s own'); }
        }
        // "2" and "2.0" are one value: no disagreement.
        $same = $policy->merge($row, ['Michelin stars' => '2'], self::seen('maps.google.com'));
        $this->assertSame([], array_merge(...array_map(static fn(array $e): array => $e['flags'] ?? [], $same->fieldSources['Michelin stars'])));
        // The flag doubts no value: once more sources give 3 than 2, 3 is the row's.
        $more = $policy->merge($policy->merge($m, ['Michelin stars' => '3'], self::seen('guides.qeeq.com')), ['Michelin stars' => '3'], self::seen('www.timeout.example'));
        $this->assertSame('3', $more->fields['Michelin stars']);
        // A list of places never replaces one place.
        $district = $row->with(['fields' => ['Address' => 'Nordhavn'] + $row->fields, 'fieldSources' => ['Address' => [['value' => 'Nordhavn'] + $b]] + $row->fieldSources]);
        $this->assertSame('Nordhavn', $policy->merge($district, ['Address' => 'Nordhavn, Refshaleøen and Vesterbro'], self::seen('maps.google.com'))->fields['Address']);
        $this->assertSame('Sandkaj 39, Nordhavn, 2150 København', $policy->merge($district, ['Address' => 'Sandkaj 39, Nordhavn, 2150 København'], self::seen('maps.google.com'))->fields['Address']);
    }
}
