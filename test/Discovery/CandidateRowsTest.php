<?php
namespace App\Test\Discovery;

use App\Lib\Harvester\Discovery\CandidateRows;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Frontier\Cursor;
use PHPUnit\Framework\TestCase;

final class CandidateRowsTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void
    {
        $this->clearSwitches();   // the switches as committed whatever the suite's environment says,
        $this->parked([], ['evidence_gate']);   // and the evidence gate (on as committed) off: each test turns it on
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    public function test_entries_become_rows_once_per_source_with_their_detail_link_in_provenance(): void
    {
        $rows = new CandidateRows(static function (): void {});
        $rows->useSchema([new Field('title', 'string', true, 'high', null, [], 'identity'), new Field('phone', 'phone')]);
        $c = new Cursor(Cursor::LISTING, 'https://d.test/list', 'd.test');

        [$datas, $hash] = $rows->entries([
            ['title' => 'Alpha', 'telephone' => '1', '_detail_url' => 'https://d.test/a'],
            ['title' => 'Beta', 'detail_url' => 'mailto:x'],
        ]);
        [$again] = $rows->entries([['title' => 'beta'], ['title' => 'ALPHA', 'telephone' => '2']]);
        $this->assertSame($hash, $rows->entries([['title' => 'beta'], ['title' => 'ALPHA']])[1], 'the identity set ignores case and order');
        $this->assertSame('1', $datas[0][0]['phone'], 'an alias lands on the schema field');

        [$page, $new] = $rows->pageRows($datas, $c, 'https://d.test/list', 'q', 1, 'recipe');
        $this->assertSame(2, $new);
        $this->assertSame(['source' => 'extract', 'url' => 'https://d.test/list', 'query' => 'q', 'page' => 1, 'via' => 'recipe', 'detail_url' => 'https://d.test/a'],
            $page[0]['provenance']);
        $this->assertArrayNotHasKey('detail_url', $page[1]['provenance'], 'only a web link is a detail link');
        $this->assertSame(['title' => 'Beta'], $page[1]['data']);

        [$page2, $new2] = $rows->pageRows($datas, $c, 'https://d.test/list?page=2', 'q', 2, null);
        $this->assertSame([[], 0], [$page2, $new2], 'the same entries served again are left out');
        [, $new3] = $rows->pageRows($again, $c, 'https://d.test/list?page=2', 'q', 2, null);
        $this->assertSame(1, $new3, 'a namesake with other values is another entry');
    }

    public function test_a_search_results_own_site_name_is_not_the_entitys_value(): void
    {
        $rows = new CandidateRows(static function (): void {});
        $rows->useSchema([new Field('job_title', 'string', true, 'high', null, [], 'identity'), new Field('company', 'string', true, 'high', null, [], 'identity'),
            new Field('location', 'string')]);
        $job = static fn(string $title, string $company, string $via, string $link): array => ['title' => $title, 'company' => $company, 'location' => 'Anywhere',
            'link' => $link, 'via' => $via, 'apply_links' => [['title' => $via, 'link' => $link]], 'jobs' => true];

        $out = $rows->serpRows('jobs', [
            $job('Software Engineer 5, Android', 'remote quest jobs', 'Remote Quest Jobs', 'https://board.test/job/1'),
            $job('Senior AI Engineer', 'Home Goods Co', 'Home Goods Co Careers', 'https://careers.homegoods.test/job/2'),
            $job('Backend Developer', 'Lantern Labs', 'Job Board One', 'https://board-one.test/job/3'),
        ], 'remote software jobs');

        $this->assertArrayNotHasKey('company', array_filter($out[0]['data']), 'the job board the result was listed through is no employer: left empty, wanted');
        $this->assertSame(['Remote Quest Jobs'], $out[0]['provenance']['listed_via']);
        $this->assertSame('Software Engineer 5, Android', $out[0]['data']['job_title']);
        $this->assertSame('Home Goods Co', $out[1]['data']['company'], 'an employer\'s own careers site names it in a longer name: kept');
        $this->assertSame('Lantern Labs', $out[2]['data']['company']);
        $this->assertArrayNotHasKey('__listed_via', $out[2]['data']);
        $this->assertArrayNotHasKey('record', $out[0]['provenance'], 'the evidence gate off: no record kept');
    }

    public function test_with_the_evidence_gate_a_search_results_record_rides_with_its_row_as_the_text_its_values_are_checked_on(): void
    {
        \App\Test\Support\PrivateData::need('test/fixtures/evidence/maps-alchemist.json');
        $this->parked(['evidence_gate']);
        try {
            $rows = new CandidateRows(static function (): void {});
            $rows->useSchema([new Field('name', 'string', true, 'high', null, [], 'identity'), new Field('address', 'string'), new Field('website', 'url')]);
            $place = (array) json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/evidence/maps-alchemist.json'), true);
            $out = $rows->serpRows('maps', [['title' => $place['title'], 'address' => $place['address'], 'website' => $place['website'], 'description' => $place['description'],
                'cid' => $place['cid'], 'place_id' => $place['place_id'], 'position' => 1, 'place_url' => 'https://maps.google.com/?cid=' . $place['cid'], 'maps' => true]], 'q');
            $this->assertSame('maps', $out[0]['provenance']['record']);
            $this->assertSame("title: Alchemist\naddress: Refshalevej 173C, 1432 København, Denmark\nwebsite: https://alchemist.dk/\ndescription: " . $place['description'],
                $out[0]['provenance']['record_text'], 'its content, never its ids, rank or place link');
            $this->assertArrayNotHasKey('__record_text', $out[0]['data']);
        } finally {
            $this->parked([], ['evidence_gate']);
        }
    }
}
