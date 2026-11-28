<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, DataApis, Filters, RecordMapper};
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * The package registries described as data (app/Config/data_apis/npm.json, wordpress_plugins.json, packagist.json, rubygems.json),
 * on their tapes (free anonymous calls of 2026-11-26): each request is built from the planner's filters exactly as recorded, paged
 * by an offset (npm) or page numbers; a package maps to a libraries search's columns (downloads, installs, ratings, licences GitHub
 * lacks), never a person (no publisher's, maintainer's or author's name or e-mail is mapped, nor kept in a tape); HTML names read
 * as text; each is offered only for its own ecosystem's requests, in several languages, and not for GitHub's Python libraries
 * case. No network.
 */
final class PackageRegistriesTest extends TestCase
{
    use CommittedSwitches;

    private const LIBRARIES = [['name' => 'Library', 'type' => 'string', 'role' => 'identity'], ['name' => 'npm link', 'type' => 'url'], ['name' => 'Weekly downloads', 'type' => 'number'],
        ['name' => 'Licence', 'type' => 'string'], ['name' => 'Repository', 'type' => 'url'], ['name' => 'Last published', 'type' => 'date'], ['name' => 'Dependents', 'type' => 'number'],
        ['name' => 'Maintainer email', 'type' => 'email']];

    protected function setUp(): void
    {
        $this->clearSwitches();
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    private static function api(string $id): ApiDescription
    {
        return DataApis::installed()->get($id) ?? throw new \LogicException($id);
    }

    /** @param array<string, mixed> $given */
    private static function filters(string $id, array $given): array
    {
        [$f, $notes] = Filters::check(self::api($id), $given);
        self::assertSame([], $notes);
        return $f;
    }

    /** @return list<array<string, mixed>> */
    private static function records(string $id, string $tape): array
    {
        $a = self::api($id);
        return $a->records($a->decode(TapeTransport::raw($tape, $id)) ?? []);
    }

    public function test_each_request_is_built_from_its_filters_exactly_as_its_tapes_were_asked(): void
    {
        $want = [
            'npm' => ['offset', 50, 1000, 1000, 'npmjs.com', true],
            'wordpress_plugins' => ['page_number', 50, 500, 1000, 'wordpress.org', true],
            'packagist' => ['page_number', 50, 1000, 1000, 'packagist.org', true],
            'rubygems' => ['page_number', 30, 900, 500, 'rubygems.org', true],
        ];
        foreach ($want as $id => $w) {
            $a = self::api($id);
            $this->assertSame($w, [$a->pagingStyle(), $a->pageSize(), $a->maxRecords(), $a->minIntervalMs(), $a->pageHost(), $a->pageReadable()], $id);
            $this->assertSame([0, '', []], [$a->creditsPerCall(), $a->keyEnv(), $a->coverage()], "$id: free, no key, any place");
            $this->assertSame('ScourJet/1.0 (+https://scourjet.com; support@ujeebu.com)', $a->request(['text' => 'x'], 1)['headers']['User-Agent'], $id);
        }
        $npm = self::api('npm');
        $f = self::filters('npm', ['text' => 'pdf parser', 'keyword' => 'PDF']);
        $this->assertSame(TapeTransport::url('pdf-parser-p1', 'npm'), $npm->request($f, 1)['url']);
        $this->assertSame(TapeTransport::url('pdf-parser-p2', 'npm'), $npm->request($f, 2)['url'], 'its second page by its offset');
        $this->assertSame(['text' => 'pdf parser keywords:pdf', 'size' => '50', 'from' => '50'], $npm->request($f, 2)['params'], 'a keyword is a qualifier in the text');

        $wp = self::api('wordpress_plugins');
        $f = self::filters('wordpress_plugins', ['tag' => 'WooCommerce']);
        $this->assertSame(TapeTransport::url('woocommerce-tag-p1', 'wordpress_plugins'), $wp->request($f, 1)['url']);
        $this->assertSame(TapeTransport::url('woocommerce-tag-p2', 'wordpress_plugins'), $wp->request($f, 2)['url']);
        $params = $wp->request($f, 1)['params'];
        $this->assertSame(['query_plugins', 'woocommerce', '0', '0'], [$params['action'], $params['request[tag]'], $params['request[fields][description]'], $params['request[fields][sections]']],
            'the bulky fields asked away with 0 (WordPress.org reads "false" as true: 3 MB a page)');
        $this->assertArrayNotHasKey('request[search]', $params);
        $this->assertStringContainsString('request%5Btag%5D=woocommerce', $wp->request($f, 1)['url']);

        $pk = self::api('packagist');
        $f = self::filters('packagist', ['text' => 'pdf', 'tag' => 'pdf']);
        foreach ([1 => 'pdf-p1', 2 => 'pdf-p2'] as $page => $tape) { $this->assertSame(TapeTransport::url($tape, 'packagist'), $pk->request($f, $page)['url'], $tape); }
        $this->assertSame('symfony-bundle', $pk->request(self::filters('packagist', ['type' => 'symfony_bundle', 'text' => 'pdf']), 1)['params']['type']);

        $rg = self::api('rubygems');
        $f = self::filters('rubygems', ['text' => 'pdf']);
        foreach ([1 => 'pdf-p1', 2 => 'pdf-p2'] as $page => $tape) { $this->assertSame(TapeTransport::url($tape, 'rubygems'), $rg->request($f, $page)['url'], $tape); }
        $this->assertCount(30, self::records('rubygems', 'pdf-p1'), 'a top-level list of 30 gems: its records');

        $this->assertSame([9858, 11108, 2039, null], [$npm->total(TapeTransport::answer('pdf-parser-p1', 'npm')), $wp->total(TapeTransport::answer('woocommerce-tag-p1', 'wordpress_plugins')),
            $pk->total(TapeTransport::answer('pdf-p1', 'packagist')), $rg->total(['x' => 1])]);
        $this->assertFalse(Filters::enough($npm, []));
    }

    public function test_npm_packages_fill_a_libraries_search_never_a_maintainer_s_address(): void
    {
        $m = new RecordMapper(self::api('npm'), self::LIBRARIES);
        $this->assertSame(['Library' => 'name', 'npm link' => 'link', 'Weekly downloads' => 'weekly_downloads', 'Licence' => 'license', 'Repository' => 'repository',
            'Last published' => 'published', 'Dependents' => 'dependents'], $m->columns(), 'no field for a maintainer\'s e-mail: never mapped');
        $records = self::records('npm', 'pdf-parser-p1');
        $c = $m->candidate($records[6], 'q', 1);
        $this->assertSame(['Library' => 'pdfkit', 'npm link' => 'https://www.npmjs.com/package/pdfkit', 'Weekly downloads' => '19142040', 'Licence' => 'MIT',
            'Repository' => 'https://github.com/foliojs/pdfkit', 'Last published' => '2026-11-20', 'Dependents' => '1443'], $c['data'], 'its repository as an https address, not git+https://...git');
        $this->assertSame(['npm:pdfkit'], $c['provenance']['record']['keys']);
        $this->assertStringContainsString("downloads.weekly: 19142040\n", $c['provenance']['record_text']);
        $scoped = $m->candidate($records[0], 'q', 1);
        $this->assertSame(['@firecrawl/pdf-inspector-wasm', 'https://www.npmjs.com/package/@firecrawl/pdf-inspector-wasm'], [$scoped['data']['Library'], $scoped['data']['npm link']]);
        foreach (['pdf-parser-p1', 'pdf-parser-p2'] as $tape) {
            $this->assertStringNotContainsString('maintainers', (string) json_encode(TapeTransport::answer($tape, 'npm')), "$tape keeps no maintainer");
        }
    }

    public function test_wordpress_plugins_fill_their_columns_with_their_names_as_text_and_never_their_author(): void
    {
        $schema = [['name' => 'Plugin', 'type' => 'string', 'role' => 'identity'], ['name' => 'Plugin page', 'type' => 'url'], ['name' => 'Active installs', 'type' => 'number'],
            ['name' => 'Rating', 'type' => 'number'], ['name' => 'Last updated', 'type' => 'date'], ['name' => 'Requires PHP', 'type' => 'string'], ['name' => 'Author', 'type' => 'string']];
        $m = new RecordMapper(self::api('wordpress_plugins'), $schema);
        $this->assertArrayNotHasKey('Author', $m->columns(), 'the plugin is described, never its author (a person)');
        $records = self::records('wordpress_plugins', 'woocommerce-tag-p1');
        $c = $m->candidate($records[6], 'q', 1);
        $this->assertSame(['Plugin' => 'PDF Invoices & Packing Slips for WooCommerce', 'Plugin page' => 'https://wordpress.org/plugins/woocommerce-pdf-invoices-packing-slips/',
            'Active installs' => '300000', 'Rating' => '100', 'Last updated' => '2026-11-25', 'Requires PHP' => '8.1'], $c['data']);
        $this->assertSame(['PDF Invoices &amp; Packing Slips for WooCommerce', '2026-11-25 12:11pm GMT'], [$c['provenance']['raw']['Plugin'], $c['provenance']['raw']['Last updated']]);
        $this->assertSame(['wordpress-plugin:woocommerce-pdf-invoices-packing-slips'], $c['provenance']['record']['keys']);
        $this->assertSame('FiboSearch – Ajax Search for WooCommerce', $m->candidate($records[12], 'q', 1)['data']['Plugin']);
        $this->assertArrayNotHasKey('Requires PHP', $m->candidate($records[20], 'q', 1)['data'], 'WordPress.org writes false when it does not say');
        $tags = (new RecordMapper(self::api('wordpress_plugins'), [['name' => 'Plugin', 'type' => 'string', 'role' => 'identity'], ['name' => 'Tags', 'type' => 'string']]))->candidate($records[6], 'q', 1);
        $this->assertStringContainsString('invoice', $tags['data']['Tags']);
    }

    public function test_packagist_and_rubygems_packages_fill_their_columns(): void
    {
        $m = new RecordMapper(self::api('packagist'), [['name' => 'Package', 'type' => 'string', 'role' => 'identity'], ['name' => 'Repository', 'type' => 'url'],
            ['name' => 'Downloads', 'type' => 'number'], ['name' => 'Stars', 'type' => 'number'], ['name' => 'Abandoned', 'type' => 'string']]);
        $records = self::records('packagist', 'pdf-p1');
        $c = $m->candidate($records[1], 'q', 1);
        $this->assertSame(['Package' => 'smalot/pdfparser', 'Repository' => 'https://github.com/smalot/pdfparser', 'Downloads' => '61747484', 'Stars' => '2793'], $c['data']);
        $this->assertSame(['https://packagist.org/packages/smalot/pdfparser', ['packagist:smalot/pdfparser']], [$c['provenance']['url'], $c['provenance']['record']['keys']], 'its page by its vendor and package');
        $this->assertSame('abandoned', $m->candidate($records[18], 'q', 1)['data']['Abandoned']);

        $m = new RecordMapper(self::api('rubygems'), [['name' => 'Gem', 'type' => 'string', 'role' => 'identity'], ['name' => 'Licence', 'type' => 'string'],
            ['name' => 'Downloads', 'type' => 'number'], ['name' => 'Description', 'type' => 'string'], ['name' => 'Authors', 'type' => 'string']]);
        $this->assertArrayNotHasKey('Authors', $m->columns(), 'its authors (people) are never mapped');
        $gems = self::records('rubygems', 'pdf-p1');
        $c = $m->candidate($gems[1], 'q', 1);
        $this->assertSame(['pdf-core', 'Nonstandard; GPL-2.0-only; GPL-3.0-only', '104928861'], [$c['data']['Gem'], $c['data']['Licence'], $c['data']['Downloads']]);
        $this->assertSame(['https://rubygems.org/gems/pdf-core', ['rubygems:pdf-core']], [$c['provenance']['url'], $c['provenance']['record']['keys']]);
        $this->assertStringContainsString('documentation for PDF::Writer is "manual.pdf"', $m->candidate($gems[4], 'q', 1)['data']['Description'], 'its entities read as text');
        $this->assertArrayNotHasKey('Licence', $m->candidate($gems[4], 'q', 1)['data'], 'no licence said');
    }

    public function test_each_is_offered_only_for_its_own_ecosystem_in_several_languages(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $ids = static fn(string $request): array => array_map(static fn(ApiDescription $a): string => $a->id(), DataApis::installed()->relevant(CasePass::dataset($request, [], []), 3));
        $this->assertContains('npm', $ids('JavaScript libraries for PDF parsing on npm with weekly downloads and licence'));
        $this->assertContains('npm', $ids('Bibliothèques JavaScript pour générer des PDF, avec leur licence'));
        $this->assertContains('wordpress_plugins', $ids('WooCommerce plugins in the WordPress.org plugin directory with plugin name, active installations and rating'));
        $this->assertContains('wordpress_plugins', $ids('Plugins de WordPress para reservas con su número de instalaciones'));
        $this->assertContains('packagist', $ids('PHP libraries for generating PDF files, with downloads and stars'));
        $this->assertContains('packagist', $ids('Laravel packages for invoices with their repository'));
        $this->assertContains('rubygems', $ids('Ruby gems for background jobs with downloads and licence'));
        $pdfTables = $ids('Open-source Python libraries on GitHub for extracting tables from PDF files, with repository, stars, licence and year of the latest release');
        $this->assertSame([], array_intersect($pdfTables, ['npm', 'wordpress_plugins', 'packagist', 'rubygems']), 'GitHub\'s Python case: none of them');
        $this->assertSame([], array_intersect($ids('Public libraries in Berlin with opening hours'), ['npm', 'wordpress_plugins', 'packagist', 'rubygems']));
        $this->assertSame([], array_intersect($ids('Yoga studios in Barcelona with address and website'), ['npm', 'wordpress_plugins', 'packagist', 'rubygems']));
    }
}
