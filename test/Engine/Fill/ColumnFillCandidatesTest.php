<?php

declare(strict_types=1);

namespace App\Test\Engine\Fill;

use App\Lib\Engine\Fill\{ColumnFillCandidates, ColumnPages};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\{AttemptRecord, TargetedReader};
use App\Test\Support\{ArrayFillStore, FakePageReader};
use PHPUnit\Framework\TestCase;

/** The column fill's pages for a row's empty required columns: its own page known first, else its site's home and the page the column names. */
final class ColumnFillCandidatesTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'Shop', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'Website', 'type' => 'url', 'role' => 'meta'],
        ['name' => 'City', 'type' => 'string', 'role' => 'contact'],
        ['name' => 'Price of 100 g green tea (EUR)', 'type' => 'price', 'role' => 'value'],
    ];
    private const PRICE = 'Price of 100 g green tea (EUR)';

    /** A shop from a Maps place (no page of its own to read there), with its website. */
    private static function mapsRow(string $id, string $name, string $site, array $more = []): DatasetRow
    {
        return new DatasetRow($id, 'ds', 1, ['Shop' => $name, 'Website' => $site] + $more,
            ['source' => 'maps', 'host' => 'maps.google.com', 'url' => 'https://maps.google.com/?cid=' . $id, 'readable' => false], [], 50, 'pending', null, $id);
    }

    /** @param array<string, array{0: list<array<string, mixed>>, 1: string}> $site url => [entries, page text] */
    private static function web(array $site): FakePageReader
    {
        return new FakePageReader(static function (string $url) use ($site): array {
            if (!isset($site[$url])) { throw new \RuntimeException('HTTP 404 not found: ' . $url); }
            return ['text' => $site[$url][1]] + FakePageReader::page($site[$url][0], 'markdown-llm', 'detail');
        });
    }

    /** @param array<string, bool> $closed */
    private static function provider(array $closed = [], int $maxPages = 4): ColumnFillCandidates
    {
        $p = ColumnPages::load();
        $required = ['City' => $p->kindsFor('City', 'string'), self::PRICE => $p->kindsFor(self::PRICE, 'price')];
        return new ColumnFillCandidates($required, $p, [self::PRICE => ['green tea', 'gruner tee']], static fn(string $c): bool => !isset($closed[$c]), $maxPages,
            ['City' => 'string', self::PRICE => 'price']);
    }

    public function test_a_page_its_column_names_is_read_after_the_home_page_and_asked_for_that_column_alone(): void
    {
        $row = self::mapsRow('r1', 'Teehaus Nord', 'https://teehaus.test/', ['City' => 'Kiel']);
        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        $reader = self::web([
            'https://teehaus.test/' => [[['Shop' => 'Teehaus Nord']], "# Teehaus Nord\n[Grüner Tee](https://teehaus.test/c/gruener-tee) [Kontakt](https://teehaus.test/kontakt)"],
            'https://teehaus.test/c/gruener-tee' => [[['Shop' => 'Teehaus Nord', self::PRICE => '4,90 €']], "Teehaus Nord: Sencha, 100 g 4,90 €"],
        ]);
        $provider = self::provider();
        (new TargetedReader($reader))->run($store, $provider);

        $this->assertSame(['https://teehaus.test/', 'https://teehaus.test/c/gruener-tee'], array_column($reader->calls, 'url'));
        $this->assertSame(['Shop', self::PRICE], array_map(static fn($f): string => $f->name, $reader->calls[1]['schema']), 'asked for the missing column and the name alone');
        $this->assertSame([self::PRICE], $reader->calls[1]['hints']['want']);
        $this->assertTrue($reader->calls[0]['hints']['site_links'] ?? false, 'the home page is read with its links');
        $this->assertArrayNotHasKey('site_links', $reader->calls[1]['hints']);
        $r = $store->rows['r1'];
        $this->assertSame('4,90 €', $r->fields[self::PRICE]);
        $this->assertSame('column', $r->fieldSources[self::PRICE][0]['via']);
        $this->assertSame('https://teehaus.test/c/gruener-tee', $r->fieldSources[self::PRICE][0]['url']);
        $this->assertSame(AttemptRecord::READ, AttemptRecord::state($r, self::PRICE, AttemptRecord::COLUMN));
        $this->assertSame([['row' => 'r1', 'url' => 'https://teehaus.test/', 'source' => 'site', 'asked' => [self::PRICE], 'found' => [], 'fresh' => true, 'read' => true],
            ['row' => 'r1', 'url' => 'https://teehaus.test/c/gruener-tee', 'source' => 'page:subject', 'asked' => [self::PRICE], 'found' => [self::PRICE], 'fresh' => true, 'read' => true]],
            $provider->log);

        // Tried once in the search: a second round reads nothing.
        $again = self::web([]);
        (new TargetedReader($again))->run($store, self::provider());
        $this->assertSame([], $again->calls);
    }

    public function test_the_entrys_own_page_known_goes_first_and_its_site_is_read_only_for_what_that_page_left(): void
    {
        $row = new DatasetRow('r1', 'ds', 1, ['Shop' => 'Teehaus Nord', 'Website' => 'https://teehaus.test/'],
            ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list', 'detail_url' => 'https://dir.test/shop/teehaus'], [], 50, 'pending', null, 'r1');
        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        $reader = self::web([
            'https://dir.test/shop/teehaus' => [[['Shop' => 'Teehaus Nord', 'City' => 'Kiel']], 'Teehaus Nord, Kiel'],
            'https://teehaus.test/' => [[['Shop' => 'Teehaus Nord', self::PRICE => '5,20 €']], 'Teehaus Nord. Grüner Tee ab 5,20 € je 100 g'],
        ]);
        (new TargetedReader($reader))->run($store, self::provider());

        $this->assertSame(['https://dir.test/shop/teehaus', 'https://teehaus.test/'], array_column($reader->calls, 'url'));
        $this->assertSame(['Shop', 'City', self::PRICE], array_map(static fn($f): string => $f->name, $reader->calls[0]['schema']));
        $this->assertSame(['Shop', self::PRICE], array_map(static fn($f): string => $f->name, $reader->calls[1]['schema']), 'the site is asked for what the detail page left');
        $this->assertSame('Kiel', $store->rows['r1']->fields['City']);
        $this->assertSame('5,20 €', $store->rows['r1']->fields[self::PRICE]);
        $this->assertSame(AttemptRecord::READ, AttemptRecord::state($store->rows['r1'], 'City', AttemptRecord::DETAIL), 'the detail phase never reads that page for it again');
    }

    public function test_a_column_the_step_closed_is_not_read_and_a_page_read_for_others_is_not_asked_for_it(): void
    {
        $row = self::mapsRow('r1', 'Teehaus Nord', 'https://teehaus.test/');
        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        $reader = self::web(['https://teehaus.test/' => [[['Shop' => 'Teehaus Nord', 'City' => 'Kiel']], 'Teehaus Nord, Kiel']]);
        (new TargetedReader($reader))->run($store, self::provider([self::PRICE => true]));

        $this->assertSame(['Shop', 'City'], array_map(static fn($f): string => $f->name, $reader->calls[0]['schema']));
        $this->assertSame('Kiel', $store->rows['r1']->fields['City']);
        $this->assertNull(AttemptRecord::state($store->rows['r1'], self::PRICE, AttemptRecord::COLUMN), 'a closed column is not tried: a later round may read it');
    }

    public function test_the_rows_that_lack_the_fewest_columns_go_first_and_a_row_reads_at_most_its_pages(): void
    {
        $bare = self::mapsRow('a', 'Teehaus A', 'https://a.test/');
        $near = self::mapsRow('b', 'Teehaus B', 'https://b.test/', ['City' => 'Bonn']);
        $store = new ArrayFillStore(self::SCHEMA, [$bare, $near]);
        $home = "[Grüner Tee](https://%s.test/gruen) [Preise](https://%s.test/preise) [Shop](https://%s.test/shop)";
        $reader = self::web([
            'https://a.test/' => [[['Shop' => 'Teehaus A']], sprintf($home, 'a', 'a', 'a')],
            'https://b.test/' => [[['Shop' => 'Teehaus B']], sprintf($home, 'b', 'b', 'b')],
            'https://b.test/gruen' => [[['Shop' => 'Teehaus B']], 'Teehaus B'],
            'https://a.test/gruen' => [[['Shop' => 'Teehaus A']], 'Teehaus A'],
        ]);
        (new TargetedReader($reader))->run($store, self::provider([], 2));

        $this->assertSame(['https://b.test/', 'https://b.test/gruen', 'https://a.test/', 'https://a.test/gruen'], array_column($reader->calls, 'url'),
            'the row one column from complete first; two pages a row');
        $this->assertSame(AttemptRecord::READ, AttemptRecord::state($store->rows['b'], self::PRICE, AttemptRecord::COLUMN), 'its pages spent: tried');
    }

    public function test_a_stop_between_two_pages_leaves_the_column_for_a_later_round(): void
    {
        $row = self::mapsRow('r1', 'Teehaus Nord', 'https://teehaus.test/', ['City' => 'Kiel']);
        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        $reader = self::web(['https://teehaus.test/' => [[['Shop' => 'Teehaus Nord']], '[Grüner Tee](https://teehaus.test/gruen)']]);
        (new TargetedReader($reader))->run($store, self::provider(), 1);

        $this->assertSame(['https://teehaus.test/'], array_column($reader->calls, 'url'));
        $this->assertNull(AttemptRecord::state($store->rows['r1'], self::PRICE, AttemptRecord::COLUMN), 'its tea page is still to read');
    }
}
