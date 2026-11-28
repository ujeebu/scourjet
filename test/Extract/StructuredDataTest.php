<?php
namespace App\Test\Extract;

use App\Lib\Harvester\Extract\StructuredData;
use PHPUnit\Framework\TestCase;

class StructuredDataTest extends TestCase
{
    public function test_extracts_from_jsonld_product(): void
    {
        $html = '<script type="application/ld+json">' . json_encode([
            '@context' => 'https://schema.org/', '@type' => 'Product',
            'name' => 'ASUS TUF RTX 4070 OC', 'sku' => 'R001300',
            'offers' => ['@type' => 'Offer', 'price' => '7400', 'availability' => 'https://schema.org/OutOfStock'],
        ]) . '</script>';
        $sd = StructuredData::product($html);
        $this->assertSame('ASUS TUF RTX 4070 OC', $sd['name']);
        $this->assertSame('7400', $sd['price']);
        $this->assertSame('R001300', $sd['sku']);
        $this->assertSame('out of stock', $sd['availability']);
    }

    public function test_extracts_from_microdata_and_og(): void
    {
        $html = '<span itemprop="price" content="7790">7 790 DH</span>'
            . '<meta itemprop="sku" content="4719331312947">'
            . '<link itemprop="availability" href="https://schema.org/InStock">';
        $sd = StructuredData::product($html);
        $this->assertSame('7790', $sd['price']);
        $this->assertSame('4719331312947', $sd['sku']);
        $this->assertSame('in stock', $sd['availability']);
    }

    public function test_normalizes_multilingual_availability(): void
    {
        $this->assertSame('out of stock', StructuredData::product('<span itemprop="availability">Rupture de stock</span>')['availability']);
        $this->assertSame('in stock', StructuredData::product('<span itemprop="availability">En stock</span>')['availability']);
    }

    public function test_availability_words_are_data(): void
    {
        $this->assertSame('out of stock', StructuredData::product('<span itemprop="availability">Agotado</span>')['availability']);
        $this->assertSame('in stock', StructuredData::product('<span itemprop="availability">Auf Lager</span>')['availability']);
        $words = json_decode((string) file_get_contents(__DIR__ . '/../../app/Config/structured_data_types.json'), true)['availability'];
        $this->assertSame(['out of stock', 'preorder', 'in stock'], array_column($words, 'state'));
    }

    public function test_returns_empty_for_non_product_pages(): void
    {
        $this->assertSame([], StructuredData::product('<html><body>a blog post, no commerce data</body></html>'));
    }

    // entityName(): the search's entity type, then a generic entity type, then any node with a name.

    public function testEntityNameFromAnOrganization(): void
    {
        $html = '<script type="application/ld+json">{"@type":"Organization","name":"Impact Hub"}</script><meta property="og:title" content="Our world needs more">';
        $this->assertSame('Impact Hub', StructuredData::entityName($html));
    }

    public function testEntityNameFromALocalBusiness(): void
    {
        $html = '<script type="application/ld+json">{"@type":"LocalBusiness","name":"Sample Practice"}</script>';
        $this->assertSame('Sample Practice', StructuredData::entityName($html));
    }

    public function testEntityNameSkipsThePageNodesOfAGraph(): void
    {
        $html = '<script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"WebSite","name":"Site"},{"@type":["MedicalWebPage"],"name":"Page"},{"@type":"Organization","name":"Real Corp"}]}</script>';
        $this->assertSame('Real Corp', StructuredData::entityName($html));
    }

    public function testEntityNameIsNullWithoutStructuredData(): void
    {
        $this->assertNull(StructuredData::entityName('<html><head><title>No schema</title></head></html>'));
    }

