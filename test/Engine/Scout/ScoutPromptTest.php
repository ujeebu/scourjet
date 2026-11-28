<?php

declare(strict_types=1);

namespace App\Test\Engine\Scout;

use App\Lib\Engine\Scout\{ScoutAnswer, ScoutPrompt};
use PHPUnit\Framework\TestCase;

/**
 * The planning prompt's section on a first answer: unchecked, to find sources with, never rows; the sites its rows cite with
 * their rows and example pages (a page several rows cite first), the words its row names share and the languages their
 * letters show; capped in size.
 */
final class ScoutPromptTest extends TestCase
{
    public function test_the_section_names_the_cited_sites_their_rows_example_pages_and_shared_words(): void
    {
        $lines = ScoutPrompt::lines(ScoutAnswer::fromStoredSearch(ScoutFixture::teaShops(), 'x', true));
        $this->assertStringStartsWith(ScoutPrompt::HEADING . ' a model with web search answered this request with 6 rows citing 4 pages on 4 sites.', $lines[0]);
        $this->assertStringContainsString('its rows are not checked', $lines[0]);
        $this->assertStringContainsString('an address it cites may be a read_listing url', $lines[0]);
        $this->assertSame([
            '- SITES IT CITES (its rows on each; example pages, those several rows cite first):',
            '  - list.example: 2 rows; https://list.example/best-tea-shops (2 rows)',
            '  - teeladen.example: 1 row; https://www.teeladen.example/gruener-tee',
            '  - hamburg.example: 1 row; https://hamburg.example/shop/gruener-tee',
            '  - herzberg.example: 1 row; https://herzberg.example/',
            '- WORDS TWO OR MORE OF ITS ROW NAMES USE (words real pages name such rows with): teehaus (2), teeladen (2)',
        ], array_slice($lines, 1));
    }

    public function test_an_answer_from_memory_is_said_so_and_the_languages_its_names_letters_show_are_listed(): void
    {
        $a = ScoutAnswer::fromStoredSearch(ScoutFixture::stored([
            [['Shop' => 'Grüner Laden', 'City' => 'Köln'], 'https://one.example/'],
            [['Shop' => 'Straßen Tee', 'City' => 'Bonn'], 'https://two.example/'],
            [['Shop' => 'Plain Name', 'City' => 'Bonn'], 'https://three.example/'],
        ]), 'codex', false);
        $lines = ScoutPrompt::lines($a);
        $this->assertStringContainsString('from memory, with no web access', $lines[0]);
        $this->assertStringContainsString('Its addresses may not exist', $lines[0]);
        $this->assertStringNotContainsString('read_listing', $lines[0], 'no address of a memory is offered as one to read');
        $this->assertSame("- LANGUAGES ITS ROW NAMES' LETTERS SHOW: de (1 name); the other names' letters do not tell", end($lines), 'a sharp s is German; an umlaut alone tells no one language');
    }

    public function test_a_long_answer_is_cut_to_its_size_its_other_sites_counted(): void
    {
        $rows = [];
        for ($i = 1; $i <= 30; $i++) {
            for ($j = 1; $j <= 3; $j++) {
                $rows[] = [['Shop' => "Shop $i-$j"], "https://site$i.example/" . str_repeat('section/', 30) . "page-$j"];
            }
        }
        $lines = ScoutPrompt::lines(ScoutAnswer::fromStoredSearch(ScoutFixture::stored($rows, ['Shop']), 'x', true));
        $text = implode("\n", $lines);
        $this->assertLessThanOrEqual((int) \App\Lib\Engine\Thresholds::get('scout.prompt_chars'), mb_strlen($text));
        $sites = array_values(array_filter($lines, static fn(string $l): bool => preg_match('/^  - site\d+\.example: /', $l) === 1));
        $this->assertNotEmpty($sites);
        $this->assertLessThan((int) \App\Lib\Engine\Thresholds::get('scout.prompt_hosts'), count($sites), 'cut below the sites it would list');
        $more = 30 - count($sites);
        $this->assertContains("  - and $more more sites with " . (3 * $more) . ' rows', $lines);
        $this->assertStringContainsString('  - site1.example: 3 rows; https://site1.example/', $text, "a site's rows, its pages after them");
    }
}
