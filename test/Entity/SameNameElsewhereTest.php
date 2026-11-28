<?php
namespace App\Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{EntityIndex, EntityResolver, MatchResult};
use PHPUnit\Framework\TestCase;

/**
 * In a search with no place, the very same name read on other sites is one entity when only its numbers and choices
 * differ. Battery run 1: airtable-alternatives kept Coda three times (zapier.com 12, bstackradar.com 12, monday.com),
 * Smartsheet and ClickUp twice at two starting prices; pdf-table-libraries kept pdfplumber and pypdf twice (arxiv.org,
 * medium.com). The rows below are the run's.
 */
final class SameNameElsewhereTest extends TestCase
{
    private const PRODUCTS = [
        ['name' => 'Product', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'Starting price per user per month (USD)', 'type' => 'price', 'role' => 'value'],
        ['name' => 'Free plan', 'type' => 'boolean', 'role' => 'value'],
        ['name' => 'Website', 'type' => 'url', 'role' => 'meta'],
    ];

    private const VACUUMS = [
        ['name' => 'Brand', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'Model', 'type' => 'string', 'role' => 'value'],
        ['name' => 'Price (EUR)', 'type' => 'price', 'role' => 'value'],
    ];

    private static function row(string $id, array $fields, string $url): DatasetRow
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $seen = ['host' => $host, 'url' => $url, 'at' => '2026-11-24T23:40:00Z'];
        return new DatasetRow($id, 'd1', 1, $fields, ['source' => 'extract', 'host' => $host, 'url' => $url], [], 50, 'pending', null,
            'raw:' . $id, array_map(static fn($v) => [['value' => $v] + $seen], array_filter($fields, static fn($v) => $v !== '')), [$seen]);
    }

    /** @param list<DatasetRow> $rows */
    private static function match(array $rows, array $schema, array $fields, string $url): MatchResult
    {
        $index = EntityIndex::fromRows($rows, $schema, null);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $seen = ['host' => $host, 'url' => $url];
        return $index->match($fields, [$seen], array_map(static fn($v) => [['value' => $v] + $seen], $fields));
    }

    public function test_one_product_two_list_articles_name_each_with_what_the_other_lacks_is_one_row(): void
    {
        $medium = self::row('m', ['Product' => 'NocoBase', 'Website' => 'https://github.com/nocobase/nocobase'],
            'https://medium.com/@nocobase/is-airtable-too-expensive-5-self-hosted-alternatives-compared-by-cost-features-f5132e7e43b2');
        $m = self::match([$medium], self::PRODUCTS, ['Product' => 'NocoBase', 'Free plan' => 'Yes'], 'http://www.bstackradar.com/tools/airtable/alternatives?users=5');
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame(EntityResolver::OTHER_SITES, $m->via);
        $this->assertSame('m', $m->rowId);

        $zapier = self::row('z', ['Product' => 'Coda', 'Starting price per user per month (USD)' => '12'], 'https://zapier.com/blog/airtable-alternatives/');
        $m = self::match([$zapier], self::PRODUCTS, ['Product' => 'Coda', 'Starting price per user per month (USD)' => '$12', 'Free plan' => 'Yes'],
            'http://www.bstackradar.com/tools/airtable/alternatives?users=5');
        $this->assertSame(MatchResult::MERGE, $m->kind, 'one price, written two ways');
    }

    public function test_two_prices_or_a_yes_and_a_no_keep_one_name_on_two_rows(): void
    {
        $zapier = self::row('z', ['Product' => 'Smartsheet', 'Starting price per user per month (USD)' => '12'], 'https://zapier.com/blog/airtable-alternatives/');
        $m = self::match([$zapier], self::PRODUCTS, ['Product' => 'Smartsheet', 'Starting price per user per month (USD)' => '9'],
            'https://monday.com/blog/project-management/airtable-alternatives/');
        $this->assertNotSame(MatchResult::MERGE, $m->kind, 'two offers');

        $a = self::row('a', ['Product' => 'Teable', 'Free plan' => 'Yes'], 'https://medium.com/@nocobase/self-hosted-alternatives');
        $m = self::match([$a], self::PRODUCTS, ['Product' => 'Teable', 'Free plan' => 'No'], 'http://www.bstackradar.com/tools/teable');
        $this->assertNotSame(MatchResult::MERGE, $m->kind);
    }

    public function test_one_library_named_by_a_paper_and_an_article_is_one_row_whatever_its_case(): void
    {
        $schema = [['name' => 'Library', 'type' => 'string', 'role' => 'identity'], ['name' => 'Repository', 'type' => 'url', 'role' => 'meta'],
            ['name' => 'Stars', 'type' => 'number', 'role' => 'value'], ['name' => 'language', 'type' => 'string', 'role' => 'value']];
        $arxiv = self::row('a', ['Library' => 'PyPDF', 'Repository' => 'https://github.com/py-pdf/pypdf', 'language' => 'Python'], 'https://arxiv.org/html/2410.09871v1');
        $m = self::match([$arxiv], $schema, ['Library' => 'pypdf', 'language' => 'Python'],
            'https://onlyoneaman.medium.com/i-tested-7-python-pdf-extractors-so-you-dont-have-to-2025-edition-c88013922257');
        $this->assertSame(MatchResult::MERGE, $m->kind);
    }

    public function test_one_site_naming_a_name_twice_names_two_entries(): void
    {
        $a = self::row('a', ['Product' => 'Coda', 'Starting price per user per month (USD)' => '12'], 'https://zapier.com/blog/airtable-alternatives/');
        $m = self::match([$a], self::PRODUCTS, ['Product' => 'Coda', 'Starting price per user per month (USD)' => '10'], 'https://zapier.com/blog/notion-alternatives/');
        $this->assertNotSame(EntityResolver::OTHER_SITES, $m->via ?? null);
        $this->assertNotSame(MatchResult::MERGE, $m->kind);
    }

    public function test_two_models_of_one_brand_and_two_own_sites_stay_apart(): void
    {
        $c28 = self::row('c', ['Brand' => 'Eufy', 'Model' => 'C28'], 'https://www.computerbild.de/fotos/Saugroboter-Test');
        $m = self::match([$c28], self::VACUUMS, ['Brand' => 'Eufy', 'Model' => 'RoboVac X8 Hybrid'], 'https://www.heidelberg24.de/verbraucher/saugroboter');
        $this->assertNotSame(MatchResult::MERGE, $m->kind, 'the models share no word');

        $a = self::row('a', ['Product' => 'Notion', 'Website' => 'https://www.notion.so'], 'https://monday.com/blog/project-management/airtable-alternatives/');
        $m = self::match([$a], self::PRODUCTS, ['Product' => 'Notion', 'Website' => 'https://notion-clone.example'], 'https://zapier.com/blog/airtable-alternatives/');
        $this->assertNotSame(MatchResult::MERGE, $m->kind, 'two own sites');
    }

    public function test_a_name_two_kept_rows_carry_merges_into_neither_and_a_search_with_a_place_keeps_its_rules(): void
    {
        $a = self::row('a', ['Product' => 'Coda', 'Starting price per user per month (USD)' => '12'], 'https://zapier.com/blog/airtable-alternatives/');
        $b = self::row('b', ['Product' => 'Coda', 'Starting price per user per month (USD)' => '10'], 'https://zapier.com/blog/notion-alternatives/');
        $m = self::match([$a, $b], self::PRODUCTS, ['Product' => 'Coda'], 'https://monday.com/blog/project-management/airtable-alternatives/');
        $this->assertNotSame(EntityResolver::OTHER_SITES, $m->via ?? null, 'ambiguous');

        $placed = [['name' => 'Name', 'type' => 'string', 'role' => 'identity'], ['name' => 'City', 'type' => 'string', 'role' => 'contact']];
        $x = self::row('x', ['Name' => 'Impact Hub', 'City' => 'Lisbon'], 'https://coworker.com/portugal/lisbon');
        $m = self::match([$x], $placed, ['Name' => 'Impact Hub', 'City' => 'Porto'], 'https://www.coworkingmap.org/porto');
        $this->assertNotSame(EntityResolver::OTHER_SITES, $m->via ?? null);
    }
}
