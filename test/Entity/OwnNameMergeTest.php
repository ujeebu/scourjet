<?php
namespace Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\EntityIndex;
use App\Lib\Harvester\Entity\EntityKeys;
use App\Lib\Harvester\Entity\EntityResolver;
use App\Lib\Harvester\Entity\MatchResult;
use App\Lib\Harvester\Entity\Normalizer;
use PHPUnit\Framework\TestCase;

/**
 * An organisation's or a brand's name read from many list articles, none of which gives its
 * website (EntityResolver::ownNameMerge): in a search with no place and no price, the very same
 * name is one entity when the dataset shows the site whose domain is that name and nothing tells
 * the rows apart. Fixtures are made up.
 */
final class OwnNameMergeTest extends TestCase
{
    /** A provider search: a name, yes/no and text columns, the link to the provider's own page. */
    private const SCHEMA = [
        ['name' => 'provider_name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'reseller_program', 'type' => 'boolean', 'role' => 'value', 'required' => false],
        ['name' => 'plan_types', 'type' => 'string', 'role' => 'value', 'required' => false],
        ['name' => 'provider_url', 'type' => 'url', 'role' => 'meta', 'required' => false],
    ];

    private static function row(string $id, array $fields, string $url, ?string $detail = null): DatasetRow
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $seen = ['host' => $host, 'url' => $url, 'at' => '2026-11-17T09:00:00Z'] + ($detail !== null ? ['detail_url' => $detail] : []);
        $sources = [];
        foreach ($fields as $f => $v) {
            if ($v !== '') { $sources[$f] = [['value' => $v, 'host' => $host, 'url' => $url, 'at' => $seen['at']]]; }
        }
        return new DatasetRow($id, 'd1', 1, $fields, ['source' => 'extract', 'host' => $host, 'url' => $url] + ($detail !== null ? ['detail_url' => $detail] : []), [], 60, 'pending', null,
            'raw:' . $id, $sources, [$seen]);
    }

    /** Find duplicates over $rows, as a pass starts: [kept row ids => merged row ids]. @param list<DatasetRow> $rows */
    private static function rematch(array $rows, array $schema = self::SCHEMA): array
    {
        $index = EntityIndex::emptyFor($rows, $schema, null);
        $kept = [];
        foreach ($rows as $r) {
            $m = $index->match($r->fields, $r->sources, $r->fieldSources);
            if ($m->kind === MatchResult::MERGE) {
                $kept[(string) $m->rowId][] = $r->id;
                continue;
            }
            $index->addRow($r);
            $kept[$r->id] = [];
        }
        return $kept;
    }

    public function test_one_name_from_many_list_articles_is_one_row_when_its_own_site_is_shown(): void
    {
        $rows = [
            // One article links the provider's own site from its card; the others name it only.
            self::row('a1', ['provider_name' => 'Quillnet', 'plan_types' => 'Residential, ISP'], 'https://reviews-a.test/best-proxies', 'https://quillnet.io/'),
            self::row('b1', ['provider_name' => 'Quillnet', 'plan_types' => 'Datacenter'], 'https://reviews-b.test/top-10'),
            self::row('c1', ['provider_name' => 'QuillNet', 'reseller_program' => 'Yes'], 'https://blog-c.test/resellers'),
            // Spelt with a hyphen on one article and with a space on another.
            self::row('a2', ['provider_name' => 'Proxy-Vendor', 'provider_url' => 'https://proxy-vendor.com/pricing/'], 'https://reviews-a.test/best-proxies'),
            self::row('b2', ['provider_name' => 'Proxy Vendor'], 'https://reviews-b.test/top-10'),
        ];
        $kept = self::rematch($rows);
        $this->assertSame(['a1' => ['b1', 'c1'], 'a2' => ['b2']], $kept);
        $index = EntityIndex::fromRows([$rows[0]], self::SCHEMA, null);
        $this->assertSame(EntityResolver::OWN_NAME, $index->match($rows[1]->fields, $rows[1]->sources, $rows[1]->fieldSources)->via);
    }

