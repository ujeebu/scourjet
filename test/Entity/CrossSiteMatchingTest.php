<?php
namespace Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\EntityIndex;
use App\Lib\Harvester\Entity\EntityKeys;
use App\Lib\Harvester\Entity\EntityResolver;
use App\Lib\Harvester\Entity\LocalityEvidence;
use App\Lib\Harvester\Entity\MatchResult;
use App\Lib\Harvester\Entity\Normalizer;
use PHPUnit\Framework\TestCase;

/**
 * The same entity seen on two sites, named differently there: words the whole dataset carries
 * don't keep the names apart, and a thin core still needs a second, independent signal.
 * Fixtures are made up.
 */
final class CrossSiteMatchingTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'required' => false],
        ['name' => 'email', 'type' => 'email', 'role' => 'contact', 'required' => false],
    ];

    private const PHONE = '0522 12 34 56';

    private static function row(string $id, array $fields, string $host): DatasetRow
    {
        $seen = ['host' => $host, 'url' => "https://$host/list", 'at' => '2026-11-10T09:00:00Z'];
        return new DatasetRow($id, 'd1', 1, $fields, ['host' => $host, 'url' => $seen['url']], [], 60, 'pending', null,
            'raw:' . $id, array_map(static fn($v) => [['value' => $v] + $seen], array_filter($fields, static fn($v) => $v !== '')), [$seen]);
    }

    /**
     * Rows whose names all carry the dataset's kind words ("Atelier Studio ...", "Maison ..."),
     * so those words are generic for it.
     *
     * @return list<DatasetRow>
     */
    private static function filler(int $n = 12): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = self::row("f$i", ['name' => ($i % 2 ? 'Atelier Studio Person' : 'Maison Person') . chr(97 + $i) . 'x' . chr(98 + $i)], 'dir-c.example');
        }
        return $out;
    }

    private static function resolver(array $rows): EntityResolver
    {
        return EntityResolver::fromRows($rows, self::SCHEMA, Normalizer::forLocation('MA'));
    }

    public function test_generic_dataset_tokens_dont_block_compatibility(): void
    {
        // "Atelier Studio Benali Karim" on one site, "Maison Karim Benali" on another, one phone.
        // Their cores {benali, karim} are the same; only the dataset's kind words differ.
        $rows = [...self::filler(), self::row('r1', ['name' => 'Atelier Studio Benali Karim', 'phone' => self::PHONE], 'dir-a.example')];
        $m = self::resolver($rows)->match(['name' => 'Maison Karim Benali', 'phone' => self::PHONE]);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('r1', $m->rowId);
        $this->assertSame('phone', $m->via);

        // A different core still conflicts, generic words or not.
        $m = self::resolver($rows)->match(['name' => 'Maison Sara Haddad', 'phone' => self::PHONE]);
        $this->assertSame(MatchResult::SEPARATE, $m->kind);

        // Without the dataset making them generic, the kind words keep the names apart, as before.
        $alone = self::resolver([self::row('r1', ['name' => 'Atelier Studio Benali Karim', 'phone' => self::PHONE], 'dir-a.example')]);
        $this->assertSame(MatchResult::SEPARATE, $alone->match(['name' => 'Maison Karim Benali', 'phone' => self::PHONE])->kind);
    }

    public function test_thin_core_with_phone_only_stays_separate(): void
    {
        // {benali} ⊂ {karim, benali}: compatible cores, but a thin one, and the phone is the only signal.
        // (Untitled: "Dr Karim Benali" names the one practitioner on the practice's line, see
        // OneEntityOfTwoNamesTest::test_a_practice_merges_into_the_one_practitioner_on_its_line.)
        $rows = [...self::filler(), self::row('r1', ['name' => 'Atelier Studio Benali', 'phone' => self::PHONE, 'email' => 'desk@benali-one.example'], 'dir-a.example')];
        $m = self::resolver($rows)->match(['name' => 'Karim Benali', 'phone' => self::PHONE]);
        $this->assertSame(MatchResult::SEPARATE, $m->kind);
        $this->assertSame('phone', $m->notes()['shared_key'][0]['key']);

        // A second, independent strong key agreeing is the second signal, when every name on the
        // keys is one ("Maison Benali": the kind words differ only).
        $m = self::resolver($rows)->match(['name' => 'Maison Benali', 'phone' => self::PHONE, 'email' => 'DESK@benali-one.example']);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('r1', $m->rowId);
        // The one practitioner on the practice's line: the practice's row is theirs
        // (OneEntityOfTwoNamesTest::test_a_practice_merges_into_the_one_practitioner_on_its_line).
        $m = self::resolver($rows)->match(['name' => 'Dr Karim Benali', 'phone' => self::PHONE, 'email' => 'DESK@benali-one.example']);
        $this->assertSame(MatchResult::MERGE, $m->kind);

        // A single-token core is no second signal, even the same one on both sides.
        $m = self::resolver($rows)->match(['name' => 'Maison Benali', 'phone' => self::PHONE]);
        $this->assertSame(MatchResult::SEPARATE, $m->kind);
    }

    public function test_same_core_compares_every_token_short_ones_and_numbers_too(): void
    {
        // Thin cores (one long token each) whose full cores differ only by a short token or a
        // number are different entities: model 8 and model 8 II.
        $rows = [...self::filler(), self::row('r1', ['name' => 'Atelier Bravo 8', 'phone' => self::PHONE], 'dir-a.example')];
        $this->assertSame(MatchResult::SEPARATE, self::resolver($rows)->match(['name' => 'Maison Bravo 8 II', 'phone' => self::PHONE])->kind);
        // The same full core of two tokens is a second signal.
        $this->assertSame(MatchResult::MERGE, self::resolver($rows)->match(['name' => 'Maison Bravo 8', 'phone' => self::PHONE])->kind);
    }

    /**
     * Rows of two directories whose urls name the town: dir-a.example/listing/<town>/<slug>,
     * dir-b.example/find/<town>?page=N. Their names carry the dataset's kind words.
     *
     * @return list<DatasetRow>
     */
    private static function townRows(): array
    {
        $out = [];
        $towns = ['rivertown', 'hillcrest', 'lakeside'];
        for ($i = 0; $i < 12; $i++) {
            $town = $towns[$i % 3];
            $name = ($i % 2 ? 'Atelier Studio Person' : 'Maison Person') . chr(97 + $i) . 'q' . chr(98 + $i);
            $slug = strtolower(str_replace(' ', '-', $name));
            $host = $i < 6 ? 'dir-a.example' : 'dir-b.example';
            $url = $host === 'dir-a.example' ? "https://dir-a.example/listing/$town" : "https://dir-b.example/find/$town?page=2";
            $row = self::row("t$i", ['name' => $name, 'phone' => '0522 50 00 ' . sprintf('%02d', $i)], $host);
            $seen = ['host' => $host, 'url' => $url, 'at' => '2026-11-10T09:00:00Z']
                + ($host === 'dir-a.example' ? ['detail_url' => "https://dir-a.example/listing/$town/$slug"] : []);
            $out[] = $row->with(['source' => $seen, 'sources' => [$seen]]);
        }
        // A maps place per town: its kept address vouches for the town slugs.
        foreach ($towns as $k => $town) {
            $place = ['host' => 'maps.example', 'url' => "https://maps.example/?cid=9$k", 'address' => '1 Some Road, ' . ucfirst($town)];
            $out[] = self::row("mp$k", ['name' => 'Maison Place' . chr(97 + $k) . 'w', 'phone' => '0522 51 00 0' . $k], 'maps.example')
                ->with(['source' => $place, 'sources' => [$place]]);
        }
        return $out;
    }

    private static function seenOn(DatasetRow $row, string $url): DatasetRow
    {
        $seen = ['host' => (string) parse_url($url, PHP_URL_HOST), 'url' => $url, 'at' => '2026-11-10T09:00:00Z'];
        return $row->with(['source' => $seen, 'sources' => [$seen]]);
    }

    public function test_locality_from_listing_path_and_address_text(): void
    {
        $schema = [...self::SCHEMA, ['name' => 'hq', 'type' => 'address', 'required' => false]];
        $rows = self::townRows();
        // A town only one host's paths name is vouched for by another row's address.
        $rows[] = self::seenOn(self::row('m1', ['name' => 'Maison Person Mapsone', 'phone' => '0522 60 00 01'], 'maps.example'), 'https://maps.example/?cid=1')
            ->with(['source' => ['host' => 'maps.example', 'url' => 'https://maps.example/?cid=1', 'address' => '4 Example Street, Seaview 20000']]);
        $rows[] = self::seenOn(self::row('s1', ['name' => 'Maison Person Seaone', 'phone' => '0522 60 00 02'], 'dir-c.example'), 'https://dir-c.example/area/seaview');
        $ev = LocalityEvidence::fromRows($rows, $schema, 'MA');

        // The town slug on two hosts' listing and detail paths; not the template word, not the
        // page number, not the row's own name slug.
        $this->assertSame(['rivertown'], $ev->ofRow($rows[0]));
        $this->assertSame(['hillcrest'], $ev->ofRow($rows[7]));
        // The maps place's address, all of its tokens of 3+ characters ("Street" is compared as "st").
        $this->assertSame(['example', 'seaview', '20000'], $ev->ofRow($rows[15]));
        // A path token one host names, vouched for by that address.
        $this->assertSame(['seaview'], $ev->ofRow($rows[16]));
        // Path tokens are kept apart from address tokens.
        $this->assertSame([[], ['rivertown']], $ev->splitOfRow($rows[0]));
        // Without an address naming it, a slug is no place, however many hosts carry it.
        $noAddress = LocalityEvidence::fromRows(array_slice(self::townRows(), 0, 12), $schema, 'MA');
        $this->assertSame([], $noAddress->ofRow($rows[0]));
        // A candidate: its sightings, and an address-typed field (whatever its name).
        $this->assertSame(['harbour', 'quay', 'lakeside'], $ev->tokensFor(['name' => 'Someone', 'hq' => 'Harbour Quay'],
            [['url' => 'https://dir-b.example/find/lakeside?page=3']]));
        // Without the rows vouching, a path names no place.
        $this->assertSame([], LocalityEvidence::none($schema)->tokensFor(['name' => 'Someone'], [['url' => 'https://dir-b.example/find/lakeside']]));
    }

    public function test_thin_core_with_phone_and_locality_merges_across_hosts(): void
    {
        $stored = self::seenOn(self::row('r1', ['name' => 'Atelier Studio Benali', 'phone' => self::PHONE], 'dir-a.example'), 'https://dir-a.example/listing/rivertown');
        $index = EntityIndex::fromRows([...self::townRows(), $stored], self::SCHEMA, 'MA');

        // {benali} ⊂ {karim, benali} with one phone: the town both directories name is the second signal.
        $m = $index->match(['name' => 'Dr Karim Benali', 'phone' => self::PHONE], [['url' => 'https://dir-b.example/find/rivertown?page=4']]);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('r1', $m->rowId);
        $this->assertSame('phone', $m->via);
        $this->assertSame(['rivertown'], $index->localityFor(['name' => 'Dr Karim Benali'], [['url' => 'https://dir-b.example/find/rivertown?page=4']]));

        // Another town, or no town at all: the phone alone is not enough (for a name with no
        // title: a titled one is the one practitioner on the practice's line).
        $this->assertSame(MatchResult::SEPARATE, $index->match(['name' => 'Karim Benali', 'phone' => self::PHONE], [['url' => 'https://dir-b.example/find/hillcrest']])->kind);
        $this->assertSame(MatchResult::SEPARATE, $index->match(['name' => 'Karim Benali', 'phone' => self::PHONE])->kind);

        // With no strong key, the same town read from url paths alone is no soft merge (a name
        // that contains the other; the very same name is EntityResolver's name-alone rule) ...
        $index->addRow(self::seenOn(self::row('r2', ['name' => 'Maison Sara Haddad', 'phone' => ''], 'dir-a.example'), 'https://dir-a.example/listing/hillcrest'));
        $this->assertSame(MatchResult::NEW, $index->match(['name' => 'Dr. Haddad Sara Lina'], [['url' => 'https://dir-b.example/find/hillcrest?page=2']])->kind);
        // ... while the same town in both addresses is (the soft path, without a locality column).
        $index->addRow(self::row('r3', ['name' => 'Maison Nadia Tazi', 'phone' => ''], 'maps.example')
            ->with(['source' => ['host' => 'maps.example', 'url' => 'https://maps.example/?cid=77', 'address' => '9 Main Road, Hillcrest']]));
        $m = $index->match(['name' => 'Dr. Tazi Nadia'], [['url' => 'https://maps.example/?cid=78', 'address' => '9, Main Road - HILLCREST']]);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('identity', $m->via);
    }

    public function test_product_same_model_number_and_seller_agnostic_name_merges(): void
    {
        // Two shops list one product: each prefixes or suffixes the name with its own words, which
        // every one of its rows carries. The model number is the dataset's (default) duplicate key.
        $schema = [
            ['name' => 'product', 'type' => 'string', 'role' => 'identity', 'required' => true],
            ['name' => 'model', 'type' => 'string', 'role' => 'identity', 'required' => false],
            ['name' => 'price', 'type' => 'price', 'required' => false],
        ];
        $rows = [];
        for ($i = 0; $i < 8; $i++) {
            $rows[] = self::row("s$i", ['product' => 'Shopone Deals Gadget' . chr(97 + $i) . 'z', 'model' => 'GA-' . (100 + $i)], 'shop-one.example');
            $rows[] = self::row("t$i", ['product' => 'Gizmo' . chr(97 + $i) . 'y Shoptwo Outlet', 'model' => 'GZ-' . (100 + $i)], 'shop-two.example');
        }
        $rows[] = self::row('p1', ['product' => 'Shopone Deals Acme X200 Blender', 'model' => 'X200-B', 'price' => '49.90'], 'shop-one.example');
        $resolver = EntityResolver::fromRows($rows, $schema, Normalizer::forLocation('MA'), ['model'], false);

        $m = $resolver->match(['product' => 'Acme X200 Blender Shoptwo Outlet', 'model' => 'X200-B', 'price' => '52.00'], $schema);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('p1', $m->rowId);
        $this->assertSame('dedup', $m->via);

        // Another product under the same model number (a typo, a bundle) stays apart.
        $this->assertSame(MatchResult::SEPARATE, $resolver->match(['product' => 'Zenith Kettle Shoptwo Outlet', 'model' => 'X200-B'], $schema)->kind);
    }

    public function test_event_same_name_date_and_city_merges_and_another_date_stays_separate(): void
    {
        $schema = [
            ['name' => 'event', 'type' => 'string', 'role' => 'identity', 'required' => true],
            ['name' => 'date', 'type' => 'date', 'required' => false],
            ['name' => 'city', 'type' => 'string', 'required' => false],
            ['name' => 'venue', 'type' => 'string', 'required' => false],
        ];
        $stored = self::row('e1', ['event' => 'Midnight Jazz Session', 'date' => '2026-05-01', 'city' => 'Rivertown', 'venue' => 'Blue Hall'], 'tickets-a.example');
        $resolver = EntityResolver::fromRows([$stored], $schema, Normalizer::forLocation('MA'));

        // Same name, same date (written another way), same city: one event seen on two sites.
        $m = $resolver->match(['event' => 'Midnight Jazz Session - Live', 'date' => '1 May 2026', 'city' => 'RIVERTOWN', 'venue' => 'Blue Hall'], $schema);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('e1', $m->rowId);

        // Same venue and name, another date: the next edition, not this one.
        $this->assertSame(MatchResult::NEW, $resolver->match(['event' => 'Midnight Jazz Session', 'date' => '2026-06-12', 'city' => 'Rivertown', 'venue' => 'Blue Hall'], $schema)->kind);
        // A date about the record (role meta, e.g. when a site posted it) keeps nothing apart.
        $metaSchema = [$schema[0], ['name' => 'date', 'type' => 'date', 'role' => 'meta'], $schema[2]];
        $meta = EntityResolver::fromRows([$stored], $metaSchema, Normalizer::forLocation('MA'));
        $this->assertSame(MatchResult::MERGE, $meta->match(['event' => 'Midnight Jazz Session', 'date' => '2026-04-20', 'city' => 'Rivertown'], $metaSchema)->kind);
        // Another city on the same date: not the same event either.
        $this->assertSame(MatchResult::NEW, $resolver->match(['event' => 'Midnight Jazz Session', 'date' => '2026-05-01', 'city' => 'Hillcrest'], $schema)->kind);
    }

    public function test_a_bare_year_is_a_coarse_date(): void
    {
        // A year alone is a date at year precision: another year keeps two editions apart, the
        // same year agrees with a full date in it.
        $schema = [
            ['name' => 'title', 'type' => 'string', 'role' => 'identity', 'required' => true],
            ['name' => 'year', 'type' => 'date', 'required' => false],
            ['name' => 'city', 'type' => 'string', 'required' => false],
        ];
        $resolver = EntityResolver::fromRows([self::row('p1', ['title' => 'Annual Harbour Regatta', 'year' => '1999', 'city' => 'Rivertown'], 'events-a.example')], $schema, Normalizer::forLocation('MA'));
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => 'Annual Harbour Regatta', 'year' => '2001', 'city' => 'Rivertown'], $schema)->kind);
        $this->assertSame(MatchResult::MERGE, $resolver->match(['title' => 'Annual Harbour Regatta', 'year' => '1999-06-12', 'city' => 'Rivertown'], $schema)->kind);
        $this->assertSame(MatchResult::MERGE, $resolver->match(['title' => 'Annual Harbour Regatta', 'year' => ' 1999 ', 'city' => 'Rivertown'], $schema)->kind);
    }

    private const PAPER = [
        ['name' => 'title', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'authors', 'type' => 'text', 'required' => false],
        ['name' => 'year', 'type' => 'date', 'required' => false],
    ];

    public function test_with_no_place_a_specific_name_backed_by_another_field_merges(): void
    {
        $stored = self::row('p1', ['title' => 'Adaptive Lattice Sampling for Sparse Tide Gauges', 'authors' => 'Ines Varga, Tomas Oyelaran', 'year' => '2004'], 'papers-a.example');
        $resolver = EntityResolver::fromRows([$stored], self::PAPER, Normalizer::forLocation(null));

        $m = $resolver->match(['title' => 'Adaptive lattice sampling for sparse tide-gauges', 'authors' => 'I. Varga, T. Oyelaran', 'year' => '2004'], self::PAPER);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('name', $m->via);
        // The year written alone backs it too.
        $this->assertSame(MatchResult::MERGE, $resolver->match(['title' => 'Adaptive Lattice Sampling for Sparse Tide Gauges', 'year' => '2004'], self::PAPER)->kind);

        // Nothing else to go on, another year, other authors, a number or a word more on both sides: apart.
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => 'Adaptive Lattice Sampling for Sparse Tide Gauges'], self::PAPER)->kind);
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => 'Adaptive Lattice Sampling for Sparse Tide Gauges', 'authors' => 'Ines Varga', 'year' => '2006'], self::PAPER)->kind);
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => 'Adaptive Lattice Sampling for Sparse Tide Gauges', 'authors' => 'Paulo Mendes', 'year' => '2004'], self::PAPER)->kind);
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => 'Adaptive Lattice Sampling for Sparse Tide Gauges 2', 'year' => '2004'], self::PAPER)->kind);
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => 'Adaptive Lattice Sampling for Sparse Tide Gauges Revisited Edition', 'year' => '2004'], self::PAPER)->kind, 'a longer name is another work');
    }

    public function test_a_short_or_recurring_name_alone_never_merges(): void
    {
        // Two specific words are not enough; a title three rows carry is a recurring column.
        $short = EntityResolver::fromRows([self::row('p1', ['title' => 'Tide Gauges', 'year' => '2004'], 'papers-a.example')], self::PAPER, Normalizer::forLocation(null));
        $this->assertSame(MatchResult::NEW, $short->match(['title' => 'Tide Gauges', 'year' => '2004'], self::PAPER)->kind);

        $column = ['title' => 'Letters from the Harbour Desk', 'authors' => 'Ines Varga', 'year' => '2004'];
        $rows = [self::row('c1', $column, 'papers-a.example'), self::row('c2', $column + ['authors' => 'Ines Varga'], 'papers-a.example')];
        $recurring = EntityResolver::fromRows($rows, self::PAPER, Normalizer::forLocation(null));
        $this->assertSame(MatchResult::NEW, $recurring->match($column, self::PAPER)->kind);
    }

    public function test_a_place_field_keeps_a_name_alone_from_merging_in_another_place(): void
    {
        // With a place column the specific name and the attribute backing it are no key (a branch of one name in each place):
        // the name is one entity only as the one row of its name, in no other place (EntityResolver::nameAlone).
        $schema = [...self::PAPER, ['name' => 'city', 'type' => 'string', 'required' => false]];
        $title = 'Adaptive Lattice Sampling for Sparse Tide Gauges';
        $resolver = EntityResolver::fromRows([self::row('p1', ['title' => $title, 'year' => '2004', 'city' => 'Lisbon'], 'papers-a.example')], $schema, Normalizer::forLocation(null));
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => $title, 'year' => '2004', 'city' => 'Porto'], $schema)->kind);
        $m = $resolver->match(['title' => $title, 'year' => '2004'], $schema);
        $this->assertSame([MatchResult::MERGE, EntityResolver::NAME_ALONE], [$m->kind, $m->via], 'the one row of its name, and no other place');
    }

    private const ITEM = [
        ['name' => 'title', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'maker', 'type' => 'string', 'required' => false],
        ['name' => 'price', 'type' => 'price', 'required' => false],
    ];

    public function test_a_specific_code_backed_by_another_field_merges_and_siblings_stay_apart(): void
    {
        $stored = self::row('i1', ['title' => 'Zenith ZK-4410B cordless kettle 1.7 l steel', 'maker' => 'Zenith', 'price' => '49.00'], 'shop-a.example');
        $resolver = EntityResolver::fromRows([$stored], self::ITEM, Normalizer::forLocation(null));

        $m = $resolver->match(['title' => 'Zenith electric kettle with keep-warm zk4410b', 'maker' => 'zenith home', 'price' => '52.90'], self::ITEM);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('code', $m->via);

        // No other field backs it, a variant word on one side, another model: apart.
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => 'Zenith electric kettle zk4410b'], self::ITEM)->kind);
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => 'Refurbished Zenith kettle zk4410b', 'maker' => 'Zenith'], self::ITEM)->kind);
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => 'Zenith ZK-4410W cordless kettle 1.7 l steel', 'maker' => 'Zenith'], self::ITEM)->kind);
        // Numbers that differ on both sides: a sibling size under one code family.
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => 'Zenith zk4410b kettle 2.2 l', 'maker' => 'Zenith'], self::ITEM)->kind);
    }

    public function test_a_code_written_after_a_reference_word_is_another_items_code(): void
    {
        // A toner "for" a printer carries the printer's code: it names the printer, not itself.
        $printer = self::row('i1', ['title' => 'Canon Faxphone L170 laser printer fax', 'maker' => 'Canon'], 'shop-a.example');
        $resolver = EntityResolver::fromRows([$printer], self::ITEM, Normalizer::forLocation(null));
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => 'Canon S35 toner cartridge for Canon D300 series D320 and L170', 'maker' => 'Canon'], self::ITEM)->kind);
        foreach (['Toner compatible avec Canon L170', 'Tóner para Canon L170', 'Toner für Canon L170', 'Toner per Canon L170', 'Toner compatível com Canon L170'] as $title) {
            $this->assertSame(MatchResult::NEW, $resolver->match(['title' => $title, 'maker' => 'Canon'], self::ITEM)->kind, $title);
        }
        // The item's own code, also written after the reference word, still is its own.
        $this->assertSame(['npfh100'], EntityKeys::codes('Sony NP-FH100 battery pack for camcorders npfh100'));
        $this->assertSame(MatchResult::MERGE, $resolver->match(['title' => 'Canon L170 fax machine for small offices', 'maker' => 'Canon'], self::ITEM)->kind);
    }

    public function test_french_address_words_written_two_ways_agree(): void
    {
        $schema = [...self::SCHEMA, ['name' => 'address', 'type' => 'address', 'required' => false]];
        $resolver = EntityResolver::fromRows([self::row('r1', ['name' => 'Fringale', 'phone' => self::PHONE, 'address' => '12 Boulevard Zerktouni, 3ème étage'], 'dir-a.example')],
            $schema, Normalizer::forLocation('MA'));
        $this->assertSame(MatchResult::MERGE, $resolver->match(['name' => 'Fringale', 'phone' => self::PHONE, 'address' => '12 Bd Zerktouni 3e etage'], $schema)->kind);
        $this->assertSame(MatchResult::SEPARATE, $resolver->match(['name' => 'Fringale', 'phone' => self::PHONE, 'address' => '12 Avenue Zerktouni 3e etage'], $schema)->kind);
    }

    public function test_a_code_many_rows_carry_is_no_key(): void
    {
        $rows = [];
        foreach (['Ink cartridge c-7741 black', 'Ink cartridge c-7741 cyan', 'Printer tray c-7741'] as $i => $t) {
            $rows[] = self::row("i$i", ['title' => $t, 'maker' => 'Inkwell'], 'shop-a.example');
        }
        $resolver = EntityResolver::fromRows($rows, self::ITEM, Normalizer::forLocation(null));
        $this->assertSame(MatchResult::NEW, $resolver->match(['title' => 'Inkwell c7741 refill pack', 'maker' => 'Inkwell'], self::ITEM)->kind);
    }

    public function test_a_line_one_site_gives_two_outlets_merges_only_nested_names(): void
    {
        // "Cafe", "Restaurant" and "Dining Room" are words of the dataset (many rows carry them).
        $rows = [];
        foreach (['Cafe', 'Restaurant', 'Dining Room'] as $j => $kind) {
            for ($i = 0; $i < 5; $i++) {
                $rows[] = self::row("f$j$i", ['name' => "$kind Person" . chr(97 + $i) . chr(100 + $j)], 'dir-c.example');
            }
        }
        // One hotel guide lists two of the hotel's outlets on its switchboard.
        $rows[] = self::row('h1', ['name' => 'Restaurant Seaview Palace', 'phone' => self::PHONE], 'hotels.example');
        $rows[] = self::row('h2', ['name' => 'Cafe Seaview Palace', 'phone' => self::PHONE], 'hotels.example');
        $resolver = self::resolver($rows);

        $this->assertSame(MatchResult::SEPARATE, $resolver->match(['name' => 'Seaview Palace Dining Room', 'phone' => self::PHONE], self::SCHEMA)->kind);
        $m = $resolver->match(['name' => 'Seaview Palace Cafe', 'phone' => self::PHONE], self::SCHEMA);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('h2', $m->rowId);
    }

    public function test_address_words_written_two_ways_agree(): void
    {
        $schema = [...self::SCHEMA, ['name' => 'address', 'type' => 'address', 'required' => false]];
        $resolver = EntityResolver::fromRows([self::row('r1', ['name' => 'Fringale', 'phone' => self::PHONE, 'address' => '570 4th St.'], 'dir-a.example')],
            $schema, Normalizer::forLocation('MA'));
        // A one-word name on a shared phone needs the places to agree: "Fourth Street" is "4th St.".
        $this->assertSame(MatchResult::MERGE, $resolver->match(['name' => 'Fringale', 'phone' => self::PHONE, 'address' => '570 Fourth Street'], $schema)->kind);
        $this->assertSame(MatchResult::SEPARATE, $resolver->match(['name' => 'Fringale', 'phone' => self::PHONE, 'address' => '570 Fifth Street'], $schema)->kind);
    }

    public function test_a_default_duplicate_key_on_the_phone_is_no_second_signal(): void
    {
        // The synthesized duplicate key is the phone field: it is the phone key again, not a
        // second agreeing key for a thin name, and it can't escape the generic-key rule.
        $resolver = EntityResolver::fromRows([self::row('r1', ['name' => 'Dr Benali', 'phone' => self::PHONE], 'dir-a.example')],
            self::SCHEMA, Normalizer::forLocation('MA'), ['phone'], false);
        $m = $resolver->match(['name' => 'Karim Benali', 'phone' => self::PHONE]);
        $this->assertSame(MatchResult::SEPARATE, $m->kind);
        $this->assertSame([], EntityResolver::dedupSpecFor(['name', 'phone'], false, self::SCHEMA));
        $this->assertSame(['phone'], EntityResolver::dedupSpecFor(['phone'], true, self::SCHEMA), 'the user\'s own key is kept');
    }

    private const SHOP_SCHEMA = [
        ['name' => 'product_name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'retailer', 'type' => 'string', 'role' => 'identity', 'required' => false],
        ['name' => 'price', 'type' => 'price', 'role' => 'value', 'required' => false],
        ['name' => 'sku', 'type' => 'string', 'role' => 'identity', 'required' => false],
        ['name' => 'url', 'type' => 'url', 'role' => 'meta', 'required' => false],
    ];

    public function test_a_default_key_on_a_shops_name_is_no_key_model_8_and_8_ii_stay_apart(): void
    {
        // The synthesized key [product_name, retailer, price]: the retailer is shared by every
        // product of that shop, so it keys nothing; the price is no key either.
        $stored = self::row('b1', ['product_name' => 'Bravo 8 | Panel | 4K Smart TV', 'retailer' => 'Shop One', 'price' => '9990', 'sku' => 'K-55XR80'], 'shop-one.example');
        $resolver = EntityResolver::fromRows([$stored], self::SHOP_SCHEMA, Normalizer::forLocation('MA'), ['product_name', 'retailer', 'price'], false);
        $m = $resolver->match(['product_name' => 'Bravo 8 II | Panel | 4K Smart TV', 'retailer' => 'Shop One', 'price' => '9990', 'sku' => 'K-55XR80M2']);
        $this->assertSame(MatchResult::NEW, $m->kind);
        $this->assertSame(['retailer'], EntityResolver::dedupSpecFor(['product_name', 'retailer', 'price'], false, self::SHOP_SCHEMA));

        // A code-like value of an identity field (a sku) is a key: an identifier, so another identity column (the retailer) does not overrule it.
        $bySku = EntityResolver::fromRows([$stored], self::SHOP_SCHEMA, Normalizer::forLocation('MA'), ['sku'], false);
        $this->assertSame(MatchResult::MERGE, $bySku->match(['product_name' => 'Bravo 8 Panel 4K Smart TV', 'retailer' => 'Shop Two', 'sku' => 'K-55XR80'])->kind);
    }

    public function test_a_default_key_value_on_many_identities_turns_generic(): void
    {
        // One placeholder sku printed on many unrelated products is no key.
        $rows = [self::row('g0', ['product_name' => 'Gadget Alpha', 'sku' => 'AB-1234'], 'shop-one.example')];
        foreach (['Kettle Zeta', 'Lamp Omega', 'Chair Delta', 'Desk Sigma'] as $i => $name) {
            $rows[] = self::row("g" . ($i + 1), ['product_name' => $name, 'sku' => 'AB-1234'], 'shop-one.example');
        }
        $resolver = EntityResolver::fromRows($rows, self::SHOP_SCHEMA, Normalizer::forLocation('MA'), ['sku'], false);
        $this->assertSame(['dedup'], array_column($resolver->genericKeys(), 'key'));
        $this->assertSame(MatchResult::NEW, $resolver->match(['product_name' => 'Gadget Alpha Pro', 'sku' => 'AB-1234'])->kind);
        // The user's own key never turns generic.
        $user = EntityResolver::fromRows($rows, self::SHOP_SCHEMA, Normalizer::forLocation('MA'), ['sku'], true);
        $this->assertSame(MatchResult::MERGE, $user->match(['product_name' => 'Gadget Alpha Pro', 'sku' => 'AB-1234'])->kind);
    }

    public function test_default_key_candidates_keep_identity_and_sku_like_fields_only(): void
    {
        $jobs = [
            ['name' => 'job_title', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'company_name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'job_url', 'type' => 'url', 'role' => 'meta'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ];
        // A job's own url stays a key; an own website or a phone is a strong key already.
        $this->assertSame(['job_url', 'company_name+job_title'],
            EntityResolver::dedupSpecFor(['job_url', 'company_name+job_title', 'website', 'job_title+phone'], false, $jobs));
        $events = [
            ['name' => 'conference_name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'start_date', 'type' => 'date', 'role' => 'value'],
            ['name' => 'location', 'type' => 'string', 'role' => 'value'],
            ['name' => 'ticket_price', 'type' => 'price', 'role' => 'value'],
        ];
        $this->assertSame([], EntityResolver::dedupSpecFor(['conference_name', 'start_date', 'location', 'ticket_price'], false, $events));
    }

    public function test_dates_agree_at_the_coarser_precision(): void
    {
        $schema = [
            ['name' => 'event', 'type' => 'string', 'role' => 'identity', 'required' => true],
            ['name' => 'date', 'type' => 'date', 'required' => false],
            ['name' => 'city', 'type' => 'string', 'required' => false],
        ];
        $resolver = EntityResolver::fromRows([self::row('e1', ['event' => 'Midnight Jazz Session', 'date' => 'April 8, 2027', 'city' => 'Rivertown'], 'tickets-a.example')],
            $schema, Normalizer::forLocation('MA'));
        // A month-only date agrees with a day in that month.
        $this->assertSame(MatchResult::MERGE, $resolver->match(['event' => 'Midnight Jazz Session', 'date' => 'April 2027', 'city' => 'Rivertown'], $schema)->kind);
        $this->assertSame(MatchResult::MERGE, $resolver->match(['event' => 'Midnight Jazz Session', 'date' => '2027-04', 'city' => 'Rivertown'], $schema)->kind);
        // Another month, or another day, does not.
        $this->assertSame(MatchResult::NEW, $resolver->match(['event' => 'Midnight Jazz Session', 'date' => 'May 2027', 'city' => 'Rivertown'], $schema)->kind);
        $this->assertSame(MatchResult::NEW, $resolver->match(['event' => 'Midnight Jazz Session', 'date' => '2027-04-09', 'city' => 'Rivertown'], $schema)->kind);
    }

    public function test_a_department_or_category_in_url_paths_is_no_place(): void
    {
        // Jobs: two boards file postings under department slugs; another company's posting with
        // a contained title in the same department is not that posting.
        $jobs = [['name' => 'job_title', 'type' => 'string', 'role' => 'identity'], ['name' => 'company', 'type' => 'string', 'role' => 'value']];
        $rows = [];
        $i = 0;
        foreach (['board-a.example' => 'jobs', 'board-b.example' => 'careers'] as $host => $prefix) {
            foreach (['engineering', 'sales', 'marketing', 'design', 'finance'] as $dept) {
                for ($j = 0; $j < 3; $j++) {
                    $i++;
                    $rows[] = self::seenOn(self::row("j$i", ['job_title' => "Role$i Kind" . chr(97 + $j), 'company' => "Co$i"], $host), "https://$host/$prefix/$dept?page=$j");
                }
            }
        }
        $rows[] = self::seenOn(self::row('target', ['job_title' => 'Senior Platform Engineer', 'company' => 'Acme'], 'board-a.example'), 'https://board-a.example/jobs/engineering?page=9');
        $index = EntityIndex::fromRows($rows, $jobs, null);
        $seen = [['url' => 'https://board-b.example/careers/engineering?page=9']];
        $this->assertSame([], $index->localityFor(['job_title' => 'Platform Engineer'], $seen));
        $this->assertSame(MatchResult::NEW, $index->match(['job_title' => 'Platform Engineer', 'company' => 'Globex'], $seen)->kind);

        // Products: two shops' category slugs; a phone and the same model with a suffix is not it.
        $shop = [['name' => 'product_name', 'type' => 'string', 'role' => 'identity'], ['name' => 'price', 'type' => 'price', 'role' => 'value']];
        $rows = [];
        $i = 0;
        foreach (['shop-a.example' => 'c', 'shop-b.example' => 'category'] as $host => $prefix) {
            foreach (['smartphones', 'laptops', 'tablets', 'televisions'] as $cat) {
                for ($j = 0; $j < 3; $j++) {
                    $i++;
                    $rows[] = self::seenOn(self::row("p$i", ['product_name' => "Item$i Model" . chr(97 + $j)], $host), "https://$host/$prefix/$cat/p$i");
                }
            }
        }
        $rows[] = self::seenOn(self::row('target', ['product_name' => 'Galaxy S24 Ultra', 'price' => '12000'], 'shop-a.example'), 'https://shop-a.example/c/smartphones/p999');
        $index = EntityIndex::fromRows($rows, $shop, null);
        $seen = [['url' => 'https://shop-b.example/category/smartphones/p1000']];
        $this->assertSame([], $index->localityFor(['product_name' => 'Galaxy S24'], $seen));
        $this->assertSame(MatchResult::NEW, $index->match(['product_name' => 'Galaxy S24', 'price' => '9000'], $seen)->kind);
    }

    public function test_a_name_of_only_common_words_is_compared_whole(): void
    {
        // "Atelier Studio" has no core once the dataset's common words are set aside; it is still
        // a name, and not "Maison Riviera", whatever relay email and phone a listing site prints.
        $rows = [...self::filler(), self::row('r1', ['name' => 'Atelier Studio', 'phone' => self::PHONE, 'email' => 'desk@relay.example'], 'relay.example')];
        $m = self::resolver($rows)->match(['name' => 'Maison Riviera', 'phone' => self::PHONE, 'email' => 'desk@relay.example']);
        $this->assertSame(MatchResult::SEPARATE, $m->kind);
    }

    public function test_the_search_country_is_no_place(): void
    {
        $rows = self::townRows();
        $rows[] = self::row('m9', ['name' => 'Maison Placeq', 'phone' => '0522 52 00 01'], 'maps.example')
            ->with(['source' => ['host' => 'maps.example', 'url' => 'https://maps.example/?cid=5', 'address' => '2 Road, Rivertown, Morocco']]);
        $rows[] = self::seenOn(self::row('x9', ['name' => 'Maison Otherq', 'phone' => '0522 52 00 02'], 'dir-b.example'), 'https://dir-b.example/find/rivertown/morocco');
        $ev = LocalityEvidence::fromRows($rows, self::SCHEMA, 'MA');
        $this->assertSame([[], ['rivertown']], $ev->split(['name' => 'Someone'], [['url' => 'https://dir-b.example/find/rivertown/morocco']]));
    }
}
