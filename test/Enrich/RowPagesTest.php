<?php
namespace App\Test\Enrich;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\RowPages;
use PHPUnit\Framework\TestCase;

/** The pages a stored row points at. Fixtures are made up. */
final class RowPagesTest extends TestCase
{
    public function test_the_link_to_the_entrys_own_page_is_its_first_detail_page_on_any_host(): void
    {
        // A channel named on a roundup, with its own channel page: that page is read for its count.
        $schema = [
            ['name' => 'channel_name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'subscribers', 'type' => 'number'],
            ['name' => 'channel_link', 'type' => 'url'],
        ];
        $seen = ['host' => 'roundup.example', 'url' => 'https://roundup.example/best', 'detail_url' => 'https://roundup.example/best#c1'];
        $row = new DatasetRow('r1', 'd1', 1, ['channel_name' => 'Alpha', 'channel_link' => 'https://videos.example/@alpha'], $seen, [], 50,
            'pending', null, 'raw:r1', [], [$seen], null, 0, []);

        $this->assertSame(['https://videos.example/@alpha', 'https://roundup.example/best#c1'], RowPages::detailLinks($row, $schema));

        // A website is the entity's own site, read as such by the gap fill: never a detail page.
        $site = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'website', 'type' => 'url']];
        $row = new DatasetRow('r2', 'd1', 1, ['name' => 'Beta', 'website' => 'https://beta.example/'], $seen, [], 50, 'pending', null, 'raw:r2', [], [$seen], null, 0, []);
        $this->assertSame(['https://roundup.example/best#c1'], RowPages::detailLinks($row, $site));
    }
}