    public function test_a_row_read_on_its_own_site_or_a_name_written_as_an_address_shows_the_site(): void
    {
        // The provider's own blog lists it among others.
        $kept = self::rematch([
            self::row('r1', ['provider_name' => 'Gridwire'], 'https://gridwire.net/blog/alternatives'),
            self::row('r2', ['provider_name' => 'Gridwire', 'plan_types' => 'Mobile'], 'https://reviews-b.test/top-10'),
            self::row('r3', ['provider_name' => 'Hopper.space'], 'https://reviews-a.test/best-proxies'),
            self::row('r4', ['provider_name' => 'hopper.Space'], 'https://reviews-b.test/top-10'),
        ]);
        $this->assertSame(['r1' => ['r2'], 'r3' => ['r4']], $kept);
    }

    public function test_without_its_own_site_a_name_alone_still_merges_nothing(): void
    {
        // A recurring title or a common phrase: no site is named after it. (Rows whose every value
        // is the same are the exact path's, EntityIndex: each row here gives another value.)
        $kept = self::rematch([
            self::row('r1', ['provider_name' => 'Fast Proxies', 'plan_types' => 'Residential'], 'https://reviews-a.test/best-proxies'),
            self::row('r2', ['provider_name' => 'Fast Proxies', 'plan_types' => 'Mobile'], 'https://reviews-b.test/top-10'),
            // A site that only carries a word of the name.
            self::row('r3', ['provider_name' => 'Quillnet', 'plan_types' => 'Residential'], 'https://reviews-a.test/best-proxies', 'https://quillnet-deals.example/'),
            self::row('r4', ['provider_name' => 'Quillnet', 'plan_types' => 'Mobile'], 'https://reviews-b.test/top-10'),
        ]);
        $this->assertSame(['r1' => [], 'r2' => [], 'r3' => [], 'r4' => []], $kept);
    }

    public function test_evidence_that_tells_the_rows_apart_keeps_them_apart(): void
    {
        // Two own sites of different domains: two entities of one name.
        $kept = self::rematch([
            self::row('r1', ['provider_name' => 'Quillnet', 'plan_types' => 'Residential'], 'https://reviews-a.test/best-proxies', 'https://quillnet.io/'),
            self::row('r2', ['provider_name' => 'Quillnet', 'plan_types' => 'Mobile'], 'https://reviews-b.test/top-10', 'https://quillnet.de/'),
            // A third with no site is either one's: it joins neither.
            self::row('r3', ['provider_name' => 'Quillnet', 'plan_types' => 'ISP'], 'https://blog-c.test/resellers'),
        ]);
        $this->assertSame(['r1' => [], 'r2' => [], 'r3' => []], $kept);
        // A yes against a no; a directory's two profiles of the name.
        $kept = self::rematch([
            self::row('r1', ['provider_name' => 'Gridwire', 'reseller_program' => 'yes'], 'https://gridwire.net/blog/alternatives'),
            self::row('r2', ['provider_name' => 'Gridwire', 'reseller_program' => 'no'], 'https://reviews-b.test/top-10'),
        ]);
        $this->assertSame(['r1' => [], 'r2' => []], $kept);
        $kept = self::rematch([
            self::row('r1', ['provider_name' => 'Gridwire', 'plan_types' => 'Residential'], 'https://dir-a.test/list', 'https://dir-a.test/vendor/gridwire-1'),
            self::row('r2', ['provider_name' => 'Gridwire', 'plan_types' => 'Mobile'], 'https://dir-a.test/list?page=2', 'https://dir-a.test/vendor/gridwire-2'),
            self::row('r3', ['provider_name' => 'Gridwire', 'plan_types' => 'ISP'], 'https://gridwire.net/'),
        ]);
        // The two profiles stay two rows; the row read on its own site is either one's.
        $this->assertSame(['r1' => [], 'r2' => [], 'r3' => []], $kept);
    }

