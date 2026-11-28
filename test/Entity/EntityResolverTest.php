<?php
namespace Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\EntityResolver;
use App\Lib\Harvester\Entity\MatchResult;
use App\Lib\Harvester\Entity\MergePolicy;
use App\Lib\Harvester\Entity\Normalizer;
use PHPUnit\Framework\TestCase;

final class EntityResolverTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'required' => false],
        ['name' => 'email', 'type' => 'email', 'role' => 'contact', 'required' => false],
        ['name' => 'website', 'type' => 'url', 'role' => 'contact', 'required' => false],
        ['name' => 'city', 'type' => 'string', 'role' => 'value', 'required' => false],
    ];

    private const NO_LOCALITY_SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'required' => false],
    ];

    private static function row(string $id, array $fields, string $host = 'dir-a.example', string $review = 'pending'): DatasetRow
    {
        $seen = ['host' => $host, 'url' => "https://$host/list?p=1", 'at' => '2026-11-10T09:00:00Z'];
        return new DatasetRow($id, 'd1', 1, $fields, ['host' => $host, 'url' => $seen['url']], [], 60, $review, null,
            'raw:' . $id, array_map(static fn($v) => [['value' => $v] + $seen], array_filter($fields, static fn($v) => $v !== '')), [$seen]);
    }

    private static function resolver(array $rows, array $schema = self::SCHEMA, array $dedup = []): EntityResolver
    {
        return EntityResolver::fromRows($rows, $schema, Normalizer::forLocation('MA'), $dedup);
    }

    public function test_name_variants_merge_with_both_sources(): void
    {
        // Modelled on the spec example: the same person, written two ways on two listings,
        // with no strong key in common and the same locality.
        $stored = self::row('r1', ['name' => 'Benali El Amrani Karim', 'phone' => '', 'email' => '', 'website' => '', 'city' => 'Rivertown']);
        $resolver = self::resolver([$stored]);

        $incoming = ['name' => 'Dr. Elamrani karim BENALI', 'phone' => '0522 12 34 56', 'email' => '', 'website' => '', 'city' => 'RIVERTOWN'];
        $m = $resolver->match($incoming, self::SCHEMA);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('r1', $m->rowId);
        $this->assertSame('identity', $m->via);

        $seen = ['host' => 'dir-b.example', 'url' => 'https://dir-b.example/p/7', 'at' => '2026-11-12T09:00:00Z'];
        $merged = (new MergePolicy(self::SCHEMA, Normalizer::forLocation('MA')))->merge($stored, $incoming, $seen, $filled);
        $this->assertSame(['phone'], $filled);
        $this->assertSame('Benali El Amrani Karim', $merged->fields['name'], 'the stored name stays');
        $this->assertSame('0522 12 34 56', $merged->fields['phone']);
        $this->assertSame(['dir-a.example', 'dir-b.example'], array_column($merged->sources, 'host'));
        $this->assertSame(['dir-a.example', 'dir-b.example'], array_column($merged->fieldSources['name'], 'host'));
        $this->assertSame(['dir-a.example', 'dir-b.example'], array_column($merged->fieldSources['city'], 'host'), 'an equal value adds a source');
        $this->assertSame(['dir-b.example'], array_column($merged->fieldSources['phone'], 'host'));

        // Once merged, the row is found by its new phone too.
        $resolver->add('r1', $merged->fields, $merged->fieldSources);
        $again = $resolver->match(['name' => 'Karim Benali', 'phone' => '+212522123456', 'city' => ''], self::SCHEMA);
        $this->assertSame(MatchResult::MERGE, $again->kind);
        $this->assertSame('phone', $again->via);
    }

    public function test_shared_phone_with_conflicting_names_stays_separate(): void
    {
        // Two different people at one switchboard.
        $resolver = self::resolver([self::row('r1', ['name' => 'Karim Benali', 'phone' => '0522 12 34 56', 'city' => 'Rivertown'])]);

        $m = $resolver->match(['name' => 'Sara Haddad', 'phone' => '+212 522-123456', 'city' => 'Rivertown'], self::SCHEMA);
        $this->assertSame(MatchResult::SEPARATE, $m->kind);
        $this->assertSame(['r1'], $m->rowIds);
        $this->assertSame(['shared_key' => [['key' => 'phone', 'value' => '+212522123456', 'rows' => ['r1']]]], $m->notes());
        $this->assertSame(['r1' => ['shared_key' => [['key' => 'phone', 'value' => '+212522123456', 'rows' => ['new1']]]]],
            $m->reciprocalNotes('new1'), 'the shared key is recorded on both rows');

        // A shared phone with a compatible identity (one side's tokens contain the other's) merges.
        $same = $resolver->match(['name' => 'Dr Karim Benali Junior', 'phone' => '0522123456'], self::SCHEMA);
        $this->assertSame(MatchResult::MERGE, $same->kind);
        $this->assertSame('phone', $same->via);
        // With no identity on one side, a shared phone alone is not enough...
        $this->assertSame(MatchResult::SEPARATE, $resolver->match(['name' => '', 'phone' => '0522123456'], self::SCHEMA)->kind);
        // ... but an agreeing locality on both sides is a second signal.
        $this->assertSame(MatchResult::MERGE, $resolver->match(['name' => '', 'phone' => '0522123456', 'city' => 'Rivertown'], self::SCHEMA)->kind);
    }

    public function test_shared_phone_with_different_other_strong_key_stays_separate(): void
    {
        $resolver = self::resolver([self::row('r1', ['name' => 'Karim Benali', 'phone' => '0522 12 34 56', 'email' => 'karim@mail-one.example'])]);
        $m = $resolver->match(['name' => 'Karim Benali', 'phone' => '0522123456', 'email' => 'kbenali@mail-two.example'], self::SCHEMA);
        $this->assertSame(MatchResult::SEPARATE, $m->kind);
        $this->assertSame([['key' => 'phone', 'value' => '+212522123456', 'rows' => ['r1']]], $m->notes()['shared_key']);
        $this->assertArrayHasKey('r1', $m->reciprocalNotes('new1'));
    }

    public function test_thin_identity_on_shared_phone_needs_a_second_signal(): void
    {
        $phone = '0522 12 34 56';
        $cases = [
            ['Karim Benali', 'Dr Benali'],
            ['Rivertown Clinic', 'Clinic'],
            ['M. Smith', 'A. Smith'],
            ['Dr. M. Smith', 'A. Smith'],
            ['Karim Benali', 'Dr.'],
            ['Karim A. Benali', 'Karim B. Benali'],
        ];
        foreach ($cases as [$stored, $incoming]) {
            $resolver = self::resolver([self::row('r1', ['name' => $stored, 'phone' => $phone])]);
            $m = $resolver->match(['name' => $incoming, 'phone' => $phone], self::SCHEMA);
            $this->assertSame(MatchResult::SEPARATE, $m->kind, "$stored / $incoming");
            $this->assertSame('phone', $m->notes()['shared_key'][0]['key']);
        }

        // A second agreeing strong key is enough for a thin identity.
        $resolver = self::resolver([self::row('r1', ['name' => 'Karim Benali', 'phone' => $phone, 'email' => 'kb@clinic-one.example'])]);
        $m = $resolver->match(['name' => 'Dr Benali', 'phone' => $phone, 'email' => 'KB@clinic-one.example'], self::SCHEMA);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('email', $m->via);
        // ... but differing initials stay a conflict whatever else agrees.
        $r1 = self::resolver([self::row('r1', ['name' => 'M. Smith', 'phone' => $phone, 'city' => 'Rivertown'])]);
        $this->assertSame(MatchResult::SEPARATE, $r1->match(['name' => 'A. Smith', 'phone' => $phone, 'city' => 'Rivertown'], self::SCHEMA)->kind);
        $r2 = self::resolver([self::row('r1', ['name' => 'Karim A. Benali', 'phone' => $phone, 'city' => 'Rivertown'])]);
        $this->assertSame(MatchResult::SEPARATE, $r2->match(['name' => 'Karim B. Benali', 'phone' => $phone, 'city' => 'Rivertown'], self::SCHEMA)->kind);
    }

    public function test_soft_merge_needs_locality_on_both_sides(): void
    {
        $resolver = self::resolver([self::row('r1', ['name' => 'Benali El Amrani Karim', 'city' => 'Rivertown'])]);
        $this->assertSame(MatchResult::NEW, $resolver->match(['name' => 'Dr. Elamrani karim BENALI', 'city' => ''], self::SCHEMA)->kind);
        $this->assertSame(MatchResult::NEW, $resolver->match(['name' => 'Dr. Elamrani karim BENALI', 'city' => '   '], self::SCHEMA)->kind);
    }

    public function test_generic_tokens_do_not_count_toward_a_soft_merge(): void
    {
        $rows = [self::row('r0', ['name' => 'Al Amal Nour Medical Center', 'city' => 'Rivertown'])];
        foreach (['North', 'South', 'East', 'West', 'Lake', 'Park', 'Bay'] as $i => $w) {
            $rows[] = self::row('g' . $i, ['name' => "$w Medical Center", 'city' => 'Elsewhere']);
        }
        $resolver = self::resolver($rows);
        $this->assertSame(MatchResult::NEW, $resolver->match(['name' => 'Medical Center', 'city' => 'Rivertown'], self::SCHEMA)->kind);
        // Distinctive tokens still count.
        $m = $resolver->match(['name' => 'Amal Medical Center', 'city' => 'Rivertown'], self::SCHEMA);
        $this->assertSame(MatchResult::NEW, $m->kind, 'one distinctive token is not enough');
        $m2 = $resolver->match(['name' => 'Amal Nour Medical Center', 'city' => 'Rivertown'], self::SCHEMA);
        $this->assertSame(MatchResult::MERGE, $m2->kind, 'two distinctive tokens are');
        $this->assertSame('r0', $m2->rowId);
    }

    public function test_joined_tokens_never_override_a_conflicting_phone(): void
    {
        $resolver = self::resolver([self::row('r1', ['name' => 'Ann Abel Smith', 'phone' => '0522 12 34 56', 'city' => 'Rivertown'])]);
        $m = $resolver->match(['name' => 'Annabel Smith', 'phone' => '0661 23 45 67', 'city' => 'Rivertown'], self::SCHEMA);
        $this->assertSame(MatchResult::NEW, $m->kind);
    }

    public function test_profile_urls_on_one_directory_host_are_not_a_key(): void
    {
        $schema = [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'profile_url', 'type' => 'url', 'role' => 'contact'],
            ['name' => 'source_link', 'type' => 'url'],
        ];
        $resolver = self::resolver([self::row('r1', ['name' => 'Karim Benali', 'profile_url' => 'https://dir-a.example/p/1', 'source_link' => 'https://dir-a.example/l'])], $schema);
        $m = $resolver->match(['name' => 'Sara Haddad', 'profile_url' => 'https://dir-a.example/p/2', 'source_link' => 'https://dir-a.example/l'], $schema);
        $this->assertSame(MatchResult::NEW, $m->kind);

        $this->assertSame(['website'], Normalizer::websiteFieldNames([['name' => 'website', 'type' => 'url'], ['name' => 'detail_url', 'type' => 'url']]));
        $this->assertSame([], Normalizer::websiteFieldNames([['name' => 'name', 'type' => 'string'], ['name' => 'url', 'type' => 'url', 'role' => 'contact']]));
        $this->assertSame([], Normalizer::websiteFieldNames([['name' => 'url', 'type' => 'url'], ['name' => 'listing', 'type' => 'url']]));
        $this->assertSame([], Normalizer::websiteFieldNames([['name' => 'page', 'type' => 'url', 'role' => 'contact']]));
        $this->assertSame(['web_site', 'homepage', 'official_url', 'own'], Normalizer::websiteFieldNames([
            ['name' => 'web_site', 'type' => 'url'], ['name' => 'homepage', 'type' => 'url'],
            ['name' => 'official_url', 'type' => 'url'], ['name' => 'own', 'type' => 'url', 'role' => 'contact'],
            ['name' => 'contact_link', 'type' => 'url', 'role' => 'contact'],
        ]));
    }

    public function test_a_bare_url_field_of_directory_profiles_is_not_a_key(): void
    {
        $schema = [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'city', 'type' => 'string'],
            ['name' => 'url', 'type' => 'url'],
        ];
        $resolver = self::resolver([self::row('r1', ['name' => 'Rivertown Clinic', 'city' => 'Rivertown', 'url' => 'https://dir-a.example/p/1'])], $schema);
        $m = $resolver->match(['name' => 'Clinic', 'city' => 'Rivertown', 'url' => 'https://dir-a.example/p/2'], $schema);
        $this->assertSame(MatchResult::NEW, $m->kind);
    }

    public function test_whitespace_only_dedup_value_forms_no_key(): void
    {
        $resolver = self::resolver([self::row('r1', ['name' => 'Karim Benali', 'city' => '   '])], self::SCHEMA, ['city']);
        $this->assertSame(MatchResult::NEW, $resolver->match(['name' => 'Sara Haddad', 'city' => ' '], self::SCHEMA)->kind);
    }

    public function test_e164_and_digits_only_phones_never_conflict(): void
    {
        // No region: a national number can't become E.164 and stays in digits-only form.
        $resolver = EntityResolver::fromRows([self::row('r1', ['name' => 'Karim Benali', 'phone' => '+212 522 12 34 56', 'city' => 'Rivertown'])],
            self::SCHEMA, new Normalizer());
        $m = $resolver->match(['name' => 'Karim Benali', 'phone' => '0522 12 34 56', 'city' => 'Rivertown'], self::SCHEMA);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('identity', $m->via);
    }

    public function test_soft_merge_off_without_locality_field(): void
    {
        $rows = [self::row('r1', ['name' => 'Benali El Amrani Karim', 'phone' => ''])];
        $m = self::resolver($rows, self::NO_LOCALITY_SCHEMA)->match(['name' => 'Dr. Elamrani karim BENALI', 'phone' => ''], self::NO_LOCALITY_SCHEMA);
        $this->assertSame(MatchResult::NEW, $m->kind);

        // With a locality field, disagreeing localities block the soft merge as well.
        $m2 = self::resolver([self::row('r1', ['name' => 'Benali El Amrani Karim', 'city' => 'Rivertown'])])
            ->match(['name' => 'Dr. Elamrani karim BENALI', 'city' => 'Hillcrest'], self::SCHEMA);
        $this->assertSame(MatchResult::NEW, $m2->kind);

        // One shared long token is not enough, and a conflicting strong key blocks it.
        $r = self::resolver([self::row('r1', ['name' => 'Karim Benali', 'phone' => '0522 12 34 56', 'city' => 'Rivertown'])]);
        $this->assertSame(MatchResult::NEW, $r->match(['name' => 'Benali', 'city' => 'Rivertown'], self::SCHEMA)->kind);
        $this->assertSame(MatchResult::NEW, $r->match(['name' => 'Karim Benali', 'phone' => '0661 00 00 00', 'city' => 'Rivertown'], self::SCHEMA)->kind);
    }

    public function test_candidate_matching_two_rows_attaches_to_strongest_and_notes_duplicate(): void
    {
        $resolver = self::resolver([
            self::row('r1', ['name' => 'Karim Benali', 'phone' => '0522 12 34 56']),
            self::row('r2', ['name' => 'Karim Benali', 'email' => 'K.Benali@clinic-one.example']),
        ]);
        $m = $resolver->match(['name' => 'Karim Benali', 'phone' => '0522123456', 'email' => 'k.benali@clinic-one.example'], self::SCHEMA);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('r2', $m->rowId, 'email outranks phone');
        $this->assertSame('email', $m->via);
        $this->assertSame(['r1'], $m->possibleDuplicates);
        $this->assertSame(['possible_duplicate' => ['r1']], $m->notes());
        $this->assertSame(['r1' => ['possible_duplicate' => ['r2']]], $m->reciprocalNotes('r2'));
    }

    public function test_user_dedup_key_is_a_strong_key_and_cut_rows_are_indexed(): void
    {
        $resolver = self::resolver([self::row('r1', ['name' => 'Karim Benali', 'phone' => '', 'city' => 'Rivertown'], 'dir-a.example', 'cut')],
            self::SCHEMA, ['city']);
        $m = $resolver->match(['name' => 'Totally Different', 'city' => 'rivertown'], self::SCHEMA);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('dedup', $m->via);
        $this->assertSame('r1', $m->rowId);
    }

    public function test_website_on_a_non_source_host_is_not_a_key(): void
    {
        $resolver = self::resolver([self::row('r1', ['name' => 'Karim Benali', 'website' => 'https://www.facebook.com/x'])]);
        $this->assertSame(MatchResult::NEW, $resolver->match(['name' => 'Sara Haddad', 'website' => 'https://facebook.com/x'], self::SCHEMA)->kind);

        $r2 = self::resolver([self::row('r1', ['name' => 'Karim Benali', 'website' => 'https://www.clinic-one.example/'])]);
        $m = $r2->match(['name' => 'Dr Karim Benali', 'website' => 'clinic-one.example/about'], self::SCHEMA);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('website', $m->via);
    }

    public function test_a_phone_on_more_than_three_identities_turns_generic(): void
    {
        // A listing's own switchboard printed on every entry: four different people carry it.
        $names = ['Hicham Bennani Smires', 'Leila Kabbaj Lahlou', 'Omar Tazi Idrissi', 'Nadia Alaoui Fassi'];
        $rows = [];
        foreach ($names as $i => $n) {
            $rows[] = self::row('r' . $i, ['name' => $n, 'phone' => '+212522000100', 'email' => '', 'website' => '', 'city' => 'Rabat']);
        }
        $three = self::resolver(array_slice($rows, 0, 3));
        $this->assertSame([], $three->genericKeys(), 'three identities sharing a number keep it as a key');
        $m = $three->match(['name' => 'Karim Benjelloun Tahiri', 'phone' => '+212522000100', 'city' => 'Rabat']);
        $this->assertSame(MatchResult::SEPARATE, $m->kind);

        $four = self::resolver($rows);
        $this->assertSame([['key' => 'phone', 'value' => '+212522000100']], $four->genericKeys());
        // No longer a key: no shared_key note, and it no longer blocks an identity merge with a
        // row whose own number differs.
        $m = $four->match(['name' => 'Karim Benjelloun Tahiri', 'phone' => '+212522000100', 'city' => 'Rabat']);
        $this->assertSame(MatchResult::NEW, $m->kind);
        $this->assertSame([], $m->notes());
        $own = self::resolver(array_merge($rows, [self::row('r9', ['name' => 'Samir Chraibi Amrani', 'phone' => '+212522000999', 'email' => '', 'website' => '', 'city' => 'Rabat'])]));
        $m = $own->match(['name' => 'Samir Chraibi Amrani', 'phone' => '+212522000100', 'city' => 'Rabat']);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('r9', $m->rowId);
    }

    public function test_one_identity_seen_many_times_never_makes_a_key_generic(): void
    {
        $rows = [];
        foreach (['Hicham Bennani Smires', 'Dr. Hicham Bennani', 'H. Bennani Smires', 'Bennani Smires Hicham', 'Hicham Smires'] as $i => $n) {
            $rows[] = self::row('r' . $i, ['name' => $n, 'phone' => '+212522000100', 'email' => '', 'website' => '', 'city' => 'Rabat']);
        }
        $this->assertSame([], self::resolver($rows)->genericKeys());
    }

    public function test_shared_key_notes_refer_to_at_most_five_rows(): void
    {
        $m = MatchResult::separate(['a', 'b', 'c', 'd', 'e', 'f', 'g'], [
            ['key' => 'phone', 'value' => '+1', 'rows' => ['a', 'b', 'c', 'd']],
            ['key' => 'email', 'value' => 'x@y.test', 'rows' => ['e', 'f', 'g']],
        ]);
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], array_merge(...array_column($m->notes()['shared_key'], 'rows')));
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], array_keys($m->reciprocalNotes('new')), 'rows past the cap get no reciprocal note');

        $notes = [];
        foreach (['r1', 'r2', 'r3', 'r4', 'r5', 'r6', 'r7'] as $r) {
            $notes = MatchResult::addNotes($notes, ['shared_key' => [['key' => 'phone', 'value' => '+1', 'rows' => [$r]]]]);
        }
        $this->assertCount(5, $notes['shared_key'], 'a row stops collecting references at the cap');
    }

    public function test_generic_tokens_are_not_looked_up(): void
    {
        // 40 rows share the token "group"; a candidate sharing only that token and one
        // other common word finds none of them as identity candidates.
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = self::row('r' . $i, ['name' => 'Group Person' . $i . ' Family' . $i, 'phone' => '', 'email' => '', 'website' => '', 'city' => 'Rabat']);
        }
        $resolver = self::resolver($rows);
        $look = new \ReflectionMethod($resolver, 'identityCandidates');
        $generic = (new \ReflectionMethod($resolver, 'genericTokenTest'))->invoke($resolver);
        $cand = \App\Lib\Harvester\Entity\EntityKeys::of(['name' => 'Group Person7 Family7'], self::SCHEMA, Normalizer::forLocation('MA'));
        $this->assertSame(['r7'], $look->invoke($resolver, $cand, $generic));
        $this->assertSame('r7', $resolver->match(['name' => 'Group Person7 Family7', 'city' => 'Rabat'])->rowId);
    }

    public function test_a_word_most_rows_carry_is_generic_for_the_dataset_and_a_rare_one_is_not(): void
    {
        $rows = [];
        foreach (['Atlas', 'Benali', 'Chraibi', 'Doukkali', 'Fassi'] as $i => $n) {
            $rows[] = self::row("r$i", ['name' => "Cabinet Dentaire $n"]);
        }
        $r = self::resolver($rows);
        $this->assertTrue($r->isGenericToken('dentaire'));
        $this->assertFalse($r->isGenericToken('benali'));
    }
}
