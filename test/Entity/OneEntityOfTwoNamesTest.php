<?php
namespace Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\EntityIndex;
use App\Lib\Harvester\Entity\EntityKeys;
use App\Lib\Harvester\Entity\EntityResolver;
use App\Lib\Harvester\Entity\IdentityTokens;
use App\Lib\Harvester\Entity\MatchResult;
use App\Lib\Harvester\Entity\NameSkeleton;
use App\Lib\Harvester\Entity\Normalizer;
use PHPUnit\Framework\TestCase;

/**
 * One entity under two names that don't contain each other: one name in two scripts, a typo, a
 * practice named after exactly its practitioner, two agreeing keys; and a name alone where the
 * schema has nothing else to compare. Different people (two practitioners of one practice) and
 * different places never merge. Fixtures are made up.
 */
final class OneEntityOfTwoNamesTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'required' => false],
        ['name' => 'website', 'type' => 'url', 'role' => 'meta', 'required' => false],
    ];

    private const PHONE = '0522 12 34 56';
    private const SITE = 'https://www.lagoon-smiles.example';

    /** @param list<string> $flags flags every field source of the row carries */
    private static function row(string $id, array $fields, string $host, string $path = 'list', array $flags = []): DatasetRow
    {
        $seen = ['host' => $host, 'url' => "https://$host/$path", 'at' => '2026-11-10T09:00:00Z'];
        $sources = array_map(static fn($v) => [['value' => $v] + $seen + ($flags !== [] ? ['flags' => $flags] : [])], array_filter($fields, static fn($v) => $v !== ''));
        return new DatasetRow($id, 'd1', 1, $fields, ['host' => $host, 'url' => $seen['url']], [], 60, 'pending', null, 'raw:' . $id, $sources, [$seen]);
    }

    /** Rows whose names carry the dataset's kind words ("Dental Centre", "Dental Clinic"): generic for it. @return list<DatasetRow> */
    private static function filler(int $n = 12): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = self::row("f$i", ['name' => ($i % 2 ? 'Dental Clinic Person' : 'Dental Centre Person') . chr(97 + $i) . 'x' . chr(98 + $i),
                'phone' => sprintf('0537 00 00 %02d', $i)], 'dir-c.example');
        }
        return $out;
    }

    private static function resolver(array $rows, array $schema = self::SCHEMA): EntityResolver
    {
        return EntityResolver::fromRows($rows, $schema, Normalizer::forLocation('MA'));
    }

    public function test_a_name_in_two_scripts_compares_by_its_consonants_and_long_vowels(): void
    {
        $skeleton = static fn(string $name): array => NameSkeleton::of(IdentityTokens::sequence($name));
        $this->assertSame(['krm', 'bnl'], $skeleton('الدكتور كريم بنعلي'), 'the title is dropped, the vowel letters too');
        $this->assertSame(['krm', 'bnl'], $skeleton('Dr Karim BENALI'));
        $this->assertSame(['Sm', 'tzh'], $skeleton('Chaimae Touzha'), '"ch" and "sh" are one sound');
        $this->assertSame(['tlmsn'], $skeleton('التلمساني'), 'the article is dropped');
        $this->assertSame(['bnn'], $skeleton('بناني'), 'a long vowel between two letters keeps both');
        $this->assertSame(['bnn'], $skeleton('Bennani'));
        $this->assertSame([], $skeleton('El'), 'a one-letter skeleton never counts');
        $this->assertTrue(NameSkeleton::crossScript(['كريم'], ['karim']));
        $this->assertFalse(NameSkeleton::crossScript(['karim'], ['benali']));

        $agree = static fn(string $other, string $latin): bool => NameSkeleton::agree(IdentityTokens::fold($other), $latin);
        foreach ([['كريم', 'karim'], ['أمين', 'amine'], ['إيمان', 'imane'], ['محمود', 'mahmoud'], ['جميلة', 'jamila'], ['حسناء', 'hasnaa'], ['لبنى', 'loubna'], ['بناني', 'bennani']] as [$a, $l]) {
            $this->assertTrue($agree($a, $l), "$a / $l");
        }
        // A long vowel or a feminine ending on one side only is another name.
        foreach ([['كريمة', 'karim'], ['كريم', 'karima'], ['إيمان', 'amine'], ['محمود', 'mohamed'], ['جميلة', 'jamal'], ['حسناء', 'hassan']] as [$a, $l]) {
            $this->assertFalse($agree($a, $l), "$a / $l");
        }
    }

    public function test_one_name_in_two_scripts_on_one_line_merges_and_another_name_does_not(): void
    {
        $stored = self::row('r1', ['name' => 'الدكتور كريم بنعلي', 'phone' => self::PHONE], 'dir-a.example');
        $m = self::resolver([...self::filler(), $stored])->match(['name' => 'Dr Karim BENALI', 'phone' => self::PHONE]);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('r1', $m->rowId);

        // The same host giving the line to both is no shared line: the names are one.
        $both = [...self::filler(), $stored, self::row('r2', ['name' => 'Dr Karim BENALI', 'phone' => self::PHONE], 'dir-a.example')];
        $this->assertSame(MatchResult::MERGE, self::resolver($both)->match(['name' => 'Karim Benali', 'phone' => self::PHONE])->kind);

        // Another person in the other script, or the same consonants with other vowels, stay apart.
        foreach (['Dr Sara HADDAD', 'Dr Karima BENALI'] as $other) {
            $this->assertSame(MatchResult::SEPARATE, self::resolver([...self::filler(), $stored])->match(['name' => $other, 'phone' => self::PHONE])->kind, $other);
        }
        $woman = self::row('r1', ['name' => 'الدكتورة كريمة بنعلي', 'phone' => self::PHONE], 'dir-a.example');
        $this->assertSame(MatchResult::SEPARATE, self::resolver([...self::filler(), $woman])->match(['name' => 'Dr Karim Benali', 'phone' => self::PHONE])->kind);
    }

    public function test_a_one_letter_typo_counts_only_where_two_keys_of_different_kinds_agree(): void
    {
        $stored = self::row('r1', ['name' => 'Studio Riverside Dr Khaidiri Lina', 'phone' => self::PHONE, 'website' => self::SITE], 'dir-a.example');
        $m = self::resolver([...self::filler(), $stored])->match(['name' => 'Studio Riverside Dr Khadiri Lina', 'phone' => self::PHONE, 'website' => self::SITE]);
        $this->assertSame(MatchResult::MERGE, $m->kind);

        // On one key, a letter apart is another family as often as a typo.
        foreach ([['Dr Karim Bennani', 'Dr Karim Bennami'], ['Dr Erik Andersen', 'Dr Erik Anderson']] as [$a, $b]) {
            foreach (['phone' => self::PHONE, 'website' => self::SITE] as $key => $value) {
                $resolver = self::resolver([...self::filler(), self::row('r1', ['name' => $a, $key => $value], 'dir-a.example')]);
                $this->assertSame(MatchResult::SEPARATE, $resolver->match(['name' => $b, $key => $value])->kind, "$a / $b on $key");
            }
        }
        // A differing ending, or a short word, is another name even on two keys.
        foreach ([['Daniela Rossetti', 'Daniele Rossetti'], ['Karim Benali', 'Karima Benali']] as [$a, $b]) {
            $resolver = self::resolver([...self::filler(), self::row('r1', ['name' => $a, 'phone' => self::PHONE, 'website' => self::SITE], 'dir-a.example')]);
            $this->assertSame(MatchResult::SEPARATE, $resolver->match(['name' => $b, 'phone' => self::PHONE, 'website' => self::SITE])->kind, "$a / $b");
        }
    }

    public function test_a_practice_merges_into_the_one_practitioner_on_its_line(): void
    {
        // The one practitioner carrying the practice's phone: one row, whatever the names share.
        foreach ([
            ['Dental Centre Ouazzani', 'Pr. Hamid Ouazzani'],
            ['Dental Centre Lagoon', 'Dr. Nadia Elfassi'],
            ['Dental Centre Hassan II', 'Dr Hassan Tazi'],
        ] as [$practiceName, $personName]) {
            $practice = self::row('r1', ['name' => $practiceName, 'phone' => self::PHONE], 'dir-a.example');
            $m = self::resolver([...self::filler(), $practice])->match(['name' => $personName, 'phone' => self::PHONE]);
            $this->assertSame(MatchResult::MERGE, $m->kind, "$practiceName / $personName");
            $this->assertSame('phone', $m->via);
        }
        // On its website too.
        $site = self::row('r1', ['name' => 'Dental Centre Lagoon', 'website' => self::SITE], 'dir-a.example');
        $this->assertSame(MatchResult::MERGE, self::resolver([...self::filler(), $site])->match(['name' => 'Dr. Nadia Elfassi', 'website' => self::SITE])->kind);

        $practice = self::row('r1', ['name' => 'Dental Centre Lagoon', 'phone' => self::PHONE], 'dir-a.example');
        // Two practitioners on the line: one row per person, the practice its own.
        $other = self::row('r2', ['name' => 'Dr. Leila Ouazzani', 'phone' => self::PHONE], 'dir-b.example');
        $this->assertSame(MatchResult::SEPARATE, self::resolver([...self::filler(), $practice, $other])->match(['name' => 'Pr. Hamid Ouazzani', 'phone' => self::PHONE])->kind);
        // Two practitioners of one family on one phone are two people.
        $sister = self::row('r1', ['name' => 'Dr. Leila Ouazzani', 'phone' => self::PHONE], 'dir-a.example');
        $this->assertSame(MatchResult::SEPARATE, self::resolver([...self::filler(), $sister])->match(['name' => 'Dr. Hamid Ouazzani', 'phone' => self::PHONE])->kind);
        // Another practice on the line, unrelated (a broker's): the line is no key.
        $broker = self::row('r3', ['name' => 'Dental Clinic Harbour View', 'phone' => self::PHONE], 'broker.example');
        $this->assertSame(MatchResult::SEPARATE, self::resolver([...self::filler(), $practice, $broker])->match(['name' => 'Dr. Nadia Elfassi', 'phone' => self::PHONE])->kind);
        // A name with no title that is not a practice's is no practitioner to merge into.
        $this->assertSame(MatchResult::SEPARATE, self::resolver([...self::filler(), $practice])->match(['name' => 'Nadia Elfassi', 'phone' => self::PHONE])->kind);
    }

    public function test_the_whole_dataset_counts_the_identities_on_a_line_from_the_first_row_on(): void
    {
        // A re-match adds rows one by one: a third person on the line, not yet added, still counts.
        $practice = self::row('r1', ['name' => 'Dental Centre Lagoon', 'phone' => self::PHONE], 'dir-a.example');
        $person = self::row('r2', ['name' => 'Pr. Hamid Ouazzani', 'phone' => self::PHONE], 'dir-b.example');
        $third = self::row('r3', ['name' => 'Dr. Salma Idrissi', 'phone' => self::PHONE], 'dir-d.example');
        $index = EntityIndex::emptyFor([...self::filler(), $practice, $person, $third], self::SCHEMA, 'MA');
        foreach (self::filler() as $f) { $index->addRow($f); }
        $index->addRow($practice);
        $this->assertSame(MatchResult::SEPARATE, $index->match($person->fields, $person->sources, $person->fieldSources)->kind);

        $alone = EntityIndex::emptyFor([...self::filler(), $practice, $person], self::SCHEMA, 'MA');
        foreach (self::filler() as $f) { $alone->addRow($f); }
        $alone->addRow($practice);
        $this->assertSame(MatchResult::MERGE, $alone->match($person->fields, $person->sources, $person->fieldSources)->kind);
    }

    public function test_two_agreeing_keys_need_every_name_on_them_to_be_one(): void
    {
        // Names that share a rare word but are not one name written fuller or shorter stay apart,
        // whatever keys agree: two entities can print one line and one site.
        $stored = self::row('r1', ['name' => 'Montrose Dental Centre | Implants, Veneers, Whitening', 'phone' => self::PHONE, 'website' => self::SITE], 'dir-a.example');
        $cand = ['name' => 'Montrose Clinic - Implants, Veneers, Crowns', 'phone' => self::PHONE, 'website' => self::SITE];
        $this->assertSame(MatchResult::SEPARATE, self::resolver([...self::filler(), $stored])->match($cand)->kind);

        // Two names a broker prints its line and site on: apart, in an empty dataset too.
        foreach ([[], self::filler()] as $context) {
            $colline = self::row('r1', ['name' => 'Clinique La Colline', 'phone' => self::PHONE, 'website' => self::SITE], 'broker.example');
            $this->assertSame(MatchResult::SEPARATE, self::resolver([...$context, $colline])->match(['name' => 'Clinique Riviera', 'phone' => self::PHONE, 'website' => self::SITE])->kind);
            $atlas = self::row('r1', ['name' => 'Atlas Dental Clinic', 'phone' => self::PHONE, 'website' => self::SITE], 'broker.example');
            $this->assertSame(MatchResult::SEPARATE, self::resolver([...$context, $atlas])->match(['name' => 'Atlas Implant Center', 'phone' => self::PHONE, 'website' => self::SITE])->kind);
        }
    }

    public function test_in_a_schema_of_a_name_and_contacts_the_same_distinct_name_alone_merges(): void
    {
        $stored = self::row('r1', ['name' => 'Dr Yasmine KETTANI'], 'dir-a.example');
        $m = self::resolver([...self::filler(), $stored])->match(['name' => 'Dr. Yasmine Kettani', 'phone' => self::PHONE]);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('name', $m->via);

        // A word three other names carry ("Yasmine") makes it a namesake's name too.
        $namesakes = [];
        foreach (['Alaoui', 'Tazi', 'Idrissi'] as $i => $s) { $namesakes[] = self::row("y$i", ['name' => "Dr Yasmine $s"], 'dir-b.example'); }
        $this->assertSame(MatchResult::NEW, self::resolver([...self::filler(), ...$namesakes, $stored])->match(['name' => 'Dr. Yasmine Kettani'])->kind);
        // A one-word name is too short.
        $this->assertSame(MatchResult::NEW, self::resolver([...self::filler(), self::row('r1', ['name' => 'Kettani'], 'dir-a.example')])->match(['name' => 'Kettani'])->kind);

        // A schema with any other field (a price, a choice) is not bare: the name needs another field to agree.
        foreach ([['name' => 'price', 'type' => 'number', 'role' => 'value'], ['name' => 'speciality', 'type' => 'enum', 'role' => 'value']] as $extra) {
            $schema = [...self::SCHEMA, $extra];
            $this->assertSame(MatchResult::NEW, self::resolver([...self::filler(), $stored], $schema)->match(['name' => 'Dr. Yasmine Kettani'], $schema)->kind, $extra['name']);
        }
    }

    public function test_different_places_never_merge_by_name(): void
    {
        // A place the row's own source gives (a maps address), read when the index is built from stored rows.
        $stored = self::row('r1', ['name' => 'Dr Yasmine Kettani'], 'maps.example')
            ->with(['source' => ['host' => 'maps.example', 'url' => 'https://maps.example/?cid=1', 'address' => '9 Main Road, Rivertown']]);
        $resolver = self::resolver([...self::filler(), $stored]);
        $this->assertSame(MatchResult::NEW, $resolver->match(['name' => 'Dr. Yasmine Kettani'], null, ['hillcrest'])->kind);
        $this->assertSame(MatchResult::MERGE, $resolver->match(['name' => 'Dr. Yasmine Kettani'], null, ['rivertown'])->kind);

        // A city slug two directories' urls carry is a place too, with no address in the dataset.
        $rows = [...self::filler(),
            self::row('a1', ['name' => 'Dr Omar Lahlou', 'phone' => '0537 11 11 01'], 'dir-a.example', 'dentists/rivertown'),
            self::row('b1', ['name' => 'Dr Sara Haddad', 'phone' => '0537 11 11 02'], 'dir-b.example', 'listing/rivertown/p2'),
            self::row('b2', ['name' => 'Dr Lina Tazi', 'phone' => '0537 11 11 03'], 'dir-b.example', 'listing/hillcrest/p1'),
            self::row('a2', ['name' => 'Dr Nora Amrani', 'phone' => '0537 11 11 04'], 'dir-a.example', 'dentists/hillcrest'),
            self::row('r1', ['name' => 'Dr Yasmine Kettani', 'phone' => self::PHONE], 'dir-a.example', 'dentists/rivertown'),
        ];
        $index = EntityIndex::fromRows($rows, self::SCHEMA, 'MA');
        $this->assertSame(MatchResult::NEW, $index->match(['name' => 'Dr. Yasmine Kettani'], [['url' => 'https://dir-b.example/listing/hillcrest/p3']])->kind);
        $m = $index->match(['name' => 'Dr. Yasmine Kettani'], [['url' => 'https://dir-b.example/listing/rivertown/p3']]);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('r1', $m->rowId);
    }

    public function test_a_differing_filled_field_keeps_a_name_alone_from_merging(): void
    {
        $schema = [
            ['name' => 'title', 'type' => 'string', 'role' => 'identity', 'required' => true],
            ['name' => 'authors', 'type' => 'text', 'role' => 'value'],
            ['name' => 'pages', 'type' => 'number', 'role' => 'value'],
        ];
        $stored = self::row('r1', ['title' => 'Adaptive Query Routing For Sensor Grids', 'authors' => 'L. Okafor, M. Brandt', 'pages' => '12'], 'dir-a.example');
        $resolver = self::resolver([$stored], $schema);
        $same = ['title' => 'Adaptive Query Routing for Sensor Grids', 'authors' => 'Lena Okafor, Marc Brandt'];
        $this->assertSame(MatchResult::MERGE, $resolver->match($same + ['pages' => '12.0'], $schema)->kind);
        $this->assertSame(MatchResult::NEW, $resolver->match($same + ['pages' => '14'], $schema)->kind);
    }

    public function test_a_value_shared_with_other_entities_forms_no_key(): void
    {
        // One host gave the line to three entities or more: kept on each, flagged shared.
        $stored = self::row('r1', ['name' => 'Karim Benali', 'phone' => self::PHONE], 'dir-a.example', 'list', ['shared']);
        $keys = EntityKeys::of($stored->fields, self::SCHEMA, Normalizer::forLocation('MA'), [], $stored->fieldSources);
        $this->assertArrayNotHasKey('phone', $keys->strong);

        $resolver = self::resolver([...self::filler(), $stored]);
        $flagged = self::row('x', ['name' => 'Sara Haddad', 'phone' => self::PHONE], 'dir-a.example', 'list', ['shared']);
        $this->assertSame(MatchResult::NEW, $resolver->match($flagged->fields, null, [], $flagged->fieldSources)->kind, 'no key, so not even kept apart on it');
        // Another source giving it without the flag makes it a key again.
        $plain = self::row('x', ['name' => 'Karim Benali Jr', 'phone' => self::PHONE], 'dir-b.example');
        $this->assertSame(MatchResult::NEW, $resolver->match($plain->fields, null, [], $plain->fieldSources)->kind, 'the stored side still has no key');
    }
}