    public function test_a_sentence_in_a_yes_no_column_says_neither(): void
    {
        $kept = self::rematch([
            self::row('r1', ['provider_name' => 'Gridwire', 'reseller_program' => 'Programa de revendedores'], 'https://gridwire.net/blog/alternatives'),
            self::row('r2', ['provider_name' => 'Gridwire', 'reseller_program' => 'Reseller API for partners'], 'https://reviews-b.test/top-10'),
            self::row('r3', ['provider_name' => 'Gridwire', 'reseller_program' => 'Yes'], 'https://blog-c.test/resellers'),
        ]);
        $this->assertSame(['r1' => ['r2', 'r3']], $kept);
        $keys = static fn(string $v): EntityKeys => EntityKeys::of(['provider_name' => 'Gridwire', 'reseller_program' => $v], self::SCHEMA, new Normalizer());
        $this->assertSame([], $keys('Programa de revendedores')->others);
        $this->assertSame(['reseller_program' => ['yes']], $keys('Oui')->others);
        $this->assertTrue($keys('true')->othersDiffer($keys('Nein')));
    }

    public function test_a_search_with_a_place_or_a_price_or_of_names_and_contacts_keeps_its_own_rules(): void
    {
        $rows = static fn(string $field, string $a, string $b): array => [
            self::row('r1', ['provider_name' => 'Brewlane', $field => $a], 'https://brewlane.example/locations'),
            self::row('r2', ['provider_name' => 'Brewlane', $field => $b], 'https://dir-b.test/cafes'),
        ];
        // A branch is one place of a name many places carry; an offer is one of a seller's many. (A name alone whose row is the one
        // of its name, in no other place, is that row: EntityResolver::nameAlone, NameAloneTest.)
        $placed = [...self::SCHEMA, ['name' => 'city', 'type' => 'string', 'role' => 'location', 'required' => false]];
        $this->assertSame(['r1' => [], 'r2' => []], self::rematch($rows('city', 'Leeds', 'York'), $placed));
        $priced = [...self::SCHEMA, ['name' => 'price', 'type' => 'price', 'role' => 'value', 'required' => false]];
        $this->assertSame(['r1' => [], 'r2' => []], self::rematch($rows('price', '£3.20', '£2.90'), $priced));
        // A name and contacts only (a directory of people): its own name rule (two words, distinct).
        $bare = [['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true], ['name' => 'website', 'type' => 'url', 'role' => 'meta', 'required' => false]];
        $this->assertSame(['r1' => [], 'r2' => []], self::rematch([
            self::row('r1', ['name' => 'Halvani', 'website' => 'https://halvani.example/'], 'https://halvani.example/about'),
            self::row('r2', ['name' => 'Halvani'], 'https://dir-b.test/list'),
        ], $bare));
        // A titled name is a person's: two people may both be written so.
        $this->assertSame(['r1' => [], 'r2' => []], self::rematch([
            self::row('r1', ['provider_name' => 'Dr Halvani', 'plan_types' => 'Residential'], 'https://drhalvani.example/'),
            self::row('r2', ['provider_name' => 'Dr. Halvani', 'plan_types' => 'Mobile'], 'https://dir-b.test/list'),
        ]));
    }

    public function test_the_joined_name_and_the_registrable_domain(): void
    {
        $k = static fn(string $name): EntityKeys => EntityKeys::of(['provider_name' => $name], self::SCHEMA, new Normalizer());
        $this->assertSame($k('Proxy-Vendor')->joinedName(), $k('Proxy Vendor')->joinedName());
        $this->assertSame($k('QuillNet')->joinedName(), $k('Quillnet')->joinedName());
        $this->assertNotSame($k('Quill Net Pro')->joinedName(), $k('Quillnet')->joinedName());
        $this->assertSame(['quillnet.io'], $k('Quillnet')->ownDomainsAmong(['get.quillnet.io', 'reviews-a.test', 'quillnet-deals.example']));
        $this->assertSame('quillnet.co.uk', EntityKeys::registrableDomain('www.quillnet.co.uk'));
        $this->assertSame('hopper.space', $k('Hopper.space')->nameHost);
        $this->assertSame('', $k('Hopper space')->nameHost);
    }
}
