<?php
namespace Test\Read;

use App\Lib\Harvester\Read\{InlineData, InlineRecord};
use PHPUnit\Framework\TestCase;

/**
 * An entity's own record in a page's inline data: a directory's product page built with a
 * framework that streams its page data as strings, the product's own site only there (the
 * "Visit website" button is rendered from it), next to the records of the alternatives it lists.
 * Fixtures are made up.
 */
final class InlineRecordTest extends TestCase
{
    /** A product page: its record and two alternatives' streamed as `id:value` records, a text record running into the next id. */
    private static function page(array $records, string $siteLd = ''): string
    {
        $chunk = "1:\"\$Sreact.fragment\"\n2:I[4795,[\"/_next/chunk.js\"],\"Main\"]\n21:T2a,The product's long description, with a [bracket] and an 'apostrophe'.";
        foreach ($records as $i => $r) {
            $chunk .= (10 + $i) . ':' . json_encode(['$', '$L20', null, ['product' => $r]]) . "\n";
        }
        $push = 'self.__next_f.push(' . json_encode([1, $chunk]) . ')';
        return '<!DOCTYPE html><html><head><script>(self.__next_f=self.__next_f||[]).push([0])</script>'
            . "<script>$push</script>"
            . ($siteLd !== '' ? '<script type="application/ld+json">' . $siteLd . '</script>' : '')
            . '</head><body><h1>Quillpad</h1><a href="/software">Software</a></body></html>';
    }

    public function test_the_entitys_own_record_gives_its_website_and_the_alternatives_do_not(): void
    {
        $html = self::page([
            ['name' => 'Quillpad', 'brandName' => 'Quillpad', 'slug' => 'quillpad', 'websiteUrl' => 'https://www.quillpad.test', 'url' => 'https://catalog.test/software/quillpad'],
            ['name' => 'Gridscope', 'slug' => 'gridscope', 'websiteUrl' => 'https://gridscope.test'],
            ['name' => 'Bright Plume', 'slug' => 'bright-plume', 'websiteUrl' => 'https://brightplume.test'],
        ], '{"@context":"https://schema.org","@type":"Organization","name":"Catalog","url":"https://catalog.test"}');
        $this->assertSame('https://www.quillpad.test', InlineRecord::website($html, 'Quillpad'));
        $this->assertSame('https://brightplume.test', InlineRecord::website($html, 'bright plume'), 'the name as the page writes it, case and spacing aside');
        $this->assertNull(InlineRecord::website($html, 'Catalog'), "the site's own record has no website key");
        $this->assertNull(InlineRecord::website($html, 'Nobody'));
    }

    public function test_a_bare_url_key_or_two_sites_for_one_name_give_none(): void
    {
        // The record's `url` is its page on the directory, never its website.
        $this->assertNull(InlineRecord::website(self::page([['name' => 'Quillpad', 'url' => 'https://quillpad.test']]), 'Quillpad'));
        // Two records of the name giving two sites: no one site.
        $this->assertNull(InlineRecord::website(self::page([['name' => 'Quillpad', 'website' => 'https://quillpad.test'], ['name' => 'Quillpad', 'website' => 'https://quillpad-other.test']]), 'Quillpad'));
        // One site written two ways is one.
        $this->assertSame('https://www.quillpad.test', InlineRecord::website(self::page([['name' => 'Quillpad', 'website' => 'https://www.quillpad.test'], ['name' => 'Quillpad', 'homepage' => 'https://quillpad.test/']]), 'Quillpad'));
    }

    public function test_the_reading_llms_page_data_lines_are_unchanged(): void
    {
        // The streamed records are read for the lookup only: the "Page data:" text the reader is given keeps to what it read before.
        $html = self::page([['name' => 'Quillpad', 'websiteUrl' => 'https://www.quillpad.test']]);
        $this->assertSame([], InlineData::lines($html));
        $this->assertNotSame([], InlineData::documents($html));
    }
}