    public function testARestaurantIsRecognisedWithoutATypeList(): void
    {
        $graph = '<script type="application/ld+json">{"@graph":['
            . '{"@type":"WebSite","name":"Food Guide"},'
            . '{"@type":"Organization","name":"Food Guide Media"},'
            . '{"@type":"Restaurant","name":"Chez Exemple","address":{"@type":"PostalAddress","streetAddress":"1 rue Test"}},'
            . '{"@type":"AggregateRating","name":"Rating","ratingValue":"4.5"}]}</script>';

        $this->assertSame('Chez Exemple', StructuredData::entityName($graph, [], 'Find restaurants in Sampleville with their phone numbers'), 'the search\'s entity type comes first');
        $this->assertSame('Chez Exemple', StructuredData::entityName($graph), 'without one, an Organization still ranks below it');

        $alone = '<script type="application/ld+json">[{"@type":"WebSite","name":"Food Guide"},{"@type":"Restaurant","name":"Chez Exemple"}]</script>';
        $this->assertSame('Chez Exemple', StructuredData::entityName($alone), 'any node with the identity, page nodes aside');
    }

    public function testAProductOrABookIsRecognisedByTheSchemaIdentity(): void
    {
        $schema = [['name' => 'product_name', 'type' => 'string', 'role' => 'identity'], ['name' => 'price', 'type' => 'price']];
        $product = '<script type="application/ld+json">{"@type":"Product","name":"Widget One","offers":{"@type":"Offer","price":"12"}}</script>';
        $this->assertSame('Widget One', StructuredData::entityName($product, $schema, 'widgets'));

        $book = '<script type="application/ld+json">[{"@type":"BreadcrumbList","name":"Crumbs"},{"@type":"Book","product_name":"A Sample Novel"}]</script>';
        $this->assertSame('A Sample Novel', StructuredData::entityName($book, $schema, 'Find books by sample authors'), 'the identity field may name the key');
    }

