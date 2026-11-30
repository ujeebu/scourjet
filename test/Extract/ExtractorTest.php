<?php
namespace App\Test\Extract;

use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Llm\FakeLlm;
use PHPUnit\Framework\TestCase;

/** LlmExtractor: page text → rows/record, and HTML → LLM-ready text with inline links. */
class ExtractorTest extends TestCase
{
    public function test_llm_extractor_reads_rows_from_page_text(): void
    {
        $llm = (new FakeLlm())->pushExtract(['rows' => [['name' => 'Austin Dental', 'phone' => '(512) 555-0142']]]);
        $rows = (new LlmExtractor($llm, 'llama3.1'))->rows("# Dentists\nAustin Dental — (512) 555-0142", ['name', 'phone']);

        $this->assertSame([['name' => 'Austin Dental', 'phone' => '(512) 555-0142']], $rows);
        $prompt = $llm->promptText(0);
        $this->assertStringContainsString('Austin Dental', $prompt, 'page text fed to the LLM');
        $this->assertStringContainsString('name, phone', $prompt, 'target fields fed to the LLM');
        $this->assertStringContainsString('Use an empty string for any field not present', $prompt, 'a field the entry does not show is an empty string');
        $this->assertSame('llama3.1', $llm->calls[0]['opts']['model']);
    }

    public function test_llm_extractor_reads_one_record(): void
    {
        $llm = (new FakeLlm())->pushExtract(['name' => 'Dr Y', 'phone' => '', 'other' => 'x']);
        $this->assertSame(['name' => 'Dr Y'], (new LlmExtractor($llm, 'm'))->record('Dr Y', ['name', 'phone']));
    }

    public function test_both_reading_prompts_keep_the_sites_own_contact_details_from_the_entities(): void
    {
        $llm = (new FakeLlm())->pushExtract(['rows' => []])->pushExtract([]);
        $x = new LlmExtractor($llm, 'm');
        $x->rows('page', ['name', 'phone']);
        $x->record('page', ['name', 'phone']);
        foreach ([0, 1] as $call) {
            $prompt = $llm->promptText($call);
            $this->assertStringContainsString("site's own contact details", $prompt, 'never the site\'s own contacts');
            $this->assertMatchesRegularExpression('/leave (a|the) field empty/', $prompt, 'a field its own block does not show stays empty');
        }
        $this->assertStringContainsString('category name is not an entry', $llm->promptText(0));
        foreach ([0, 1] as $call) {
            $this->assertMatchesRegularExpression('/When the page belongs to a directory or another site that presents (the entries|this record)/', $llm->promptText($call),
                'only on a directory or another site: a business\'s own site gives its own contacts');
        }
    }

    public function test_html_to_text_inlines_relative_anchor_as_absolute_url(): void
    {
        $text = LlmExtractor::htmlToText('<html><body><a href="/ma/dr-x-1">Dr X</a></body></html>', 'https://www.dir.example/ma/pediatre/casablanca');
        $this->assertStringContainsString('Dr X [https://www.dir.example/ma/dr-x-1]', $text,
            'relative /path href is absolutized using the page base URL');
    }

    public function test_html_to_text_keeps_absolute_anchor_unchanged(): void
    {
        $text = LlmExtractor::htmlToText('<a href="https://e.com/p">Example</a>', 'https://base.example.com/listing');
        $this->assertStringContainsString('Example [https://e.com/p]', $text);
    }

    public function test_html_to_text_skips_fragment_mailto_tel_anchors(): void
    {
        $text = LlmExtractor::htmlToText('<a href="#">Back to top</a><a href="mailto:foo@bar.com">Email us</a><a href="tel:+212600000000">Call us</a><script>x()</script>', 'https://www.example.com/listing');
        $this->assertStringNotContainsString('[#]', $text);
        $this->assertStringNotContainsString('[mailto:', $text);
        $this->assertStringNotContainsString('[tel:', $text);
        $this->assertStringNotContainsString('x()', $text, 'scripts dropped');
    }
}
