<?php
namespace Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{EntityIndex, MatchResult};
use PHPUnit\Framework\TestCase;

/**
 * The tool evaluation's Lyon accountants (2026-11-16): a firm read on maps and read again on its own
 * site, the same phone, address and website, stayed two rows. A row read from a page counted that
 * page's host as a listing, and a listing host is no entity's website key: the firm's own site lost
 * its key, and one shared phone with two longer names was too little. A row read from a page of its
 * own website is no listing of that host. Fixtures are made up.
 */
final class OwnSiteReadTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'nom', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'téléphone', 'type' => 'phone'],
        ['name' => 'adresse', 'type' => 'string'],
        ['name' => 'site_web', 'type' => 'url'],
    ];

    private static function row(string $id, array $fields, string $source, string $url): DatasetRow
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $seen = ['host' => $host, 'url' => $url, 'at' => '2026-11-16T15:00:00Z'];
        $fs = array_map(static fn($v) => [['value' => $v] + $seen], $fields);
        return new DatasetRow($id, 'd1', 1, $fields, ['source' => $source, 'host' => $host, 'url' => $url], [], 60, 'pending', null, 'raw:' . $id, $fs, [$seen]);
    }

    public function test_a_firm_read_on_its_own_site_keeps_its_website_key_and_merges_with_its_maps_row(): void
    {
        $maps = self::row('m', ['nom' => 'Numbra - Expert-comptable à Lyon', 'téléphone' => '+33 4 72 10 20 30', 'adresse' => '1 Rue de la Paix, 69002 Lyon',
            'site_web' => 'https://numbra.example/cabinet-lyon'], 'maps', 'https://maps.google.com/?cid=1');
        $own = self::row('o', ['nom' => "Numbra - Cabinet d'expertise comptable à Lyon", 'téléphone' => '+33 4 72 10 20 30', 'adresse' => '1 Rue de la Paix, 69002 Lyon',
            'site_web' => 'https://numbra.example/cabinet-lyon'], 'extract', 'https://www.numbra.example/cabinet-lyon');
        // A directory page listing another firm stays a listing host.
        $dir = self::row('d', ['nom' => 'Cabinet Autre', 'téléphone' => '+33 4 78 40 50 60', 'site_web' => 'https://autre.example'], 'extract', 'https://annuaire.example/lyon');
        // Other firms of the search: the kind's words ("cabinet", "expert-comptable", "Lyon") are generic for the dataset.
        $others = [];
        foreach (['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot'] as $i => $n) {
            $others[] = self::row("x$i", ['nom' => "Cabinet $n - Expert-comptable à Lyon", 'téléphone' => '+33 4 72 11 22 3' . $i, 'site_web' => 'https://' . strtolower($n) . '.example'],
                'maps', "https://maps.google.com/?cid=x$i");
        }
        $hosts = EntityIndex::listingHostsOf([$maps, $own, $dir], self::SCHEMA);
        $this->assertNotContains('numbra.example', $hosts, 'its own page is no listing');
        $this->assertContains('annuaire.example', $hosts);
        $this->assertContains('numbra.example', EntityIndex::listingHostsOf([$maps, $own, $dir]), 'as before when the columns are not given');

        $all = [$maps, $own, $dir, ...$others];
        $index = EntityIndex::emptyFor($all, self::SCHEMA, 'Lyon, France', [], false, ['share' => 0.05, 'min_rows' => 3]);
        foreach ([$maps, $dir, ...$others] as $r) { $index->addRow($r); }
        $m = $index->match($own->fields, [$own->source], $own->fieldSources);
        $this->assertSame(MatchResult::MERGE, $m->kind, 'the same phone and the same own website: one firm');
        $this->assertSame('m', $m->rowId);
        $this->assertTrue(EntityIndex::readOnOwnSite($own->fields, 'www.numbra.example', self::SCHEMA));
        $this->assertFalse(EntityIndex::readOnOwnSite($dir->fields, 'annuaire.example', self::SCHEMA));
    }
}
