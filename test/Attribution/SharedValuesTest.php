<?php
namespace Test\Attribution;

use App\Lib\Harvester\Attribution\{Attribution, SharedValues};
use App\Lib\Harvester\Domain\DatasetRow;
use PHPUnit\Framework\TestCase;

/**
 * A value one host gave to three entities or more is theirs only where each one's own block
 * shows it: then it stays, flagged shared; else it is no longer theirs. Fixtures are made up,
 * modelled on real ones (a care network's directory that links a group's site from some cards,
 * a travel directory whose toll-free number its profile pages carry).
 */
final class SharedValuesTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
    ];
    private const TYPES = ['name' => 'string', 'phone' => 'phone', 'website' => 'url'];

    private static function row(string $id, string $name, array $fields, string $listing, array $extra = []): DatasetRow
    {
        $fs = ['name' => [['value' => $name, 'host' => 'www.reseau.example', 'url' => $listing, 'at' => 'x']]];
        foreach ($fields as $f => [$v, $url, $via]) {
            $fs[$f][] = ['value' => $v, 'host' => (string) parse_url($url, PHP_URL_HOST), 'url' => $url, 'at' => 'x'] + ($via !== null ? ['via' => $via] : []);
        }
        foreach ($extra as $f => $entries) { foreach ($entries as $e) { $fs[$f][] = $e; } }
        return new DatasetRow($id, 'ds', 1, ['name' => $name] + array_map(static fn(array $x) => $x[0], $fields),
            ['source' => 'extract', 'host' => 'www.reseau.example', 'url' => $listing], [], 50, 'pending', null, $id,
            fieldSources: $fs, sources: [['host' => 'www.reseau.example', 'url' => $listing, 'at' => 'x']]);
    }

    private static function card(string $name, string $phone, bool $groupLink): string
    {
        return '<div class="card"><h3>' . $name . '</h3><p>Dentiste</p><a href="tel:' . $phone . '">' . $phone . '</a>'
            . ($groupLink ? '<a href="https://www.groupe-sante.example/">Découvrir</a>' : '') . '</div>';
    }

    public function test_a_group_site_each_card_shows_stays_flagged_shared_and_one_no_card_shows_goes(): void
    {
        $p1 = 'https://www.reseau.example/annuaire?page=1';
        $p2 = 'https://www.reseau.example/annuaire?page=2';
        $pages = [
            $p1 => '<html><body>' . self::card('Paul DURAND', '0472448801', true) . self::card('Marie LEROY', '0472448802', true) . '</body></html>',
            $p2 => '<html><body>' . self::card('Jean MARTIN', '0472448803', true) . self::card('Anne PETIT', '0472448804', false) . '</body></html>',
        ];
        $site = 'https://www.groupe-sante.example';
        $rows = [
            self::row('r1', 'Paul DURAND', ['website' => [$site, $p1, null]], $p1),
            self::row('r2', 'Marie LEROY', ['website' => [$site, $p1, null]], $p1),
            self::row('r3', 'Jean MARTIN', ['website' => [$site, $p2, null]], $p2),
            self::row('r4', 'Anne PETIT', ['website' => [$site, $p2, null]], $p2),
        ];
        $sweep = new SharedValues(self::SCHEMA, static fn(string $u): array => isset($pages[$u]) ? [$pages[$u]] : []);
        $changes = $sweep->changes($rows);

        $by = [];
        foreach ($changes as $c) { $by[$c['row']] = [$c['action'], $c['reason']]; }
        $this->assertSame(['r1' => ['shared', Attribution::SHARED], 'r2' => ['shared', Attribution::SHARED], 'r3' => ['shared', Attribution::SHARED],
            'r4' => ['drop', Attribution::OUTSIDE_BLOCK]], $by);

        $r1 = SharedValues::apply($rows[0], $changes, self::TYPES);
        $this->assertSame($site, $r1->fields['website'], 'its own card shows it: kept');
        $this->assertSame([Attribution::SHARED], $r1->fieldSources['website'][0]['flags']);
        $r4 = SharedValues::apply($rows[3], $changes, self::TYPES);
        $this->assertArrayNotHasKey('website', $r4->fields, 'no card of hers shows it: not hers');
        $this->assertArrayNotHasKey('website', $r4->fieldSources);
        $this->assertSame([['field' => 'website', 'value' => $site, 'host' => 'reseau.example', 'reason' => Attribution::OUTSIDE_BLOCK]], $r4->notes['attribution']);
        $this->assertNull(SharedValues::apply($r1, $sweep->changes([$r1, SharedValues::apply($rows[1], $changes, self::TYPES), SharedValues::apply($rows[2], $changes, self::TYPES), $r4]), self::TYPES),
            'swept twice: nothing more to change');
    }

    public function test_a_number_three_profiles_show_only_in_the_sites_footer_goes_and_another_sources_value_takes_its_place(): void
    {
        $list = 'https://www.tripmed.example/search';
        $profile = static fn(string $n): string => "https://www.tripmed.example/profile/$n";
        // The profiles show the number only in the site's footer.
        $page = '<html><body><main><h1>%s</h1><p>Implants and crowns.</p></main><footer><a href="tel:+18005550199">Call toll free</a></footer></body></html>';
        $copies = static fn(string $u): array => str_contains($u, '/profile/') ? [sprintf($page, 'Clinic ' . basename($u))] : [];
        $toll = '+18005550199';
        $rows = [];
        foreach (['a', 'b', 'c'] as $n) {
            $rows[] = self::row("r$n", "Clinic $n", ['phone' => [$toll, $profile($n), 'fill']], $list);
        }
        // r_a was also seen elsewhere with its own number.
        $rows[0] = self::row('ra', 'Clinic a', ['phone' => [$toll, $profile('a'), 'fill']], $list,
            ['phone' => [['value' => '+212537700112', 'host' => 'other.example', 'url' => 'https://other.example/a', 'at' => 'y']]]);
        $changes = (new SharedValues(self::SCHEMA, $copies))->changes($rows);

        $this->assertSame([Attribution::SITE_CONTACT], array_values(array_unique(array_column($changes, 'reason'))));
        $this->assertCount(3, $changes);
        $ra = SharedValues::apply($rows[0], $changes, self::TYPES);
        $this->assertSame('+212537700112', $ra->fields['phone'], 'the other source\'s number takes its place');
        $this->assertArrayNotHasKey('phone', SharedValues::apply($rows[1], $changes, self::TYPES)->fields);
    }

    public function test_a_number_three_profiles_carry_but_do_not_show_is_only_flagged_and_a_kept_row_never_loses_one(): void
    {
        $list = 'https://www.tripmed.example/search';
        $profile = static fn(string $n): string => "https://www.tripmed.example/profile/$n";
        $foot = '<html><body><main><h1>%s</h1></main><footer><a href="tel:+18005550199">Call</a></footer></body></html>';
        $none = '<html><body><main><h1>%s</h1><p>Implants.</p></main></body></html>';
        $rows = [];
        foreach (['a', 'b', 'c'] as $n) { $rows[] = self::row("r$n", "Clinic $n", ['phone' => ['+18005550199', $profile($n), 'fill']], $list); }

        $unseen = (new SharedValues(self::SCHEMA, static fn(string $u): array => [sprintf($none, 'Clinic ' . basename($u))]))->changes($rows);
        $this->assertSame(['shared'], array_values(array_unique(array_column($unseen, 'action'))), 'the page cannot tell: flagged, never removed');

        $rows[0] = $rows[0]->with(['reviewState' => 'kept']);
        $changes = (new SharedValues(self::SCHEMA, static fn(string $u): array => [sprintf($foot, 'Clinic ' . basename($u))]))->changes($rows);
        $by = array_column($changes, 'action', 'row');
        $this->assertSame(['ra' => 'shared', 'rb' => 'drop', 'rc' => 'drop'], $by, 'the user kept ra: flagged only');
    }

    public function test_a_shared_value_on_a_listing_where_fewer_than_two_names_stand_is_only_flagged(): void
    {
        // Names written in another script on the page than in the rows: no block can be told.
        $p1 = 'https://www.reseau.example/annuaire?page=1';
        $page = '<html><body>' . self::card('بول دوران', '0472448801', true) . self::card('ماري لوروا', '0472448802', true) . self::card('جان مارتان', '0472448803', true) . '</body></html>';
        $site = 'https://www.groupe-sante.example';
        $rows = [self::row('r1', 'Paul DURAND', ['website' => [$site, $p1, null]], $p1), self::row('r2', 'Marie LEROY', ['website' => [$site, $p1, null]], $p1),
            self::row('r3', 'Jean MARTIN', ['website' => [$site, $p1, null]], $p1)];
        $changes = (new SharedValues(self::SCHEMA, static fn(string $u): array => [$page]))->changes($rows);
        $this->assertSame(['shared'], array_values(array_unique(array_column($changes, 'action'))));
    }

    public function test_a_source_url_every_row_shares_is_never_read(): void
    {
        $schema = [...self::SCHEMA, ['name' => 'source_url', 'type' => 'url', 'role' => 'meta']];
        $p1 = 'https://www.reseau.example/annuaire?page=1';
        $rows = [];
        foreach (['Paul DURAND', 'Marie LEROY', 'Jean MARTIN'] as $k => $n) {
            $r = self::row("r$k", $n, [], $p1);
            $rows[] = $r->with(['fields' => $r->fields + ['source_url' => $p1], 'fieldSources' => $r->fieldSources + ['source_url' => [['value' => $p1, 'host' => 'www.reseau.example', 'url' => $p1, 'at' => 'x']]]]);
        }
        $this->assertSame([], (new SharedValues($schema, static fn(string $u): array => ['<html><body><nav><a href="' . $p1 . '">x</a></nav></body></html>']))->changes($rows));
    }

    public function test_rows_of_one_entity_the_matcher_has_not_merged_count_once(): void
    {
        // One practitioner as three rows: twice under one name, once under her name in another
        // script whose profile has the same record number. Her number is no shared one.
        $list = 'https://www.annuaire.example/fes';
        $mk = static function (string $id, string $name, string $detail) use ($list): DatasetRow {
            return new DatasetRow($id, 'ds', 1, ['name' => $name, 'phone' => '+212535932493'],
                ['source' => 'extract', 'host' => 'www.annuaire.example', 'url' => $list, 'detail_url' => $detail], [], 50, 'pending', null, $id,
                fieldSources: ['phone' => [['value' => '+212535932493', 'host' => 'www.annuaire.example', 'url' => $list, 'at' => 'x']]],
                sources: [['host' => 'www.annuaire.example', 'url' => $list, 'at' => 'x', 'detail_url' => $detail]]);
        };
        $rows = [$mk('r1', 'Nadia Benali', 'https://www.annuaire.example/ar/nadia-benali-45702'),
            $mk('r2', 'Nadia Benali', 'https://www.annuaire.example/ar/nadia-benali-45702'),
            $mk('r3', 'نادية بنعلي', 'https://www.annuaire.example/fr/dr-nadia-benali-45702')];
        $page = static fn(string $u): array => ['<html><body><h1>x</h1></body></html>'];
        $this->assertSame([], (new SharedValues(self::SCHEMA, $page))->changes($rows));
    }

    public function test_a_sighting_whose_page_has_no_saved_copy_is_left_as_it_is_and_two_entities_share_nothing(): void
    {
        $list = 'https://www.tripmed.example/search';
        $rows = [];
        foreach (['a', 'b', 'c'] as $n) {
            $rows[] = self::row("r$n", "Clinic $n", ['phone' => ['+18005550199', "https://www.tripmed.example/profile/$n", 'fill']], $list);
        }
        $this->assertSame([], (new SharedValues(self::SCHEMA, static fn(string $u): array => []))->changes($rows));
        $page = static fn(string $u): array => ['<html><body><h1>x</h1></body></html>'];
        $this->assertSame([], (new SharedValues(self::SCHEMA, $page))->changes(array_slice($rows, 0, 2)), 'two entities: no shared value');
    }
}
