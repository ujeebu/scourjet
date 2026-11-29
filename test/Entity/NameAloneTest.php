<?php
namespace App\Test\Entity;

use App\Lib\Harvester\Entity\{EntityResolver, MatchResult, Normalizer};
use PHPUnit\Framework\TestCase;

/**
 * A sighting that carries nothing but its name (a guide's list giving a restaurant's name and its stars, no address, no website)
 * is the one row of that name (EntityResolver::nameAlone), in a search of places: made-up rows of a search of starred restaurants
 * in a country (no city to place a nameless row in), as battery run 4's Copenhagen search kept them twice.
 */
final class NameAloneTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'Name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'Address', 'type' => 'string', 'role' => 'contact'],
        ['name' => 'Michelin stars', 'type' => 'number', 'role' => 'value'],
        ['name' => 'Website', 'type' => 'url', 'role' => 'meta'],
    ];

    /** A resolver of the search, its rows added as [id => fields]; $city: the search's city ([]: a search of a country). */
    private static function resolver(array $rows, array $city = [], array $schema = self::SCHEMA): EntityResolver
    {
        $r = new EntityResolver($schema, new Normalizer(['DK']), [], false, ['kind_words' => ['restaurant', 'restaurants'], 'city' => $city]);
        foreach ($rows as $id => $fields) { $r->add((string) $id, $fields); }
        return $r;
    }

    private function assertMergedInto(string $rowId, MatchResult $m, string $why = ''): void
    {
        $this->assertSame(MatchResult::MERGE, $m->kind, $why);
        $this->assertSame($rowId, $m->rowId, $why);
        $this->assertSame(EntityResolver::NAME_ALONE, $m->via, $why);
    }

    public function test_a_name_alone_is_the_one_row_of_its_name(): void
    {
        $r = self::resolver([
            'formel' => ['Name' => 'Formel B', 'Address' => 'Vesterbrogade 184', 'Michelin stars' => '1', 'Website' => 'https://formelfamily.dk/formelb/'],
            'jordnaer' => ['Name' => 'Jordnær', 'Address' => 'Gentoftegade 29, Gentofte, Denmark', 'Michelin stars' => '3'],
            'kadeau' => ['Name' => 'Kadeau', 'Address' => 'Wildersgade 10B, 1408 København K', 'Michelin stars' => '2', 'Website' => 'https://www.kadeau.dk'],
        ]);
        $this->assertMergedInto('formel', $r->match(['Name' => 'Formel B', 'Michelin stars' => '1']), 'its stars identify nothing');
        $this->assertMergedInto('jordnaer', $r->match(['Name' => 'Restaurant Jordnær']), 'the kind\'s word left out');
        $this->assertMergedInto('kadeau', $r->match(['Name' => 'Kadeau', 'Michelin stars' => '3']), 'a count two sources disagree on is one entity\'s');
        // The city the page names, where the row's address is a street alone: nothing tells them apart.
        $this->assertMergedInto('formel', $r->match(['Name' => 'Formel B', 'Address' => 'København']));
        // The city a page's address names (its url path's): Copenhagen, where the row's street address names no listed city.
        $this->assertMergedInto('jordnaer', $r->match(['Name' => 'Jordnær'], null, [], [], ['copenhagen']));
    }

    public function test_two_sightings_of_a_name_alone_are_one_row_whichever_comes_first(): void
    {
        $r = self::resolver(['aure' => ['Name' => 'Aure', 'Michelin stars' => '1']]);
        $this->assertMergedInto('aure', $r->match(['Name' => 'Aure']));
        // The row with its address comes after the guide's name: it is that row.
        $this->assertMergedInto('aure', $r->match(['Name' => 'Restaurant Aure', 'Address' => 'Krudtløbsvej 8, 1439 København K', 'Website' => 'https://www.restaurantaure.dk']));
    }

    public function test_a_name_alone_with_two_rows_of_its_name_merges_into_neither(): void
    {
        // Two street addresses (one street, two house numbers: two addresses by the address rules).
        $numbers = self::resolver([
            'a' => ['Name' => 'Formel B', 'Address' => 'Vesterbrogade 184'],
            'b' => ['Name' => 'Formel B', 'Address' => 'Vesterbrogade 182, Frederiksberg, Denmark'],
        ]);
        $this->assertSame(MatchResult::NEW, $numbers->match(['Name' => 'Formel B', 'Michelin stars' => '1'])->kind);
        // One address, two websites: the rows are kept apart, and a name alone is either one's.
        $sites = self::resolver([
            'a' => ['Name' => 'Formel B', 'Address' => 'Vesterbrogade 184', 'Website' => 'https://formelfamily.dk'],
            'b' => ['Name' => 'Formel B', 'Address' => 'Vesterbrogade 184, 1800 Frederiksberg, Denmark', 'Website' => 'https://formelbgroup.dk'],
        ]);
        $this->assertSame(MatchResult::NEW, $sites->match(['Name' => 'Formel B'])->kind);
        // Two names alone of a name seen twice with nothing else: either.
        $bare = self::resolver(['a' => ['Name' => 'Paz', 'Address' => 'Tórshavn'], 'b' => ['Name' => 'Paz', 'Address' => 'Aarhus']]);
        $this->assertSame(MatchResult::NEW, $bare->match(['Name' => 'Paz'])->kind);
    }

    public function test_a_brands_branches_anywhere_in_the_dataset_keep_a_name_alone_apart(): void
    {
        $branches = [
            'torvegade' => ['Name' => 'Lagkagehuset', 'Address' => 'Torvegade 45, 1400 København, Denmark'],
            'frederiksberggade' => ['Name' => 'Lagkagehuset', 'Address' => 'Frederiksberggade 21, 1459 København, Denmark'],
        ];
        // A re-match replays the rows in order: the second branch is not indexed yet, but the whole dataset knows it.
        $r = self::resolver(['torvegade' => $branches['torvegade']]);
        $r->seed(self::resolver($branches));
        $this->assertNotSame(MatchResult::MERGE, $r->match(['Name' => 'Lagkagehuset'])->kind);
    }

    public function test_homonyms_with_conflicting_websites_or_places_stay_apart(): void
    {
        $r = self::resolver(['kadeau' => ['Name' => 'Kadeau', 'Address' => 'Wildersgade 10B, 1408 København, Denmark', 'Website' => 'https://www.kadeau.dk']]);
        // Another website: a value that identifies another entity, not a name alone.
        $this->assertNotSame(MatchResult::MERGE, $r->match(['Name' => 'Kadeau', 'Website' => 'https://kadeau-bar.example'])->kind);
        // Another street address: the address rules decide, and two streets are two places.
        $this->assertNotSame(MatchResult::MERGE, $r->match(['Name' => 'Kadeau', 'Address' => 'Baunevej 18, 3720 Aakirkeby, Denmark'])->kind);
        // Another city, listed (Berlin), or one the row's full address does not hold (Aakirkeby).
        $this->assertNotSame(MatchResult::MERGE, $r->match(['Name' => 'Kadeau', 'Address' => 'Berlin'])->kind);
        $this->assertNotSame(MatchResult::MERGE, $r->match(['Name' => 'Kadeau', 'Address' => 'Aakirkeby'])->kind);
        $this->assertNotSame(MatchResult::MERGE, $r->match(['Name' => 'Kadeau'], null, [], [], ['berlin'])->kind, 'a page about Berlin');
        // Both carry a value that identifies an entity (a street address, a website), neither a name alone: their own rules decide.
        $two = self::resolver(['street' => ['Name' => 'Koan', 'Address' => 'Langeliniekaj 5, 2100 København, Denmark']]);
        $this->assertSame(MatchResult::NEW, $two->match(['Name' => 'Koan', 'Website' => 'https://www.koancph.dk/'])->kind);
        // A search of Copenhagen: a row naming no place is in it, not on Bornholm.
        $bornholm = self::resolver(['b' => ['Name' => 'Kadeau', 'Address' => 'Baunevej 18, 3720 Aakirkeby, Denmark']], ['copenhagen']);
        $this->assertSame(MatchResult::NEW, $bornholm->match(['Name' => 'Kadeau'])->kind);
    }

    public function test_a_person_or_a_search_with_no_place_keeps_its_own_rules(): void
    {
        // Two people may share a name: a titled name alone is no sighting of the one row of it.
        $r = self::resolver(['dr' => ['Name' => 'Dr. Karim Benali', 'Address' => 'Rue Ibn Battouta 12, Casablanca']]);
        $this->assertNotSame(MatchResult::MERGE, $r->match(['Name' => 'Dr. Karim Benali'])->kind);
        // No place column: a name alone is matched by the rules of such searches (EntityResolver::sameNameElsewhere and the others).
        $placeless = self::resolver(['q' => ['Name' => 'Quillpad', 'Website' => 'https://getquill.test', 'Michelin stars' => '1']], [],
            [['name' => 'Name', 'type' => 'string', 'role' => 'identity'], ['name' => 'Website', 'type' => 'url'], ['name' => 'Michelin stars', 'type' => 'number']]);
        $this->assertNotSame(EntityResolver::NAME_ALONE, $placeless->match(['Name' => 'Quillpad'])->via);
    }
}