    /** @return string a JSON-LD script of $nodes, an Organization first */
    private static function ld(array $nodes): string
    {
        return '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@graph' => $nodes]) . '</script>';
    }

    public function testPapersNameTheArticleNotItsPublisher(): void
    {
        $html = self::ld([
            ['@type' => 'Organization', '@id' => '#press', 'name' => 'Sample University Press', 'url' => 'https://press.example'],
            ['@type' => 'ScholarlyArticle', 'headline' => 'Soil Carbon in Sample Fields', 'datePublished' => '2024-05-02',
                'author' => [['@type' => 'Person', 'name' => 'Ana Sample']], 'publisher' => ['@id' => '#press']],
        ]);
        $schema = [['name' => 'title', 'type' => 'string', 'role' => 'identity'], ['name' => 'authors', 'type' => 'string'], ['name' => 'published', 'type' => 'date']];

        $this->assertSame('Soil Carbon in Sample Fields', StructuredData::entityName($html, $schema, 'Find recent papers on soil carbon'));
    }

    public function testConcertsNameTheEventNotItsOrganizer(): void
    {
        $html = self::ld([
            ['@type' => 'Organization', 'name' => 'Sample Promotions', 'telephone' => '+44 20 0000 0000'],
            ['@type' => 'MusicEvent', 'name' => 'Night Concert', 'startDate' => '2025-07-01T20:00',
                'organizer' => ['@type' => 'Organization', 'name' => 'Sample Promotions'], 'offers' => ['@type' => 'Offer', 'price' => '25', 'priceCurrency' => 'GBP']],
        ]);
        $schema = [['name' => 'event_name', 'type' => 'string', 'role' => 'identity'], ['name' => 'start_date', 'type' => 'date'], ['name' => 'ticket_price', 'type' => 'price']];

        $this->assertSame('Night Concert', StructuredData::entityName($html, $schema, 'Find concerts in Sampleville this summer'));
    }

    public function testJobsNameTheJobTitleNotTheHiringOrganization(): void
    {
        $html = self::ld([
            ['@type' => 'Organization', 'name' => 'Acme Sample', 'url' => 'https://acme.example', 'logo' => 'https://acme.example/l.png'],
            ['@type' => 'JobPosting', 'title' => 'Data Engineer', 'datePosted' => '2025-01-02',
                'baseSalary' => ['@type' => 'MonetaryAmount', 'currency' => 'USD', 'value' => ['@type' => 'QuantitativeValue', 'value' => 100000]],
                'hiringOrganization' => ['@type' => 'Organization', 'name' => 'Acme Sample']],
        ]);
        $schema = [['name' => 'job_title', 'type' => 'string', 'role' => 'identity'], ['name' => 'salary', 'type' => 'price'], ['name' => 'company', 'type' => 'string']];

        $this->assertSame('Data Engineer', StructuredData::entityName($html, $schema, 'Find data engineering jobs'));
    }

    public function testLaptopsNameTheProductNotTheShop(): void
    {
        $html = self::ld([
            ['@type' => 'Organization', 'name' => 'Shop Sample', 'telephone' => '+33 1 00 00 00 00'],
            ['@type' => 'Product', 'name' => 'Laptop One 14', 'sku' => 'L1-14', 'brand' => ['@type' => 'Brand', 'name' => 'Sample Brand'],
                'offers' => ['@type' => 'Offer', 'price' => '999.00', 'priceCurrency' => 'EUR']],
        ]);
        $schema = [['name' => 'product_name', 'type' => 'string', 'role' => 'identity'], ['name' => 'price', 'type' => 'price']];

        $this->assertSame('Laptop One 14', StructuredData::entityName($html, $schema, 'laptops under 1000 euros'));
    }

    public function test_own_date_is_the_date_of_the_node_that_names_the_entity(): void
    {
        $ld = static fn(array $graph): string => '<script type="application/ld+json">' . json_encode(['@graph' => $graph]) . '</script>';
        $html = $ld([['@type' => 'WebPage', 'datePublished' => '2020-01-01'],
            ['@type' => 'NewsArticle', 'headline' => 'Another story', 'datePublished' => '2024-02-02'],
            ['@type' => 'NewsArticle', 'headline' => 'Buoy order signed', 'datePublished' => '2026-11-05T08:30:00Z']]);
        $this->assertSame('2026-11-05T08:30:00Z', StructuredData::ownDate($html, 'Buoy Order Signed'));
        $this->assertNull(StructuredData::ownDate($html, 'Wave farm opens'), 'no node names it: no date');
        $this->assertSame('2027-03-02', StructuredData::ownDate($ld([['@type' => 'Event', 'name' => 'Wave Summit 2027', 'startDate' => '2027-03-02']]), 'Wave Summit 2027'));
        $this->assertNull(StructuredData::ownDate($ld([['@type' => 'Event', 'name' => 'Wave Summit', 'datePublished' => '2026-01-01']]), 'Wave Summit'),
            "an event's page publication date is not the event's date");
    }

    public function test_own_date_from_meta_only_on_an_article_page_titled_with_the_entity(): void
    {
        $meta = static fn(string $type, string $title): string => '<head><meta property="og:type" content="' . $type . '"><meta property="og:title" content="' . $title . '">'
            . '<meta property="article:published_time" content="2026-11-05T08:30:00Z"></head>';
        $this->assertSame('2026-11-05T08:30:00Z', StructuredData::ownDate($meta('article', 'Buoy order signed | Coast Wire'), 'Buoy order signed'));
        $this->assertNull(StructuredData::ownDate($meta('website', 'Buoy order signed'), 'Buoy order signed'));
        $this->assertNull(StructuredData::ownDate($meta('article', 'Coast Wire news'), 'Buoy order signed'));
    }

    public function test_own_date_of_the_page_nodes_main_entity(): void
    {
        // A paper's page: its ScholarlyArticle is the WebPage's mainEntity (the papers canaries' publisher pages).
        $html = '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@type' => 'WebPage', 'datePublished' => '2019-01-01',
            'mainEntity' => ['@type' => 'ScholarlyArticle', 'headline' => 'Quantifying the self-discharge rate of solid-state cells', 'datePublished' => '2026-06-11T00:00:00Z']]) . '</script>';
        $this->assertSame('2026-06-11T00:00:00Z', StructuredData::ownDate($html, 'Quantifying the self-discharge rate of solid-state cells'));
        $this->assertNull(StructuredData::ownDate($html, 'Another paper'), "the page node's own date is never the entity's");
        $list = '<script type="application/ld+json">' . json_encode(['@type' => 'WebPage', 'mainEntity' => [['@type' => 'ScholarlyArticle', 'headline' => 'Paper one', 'datePublished' => '2025-01-02'],
            ['@type' => 'ScholarlyArticle', 'headline' => 'Paper two', 'datePublished' => '2024-03-04']]]) . '</script>';
        $this->assertSame('2024-03-04', StructuredData::ownDate($list, 'Paper two'), 'a list of main entities: the one that names it');
    }
}
