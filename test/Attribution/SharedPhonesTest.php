<?php
namespace Test\Attribution;

use App\Lib\Harvester\Attribution\{PageLayout, SharedPhones, SiteContacts};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Validators\PhoneValidator;
use App\Test\Support\ArrayFillStore;
use PHPUnit\Framework\TestCase;

/**
 * The pass's end cleans the stored rows' phones (SharedPhones::sweep): a phone one search gives to
 * shared_phone_min_entities distinct entities or more (app/Config/attribution.json) is no entity's own, a listing's or a
 * publisher's number given to each entry: it leaves those rows and is the giving host's own contact; a phone that is no
 * valid number leaves its row. Distinct: names that share no word (the dataset's common words aside), no website's
 * domain, no street address. A chain's branches keep their central number, a clinic and its dentists theirs. A kept row
 * is never changed. Made-up fixtures, the live check's shape.
 */
final class SharedPhonesTest extends TestCase
{
    private const LISTING = 'https://www.agency-listing.example/web-agencies/france';

    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
        ['name' => 'address', 'type' => 'string', 'role' => 'contact'],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'validator' => 'phone:FR'],
    ];

    private const SHARED = '+33153055611';

    private static function row(string $id, string $name, string $phone, string $website = '', string $url = '', string $state = 'pending', array $more = []): DatasetRow
    {
        $url = $url !== '' ? $url : 'https://www.agency-listing.example/agency/' . $id;
        $listing = ['host' => 'www.agency-listing.example', 'url' => self::LISTING];
        $fields = ['name' => $name] + ($website !== '' ? ['website' => $website] : []) + ($phone !== '' ? ['phone' => $phone] : []) + $more;
        $sources = ['name' => [['value' => $name, 'host' => $listing['host'], 'url' => self::LISTING, 'at' => 'x']]];
        if ($phone !== '') { $sources['phone'] = [['value' => $phone, 'host' => (string) parse_url($url, PHP_URL_HOST), 'url' => $url, 'at' => 'x']]; }
        return new DatasetRow($id, 'ds', 1, $fields, $listing, [], 50, $state, null, $id, $sources, [$listing + ['at' => 'x']]);
    }

    /** @param list<DatasetRow> $rows @return array<string, DatasetRow> the rows after one pass end */
    private static function swept(array $rows, ?SiteContacts $contacts = null, mixed $location = 'France'): array
    {
        $store = new ArrayFillStore(self::SCHEMA, $rows);
        SharedPhones::sweep($store, $location, $contacts);
        return $store->rows;
    }

    /** @param list<DatasetRow> $rows @return list<string> the rows a pass end takes a phone out of, as shared */
    /** @param list<DatasetRow> $rows @param list<string> $terms the search's words for what a row is @return list<string> */
    private static function dropped(array $rows, mixed $location = 'France', array $terms = [], array $schema = self::SCHEMA): array
    {
        return array_values(array_unique(array_column((new SharedPhones($schema, $location, null, [], $terms))->changes($rows), 'row')));
    }

    public function test_the_threshold_is_a_config_value_of_three(): void
    {
        $this->assertSame(3, PageLayout::vocabulary()['shared_phone_min_entities']);
    }

    public function test_a_phone_three_distinct_agencies_share_on_one_listing_leaves_all_three_and_is_the_hosts(): void
    {
        $rows = [
            self::row('a', 'Hello Pomelo', self::SHARED, 'https://hello-pomelo.example/'),
            self::row('b', 'NetDevices', self::SHARED, 'http://www.netdevices.example'),
            self::row('c', 'Creatiwity', self::SHARED, 'https://creatiwity.example'),
            self::row('d', 'Studio Nord', '+33187200019', 'https://studio-nord.example'),
        ];
        $k = new HostKnowledge();
        $after = self::swept($rows, new SiteContacts($k));
        foreach (['a', 'b', 'c'] as $id) {
            $this->assertArrayNotHasKey('phone', $after[$id]->fields, "$id: the listing's number is no agency's own");
            $this->assertArrayNotHasKey('phone', $after[$id]->fieldSources, "$id: nor its sighting");
            $this->assertSame([['field' => 'phone', 'value' => self::SHARED, 'host' => 'agency-listing.example', 'reason' => SharedPhones::REASON]],
                $after[$id]->notes['attribution'] ?? null, "$id: the row's notes say what was taken out and why");
        }
        $this->assertSame('+33187200019', $after['d']->fields['phone'], 'a number of its own stays');
        $this->assertTrue((new SiteContacts($k))->isSiteContact('agency-listing.example', 'phone', '+33 1 53 05 56 11'), 'later searches skip it on that host');
    }

    public function test_one_entrys_own_block_does_not_undo_the_searchs_verdict_on_the_host(): void
    {
        $k = new HostKnowledge();
        self::swept([self::row('a', 'Hello Pomelo', self::SHARED), self::row('b', 'NetDevices', self::SHARED), self::row('c', 'Creatiwity', self::SHARED)], new SiteContacts($k));
        $later = new SiteContacts($k);
        $later->forget('agency-listing.example', 'phone', self::SHARED);
        $this->assertTrue($later->isSiteContact('agency-listing.example', 'phone', self::SHARED), 'this pass still reads it as the host\'s');
        $this->assertTrue((new SiteContacts($k))->isSiteContact('agency-listing.example', 'phone', self::SHARED), 'later searches too');
        $this->assertNotSame([], $k->siteContacts('agency-listing.example'), 'it ages out with the others, never by one block');
    }

    public function test_a_chains_branches_sharing_their_brand_word_keep_their_central_number(): void
    {
        $rows = [
            self::row('a', 'Linkeo Lyon', '+33974566969', 'http://www.linkeo-lyon.example'),
            self::row('b', 'Linkeo Paris', '+33974566969', 'https://www.linkeo-paris.example'),
            self::row('c', 'Linkeo Marseille', '+33974566969', 'https://linkeo.example'),
        ];
        $this->assertSame([], self::dropped($rows), 'three branches of one name: one identity');
    }

    public function test_the_datasets_common_words_tell_no_identity_apart_but_a_brand_word_still_does(): void
    {
        $others = [];
        foreach (range(1, 12) as $i) { $others[] = self::row("o$i", 'Agence ' . ['Nord', 'Sud', 'Est', 'Ouest', 'Rive', 'Mont', 'Lac', 'Port', 'Pont', 'Val', 'Bois', 'Cap'][$i - 1], sprintf('+3315305%04d', 6000 + $i)); }
        $agencies = [self::row('a', 'Agence Talos', self::SHARED), self::row('b', 'Agence Web Lyon', self::SHARED), self::row('c', 'Agence Digitale', self::SHARED)];
        $this->assertSame(['a', 'b', 'c'], self::dropped([...$others, ...$agencies]), '"agence" is the dataset\'s word: three agencies');
        $this->assertSame(['a', 'b', 'c'], self::dropped($agencies, 'France', ['agences', 'web agency']),
            'the search\'s own word for what a row is tells no agency apart, even when the holders are most of the rows carrying it');
        $this->assertSame([], self::dropped($agencies), 'without other rows or the search\'s words, the word is theirs: one name');
        $cabinets = [];
        foreach (['Alami', 'Bennani', 'Tazi', 'Idrissi', 'Chraibi', 'Fassi', 'Berrada', 'Kettani'] as $i => $n) { $cabinets[] = self::row("k$i", "Cabinet Conseil $n", self::SHARED); }
        $this->assertCount(8, self::dropped([...$cabinets, self::row('x', 'Studio Nord', '+33187200019')], 'France', ['cabinet conseil']), 'a directory\'s number on 8 rows of the search\'s kind');
        $chain = [self::row('a', 'Linkeo Lyon', self::SHARED), self::row('b', 'Linkeo Paris', self::SHARED), self::row('c', 'Linkeo Marseille', self::SHARED)];
        $this->assertSame([], self::dropped([...$others, ...$chain], 'France', ['agences']), 'a brand word the other rows do not carry joins the branches');
    }

    public function test_a_name_of_only_common_words_joins_no_one_into_a_single_entity(): void
    {
        $others = [];
        foreach (range(1, 12) as $i) { $others[] = self::row("o$i", 'Cabinet Conseil ' . ['Nord', 'Sud', 'Est', 'Ouest', 'Rive', 'Mont', 'Lac', 'Port', 'Pont', 'Val', 'Bois', 'Cap'][$i - 1], sprintf('+3315305%04d', 6000 + $i)); }
        $holders = [self::row('h', 'Cabinet Conseil', self::SHARED), self::row('a', 'Cabinet Conseil Alami', self::SHARED),
            self::row('b', 'Cabinet Conseil Bennani', self::SHARED), self::row('c', 'Cabinet Conseil Tazi', self::SHARED)];
        $this->assertSame(['h', 'a', 'b', 'c'], self::dropped([...$others, ...$holders]), 'three pairwise different names: the number is none of theirs');
    }

    public function test_rows_at_one_street_address_are_one_location(): void
    {
        $addr = '12 Boulevard Haussmann, 75009 Paris';
        $this->assertSame([], self::dropped([self::row('a', 'Dr Karim Alami', self::SHARED, '', '', 'pending', ['address' => $addr]),
            self::row('b', 'Dr Sara Bennani', self::SHARED, '', '', 'pending', ['address' => '12 bd Haussmann 75009 Paris']),
            self::row('c', 'Dr Youssef Tazi', self::SHARED, '', '', 'pending', ['address' => $addr])]), 'three dentists at one address');
        $this->assertSame([], self::dropped([self::row('a', 'Clinique Dentaire Opera', self::SHARED, '', '', 'pending', ['address' => $addr]),
            self::row('b', 'Dr Karim Alami', self::SHARED, '', '', 'pending', ['address' => $addr]),
            self::row('c', 'Dr Sara Bennani', self::SHARED, '', '', 'pending', ['address' => $addr])]), 'a clinic and its dentists');
        $this->assertSame(['a', 'b', 'c'], self::dropped([self::row('a', 'Hello Pomelo', self::SHARED, '', '', 'pending', ['address' => 'Paris']),
            self::row('b', 'NetDevices', self::SHARED, '', '', 'pending', ['address' => 'Paris']),
            self::row('c', 'Creatiwity', self::SHARED, '', '', 'pending', ['address' => 'Paris'])]), 'a town alone is no address');
        foreach (['75008 Paris, France', 'Lyon 69002 France', 'France, Lyon 69002'] as $town) {
            $this->assertSame(['a', 'b', 'c'], self::dropped([self::row('a', 'Hello Pomelo', self::SHARED, '', '', 'pending', ['address' => $town]),
                self::row('b', 'NetDevices', self::SHARED, '', '', 'pending', ['address' => $town]),
                self::row('c', 'Creatiwity', self::SHARED, '', '', 'pending', ['address' => $town])]), "a postcode and a town are no address: $town");
        }
        $ma = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'address', 'type' => 'string', 'role' => 'location'],
            ['name' => 'city', 'type' => 'string', 'role' => 'location'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'validator' => 'phone:MA']];
        $mk = static fn(string $id, string $name): DatasetRow => self::row($id, $name, '0522 25 40 20', '', '', 'pending', ['address' => 'Casablanca 20000, Maroc', 'city' => 'Casablanca']);
        $this->assertSame(['a', 'b', 'c'], self::dropped([$mk('a', 'Dr Karim Alami'), $mk('b', 'Dr Sara Bennani'), $mk('c', 'Dr Youssef Tazi')], 'Morocco', [], $ma),
            'the row\'s own town, postcode and country are no street');
        $this->assertSame([], self::dropped([self::row('a', 'Dr Karim Alami', self::SHARED, '', '', 'pending', ['address' => '12 rue de la Paix, 75002 Paris']),
            self::row('b', 'Dr Sara Bennani', self::SHARED, '', '', 'pending', ['address' => '12 Rue de la Paix 75002 Paris']),
            self::row('c', 'Dr Youssef Tazi', self::SHARED, '', '', 'pending', ['address' => '12, rue de la Paix, Paris 75002'])]), 'one street address however written');
    }

    /** A practice and its practitioners, each linked to the practice by other evidence, holding the practice's number from a directory. */
    private static function atlas(string $tazi = 'Dr Youssef Tazi'): array
    {
        return [
            self::row('p', 'Clinique Atlas', self::SHARED, 'https://www.atlas-dentaire.example', '', 'pending', ['address' => '12 Bd Haussmann, 75009 Paris']),
            self::row('a', 'Dr Karim Alami', self::SHARED, '', '', 'pending', ['address' => '12 Bd Haussmann, 75009 Paris']),
            self::row('b', 'Dr Sara Bennani', self::SHARED, 'https://atlas-dentaire.example/equipe'),
            self::row('c', $tazi, self::SHARED),
        ];
    }

    public function test_a_practice_linked_to_each_practitioner_by_other_evidence_keeps_its_number(): void
    {
        $this->assertSame([], self::dropped(self::atlas()), 'the practice, one practitioner at its address, one on its website, one more: two groups of names');
        $this->assertSame([], self::dropped(self::atlas('Dr Youssef Tazi - Clinique Atlas')), 'the third named with the practice');
        $after = self::swept(self::atlas());
        foreach (['p', 'a', 'b', 'c'] as $id) {
            $this->assertSame(self::SHARED, $after[$id]->fields['phone'] ?? null, "$id keeps the practice's number");
            $this->assertArrayNotHasKey('attribution', $after[$id]->notes, "$id: no verdict is remembered from a case that keeps the number");
        }
        $joins = self::row('x', 'Dr Nadia Chraibi', self::SHARED, '', '', 'pending', ['address' => '12 boulevard Haussmann 75009 Paris']);
        $later = self::swept([...array_values($after), $joins]);
        foreach (['p', 'a', 'b', 'c', 'x'] as $id) {
            $this->assertSame(self::SHARED, $later[$id]->fields['phone'] ?? null, "$id: nothing was remembered, a later pass counts again (one more practitioner at the address)");
        }
    }

    public function test_a_street_address_in_a_place_column_of_any_name_is_one_location(): void
    {
        foreach ([['location', 'address', null], ['location', 'string', 'location'], ['lieu', 'string', 'location'], ['direccion', 'string', 'location']] as [$col, $type, $role]) {
            $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => $col, 'type' => $type] + ($role !== null ? ['role' => $role] : []),
                ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'validator' => 'phone:FR']];
            $rows = [];
            foreach (['a' => ['Clinique Dentaire Opera', '12 rue de la Paix, 75002 Paris'], 'b' => ['Dr Karim Alami', '12 Rue de la Paix 75002 Paris'], 'c' => ['Dr Sara Bennani', '12, rue de la Paix, Paris 75002']] as $id => [$name, $addr]) {
                $rows[] = self::row($id, $name, self::SHARED, '', '', 'pending', [$col => $addr]);
            }
            $this->assertSame([], self::dropped($rows, 'France', [], $schema), "a practice and its people at one address, in a column named $col ($type)");
        }
    }

    public function test_another_identity_column_that_names_one_entity_however_written_joins_its_rows(): void
    {
        $jobs = [['name' => 'job_title', 'type' => 'string', 'role' => 'identity'], ['name' => 'company', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'validator' => 'phone:FR']];
        $docs = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'clinic', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'validator' => 'phone:FR']];
        $mk = static function (array $schema, string $id, array $f): DatasetRow {
            $url = 'https://www.jobs.example/p/' . $id;
            return new DatasetRow($id, 'ds', 1, $f + ['phone' => self::SHARED], ['host' => 'www.jobs.example', 'url' => 'https://www.jobs.example/list'], [], 50, 'pending', null, $id,
                ['phone' => [['value' => self::SHARED, 'host' => 'www.jobs.example', 'url' => $url, 'at' => 'x']]], [['host' => 'www.jobs.example', 'url' => 'https://www.jobs.example/list', 'at' => 'x']]);
        };
        $this->assertSame([], self::dropped([$mk($jobs, 'a', ['job_title' => 'Développeur Java', 'company' => 'Capgemini']),
            $mk($jobs, 'b', ['job_title' => 'Data Engineer', 'company' => 'Capgemini France']),
            $mk($jobs, 'c', ['job_title' => 'Chef de projet', 'company' => 'Capgemini Technology Services'])], 'France', [], $jobs), "one company's postings keep its number");
        $this->assertSame([], self::dropped([$mk($docs, 'a', ['name' => 'Dr Karim Alami', 'clinic' => 'Clinique Atlas']),
            $mk($docs, 'b', ['name' => 'Dr Sara Bennani', 'clinic' => 'Clinique Atlas SARL']),
            $mk($docs, 'c', ['name' => 'Dr Youssef Tazi', 'clinic' => 'Clinique Dentaire Atlas'])], 'France', [], $docs), "one clinic's dentists keep its number");
        $this->assertSame(['a', 'b', 'c'], self::dropped([$mk($jobs, 'a', ['job_title' => 'Développeur Java', 'company' => 'N/A']),
            $mk($jobs, 'b', ['job_title' => 'Data Engineer', 'company' => 'N/A']),
            $mk($jobs, 'c', ['job_title' => 'Chef de projet', 'company' => 'N/A'])], 'France', [], $jobs), 'a placeholder names nothing: it joins no one');
    }

    public function test_three_pairwise_different_names_are_found_whatever_the_rows_order(): void
    {
        $chain = [self::row('a', 'Atlas Smile', self::SHARED), self::row('b', 'Smile Ocean', self::SHARED), self::row('c', 'Ocean Dent', self::SHARED),
            self::row('d', 'Dent Nova', self::SHARED), self::row('e', 'Nova Pearl', self::SHARED)];
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], self::dropped($chain), 'names that each share a word with the next: their far ends differ (Atlas Smile, Ocean Dent, Nova Pearl)');
        $this->assertCount(5, self::dropped([$chain[1], $chain[3], $chain[0], $chain[2], $chain[4]]), 'in another order too');
        $this->assertSame([], self::dropped(array_slice($chain, 0, 4)), 'four such names hold no three pairwise different ones');
    }

    public function test_kept_and_cut_rows_count_a_kept_row_is_never_changed(): void
    {
        $rows = [
            self::row('a', 'Hello Pomelo', self::SHARED, '', '', 'kept'),
            self::row('b', 'NetDevices', self::SHARED, '', '', 'cut'),
            self::row('c', 'Creatiwity', self::SHARED),
        ];
        $after = self::swept($rows);
        $this->assertSame(self::SHARED, $after['a']->fields['phone'], 'the row the person kept stays as it is');
        $this->assertArrayNotHasKey('phone', $after['b']->fields, 'a cut row counts, and is cleaned');
        $this->assertArrayNotHasKey('phone', $after['c']->fields);
    }

    public function test_a_row_kept_or_changed_while_the_pass_ends_is_left_as_it_is(): void
    {
        foreach (['kept' => static fn(DatasetRow $r): DatasetRow => $r->with(['reviewState' => 'kept']), 'changed' => static fn(DatasetRow $r): DatasetRow => $r->with(['rev' => $r->rev + 1])] as $what => $meanwhile) {
            $inner = new ArrayFillStore(self::SCHEMA, [self::row('a', 'Hello Pomelo', self::SHARED), self::row('b', 'NetDevices', self::SHARED), self::row('c', 'Creatiwity', self::SHARED)]);
            $store = new class($inner, $meanwhile) implements \App\Lib\Harvester\Entity\FillStore {
                public function __construct(public ArrayFillStore $inner, private $meanwhile) {}
                public function schema(): array { return $this->inner->schema(); }
                public function objective(): string { return ''; }
                public function constraints(): array { return []; }
                public function rows(): array { return $this->inner->rows(); }
                public function allRows(): array { return $this->inner->allRows(); }
                public function normalizer(): \App\Lib\Harvester\Entity\Normalizer { return $this->inner->normalizer(); }
                public function attemptKey(): string { return 'k'; }
                public function update(string $rowId, callable $change): ?DatasetRow
                {
                    if ($rowId === 'a') { $this->inner->rows['a'] = ($this->meanwhile)($this->inner->rows['a']); }   // the person, under the row's lock first
                    return $this->inner->update($rowId, $change);
                }
            };
            SharedPhones::sweep($store, 'France');
            $this->assertSame(self::SHARED, $inner->rows['a']->fields['phone'] ?? null, "a row $what meanwhile is left for the next pass");
            $this->assertArrayNotHasKey('phone', $inner->rows['b']->fields);
        }
    }

    public function test_the_entitys_own_site_does_not_count(): void
    {
        $rows = [
            self::row('a', 'Hello Pomelo', self::SHARED, 'https://hello-pomelo.example/', 'https://hello-pomelo.example/contact'),
            self::row('b', 'NetDevices', self::SHARED),
            self::row('c', 'Creatiwity', self::SHARED),
        ];
        $this->assertSame([], self::dropped($rows), "a number the entity's own site shows is its own: two listing sightings are under the threshold");
    }

    public function test_the_same_phone_written_two_ways_is_one_phone(): void
    {
        $rows = [self::row('a', 'Hello Pomelo', '+33 1 53 05 56 11'), self::row('b', 'NetDevices', '01 53 05 56 11'), self::row('c', 'Creatiwity', self::SHARED)];
        $this->assertSame(['a', 'b', 'c'], self::dropped($rows), 'compared in E.164 form');
    }

    public function test_the_search_remembers_its_verdict_for_rows_that_arrive_later(): void
    {
        $first = self::swept([self::row('a', 'Hello Pomelo', self::SHARED), self::row('b', 'NetDevices', self::SHARED), self::row('c', 'Creatiwity', self::SHARED)]);
        $this->assertArrayNotHasKey('phone', $first['a']->fields);
        $second = self::swept([...array_values($first), self::row('d', 'Studio Nord', self::SHARED), self::row('e', 'Agence Talos', self::SHARED)]);
        $this->assertArrayNotHasKey('phone', $second['d']->fields, 'a later row does not get the number back');
        $this->assertArrayNotHasKey('phone', $second['e']->fields);
    }

    public function test_a_stored_phone_that_is_no_valid_number_leaves_its_row_for_a_valid_sighting(): void
    {
        $rows = [
            self::row('a', 'Studio Nord', '+3130318'),
            self::row('b', 'Petite Fabrique', '273 455 0003', 'https://petite-fabrique.example'),
            self::row('c', 'Agence Pointe', '0690 82 59 23', 'https://agence-pointe.gp'),
            self::row('d', 'Agence Rhone', '04 78 94 58 29'),
            self::row('e', 'Hello Pomelo', '+3130317', '', '', 'kept'),
        ];
        $pilot = self::row('f', 'Pilotin', '+3130316');
        $rows[] = $pilot->with(['fieldSources' => ['phone' => [...$pilot->fieldSources['phone'], ['value' => '+33 4 82 53 74 30', 'host' => 'pilotin.example', 'url' => 'https://pilotin.example/contact', 'at' => 'x']]]]);
        $after = self::swept($rows);
        $this->assertArrayNotHasKey('phone', $after['a']->fields, 'too short for its code');
        $this->assertArrayNotHasKey('phone', $after['a']->fieldSources, 'nor its sighting');
        $this->assertSame([['field' => 'phone', 'value' => '+3130318', 'why' => PhoneValidator::INVALID, 'url' => 'https://www.agency-listing.example/agency/a']], $after['a']->notes['not_a_phone'] ?? null);
        $this->assertArrayNotHasKey('phone', $after['b']->fields, 'a fragment of a registration number');
        $this->assertSame('0690 82 59 23', $after['c']->fields['phone'], 'a Guadeloupe number: France dials it nationally');
        $this->assertSame('04 78 94 58 29', $after['d']->fields['phone'], 'valid in the search country');
        $this->assertSame('+3130317', $after['e']->fields['phone'], 'a kept row is never changed');
        $this->assertSame('+33 4 82 53 74 30', $after['f']->fields['phone'], 'the valid sighting stays the value');
    }
}
