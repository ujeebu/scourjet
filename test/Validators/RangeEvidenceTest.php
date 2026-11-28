<?php
namespace App\Test\Validators;

use App\Lib\Harvester\Validators\RangeEvidence;
use PHPUnit\Framework\TestCase;

/** A value a requested range cuts on must be shown on the page, as that kind of value, next to its entity. Fixtures are made up. */
final class RangeEvidenceTest extends TestCase
{
    public function test_a_date_is_shown_in_any_of_the_forms_pages_write_it_next_to_its_entity(): void
    {
        $page = '<h1>Data Week 2026</h1><p>Dates 15–19 Nov 2026, Lisbon</p>';
        $this->assertTrue(RangeEvidence::shown('date', '2026-11-15', 'Data Week 2026', $page));
        $this->assertTrue(RangeEvidence::shown('date', '2026-11-19', 'Data Week 2026', $page), 'the end of a range');
        $this->assertTrue(RangeEvidence::shown('date', '27 November 2026', 'Cloud Days', '<p>Cloud Days returns from November 24 to 27, 2026.</p>'));
        $this->assertTrue(RangeEvidence::shown('date', '2026-11-14', 'Meetup One', '<script type="application/ld+json">{"name":"Meetup One","startDate":"2026-11-14"}</script>'));
        $this->assertFalse(RangeEvidence::shown('date', '2026-11-16', 'Data Week 2026', $page), 'a day the page does not give');
    }

    public function test_a_value_shown_only_away_from_its_entity_or_as_the_pages_own_date_is_not_shown(): void
    {
        $page = '<header>Updated 14 Nov 2026</header>' . str_repeat('<p>Unrelated text about many other things.</p>', 40)
            . '<h2>Data Week 2027</h2><p>Dates to be announced.</p>';
        $this->assertFalse(RangeEvidence::shown('date', '2026-11-14', 'Data Week 2027', $page));
        $this->assertFalse(RangeEvidence::shown('date', '2026-11-14', 'Data Week 2027', '<p>Data Week 2027 is in 3 days.</p>'), 'a relative date gives no date');
        $this->assertFalse(RangeEvidence::shown('date', '2026-11-14', 'Somewhere Else', '<p>Data Week 14 Nov 2026</p>'), 'the entity is not on the page');
    }

    public function test_on_the_entitys_own_page_any_date_it_gives_counts_but_never_the_pages_own(): void
    {
        $page = '<h1>Agile Days</h1><script>{"startDate":"2026-11-16T00:00:00.000+00:00","dateModified":"2026-11-14T08:00:00Z"}</script><p>Updated 13 Nov 2026</p>';
        $this->assertTrue(RangeEvidence::shown('date', '2026-11-16', '', $page, true));
        $this->assertFalse(RangeEvidence::shown('date', '2026-11-14', '', $page, true), 'the page was modified then');
        $this->assertFalse(RangeEvidence::shown('date', '2026-11-13', '', $page, true), 'the page was updated then');
    }

    public function test_when_the_entity_is_the_page_its_published_date_is_the_entitys_and_preferred_over_an_updated_one(): void
    {
        $page = '<h1>Tidal array exports first power</h1><p>Harbour Post · Published 5 November 2026</p><p>The array sent its first power.</p>';
        $this->assertFalse(RangeEvidence::shown('date', '2026-11-05', '', $page, true), 'a page that is not its entity: its own date is no entity\'s, as before');
        $this->assertTrue(RangeEvidence::shown('date', '2026-11-05', '', $page, true, 'date', true), 'the article is the page: its publication date is the article\'s');
        $both = '<h1>Lagoon plan wins approval</h1><p>Published 4 March 2025 · Updated 10 November 2026</p>';
        $this->assertTrue(RangeEvidence::shown('date', '2025-03-04', '', $both, true, 'date', true));
        $this->assertFalse(RangeEvidence::shown('date', '2026-11-10', '', $both, true, 'date', true), 'the published date is the entity\'s, not the updated one');
        $this->assertTrue(RangeEvidence::shown('date', '2026-11-10', '', '<h1>Lagoon plan</h1><p>Updated 10 November 2026</p>', true, 'date', true), 'an updated date when no published date is given');
        $ld = '<script type="application/ld+json">{"@type":"NewsArticle","headline":"Lagoon plan","datePublished":"2026-11-02T08:00:00Z","dateModified":"2026-11-12T08:00:00Z"}</script>';
        $this->assertTrue(RangeEvidence::shown('date', '2026-11-02', '', $ld, true, 'date', true));
        $this->assertFalse(RangeEvidence::shown('date', '2026-11-12', '', $ld, true, 'date', true));
        $this->assertFalse(RangeEvidence::shown('date', '2026-11-14', '', '<h1>Lagoon plan</h1><p>Retrieved 14 November 2026</p>', true, 'date', true), 'a retrieval date is never the entity\'s');
        $types = ['headline' => 'string', 'date' => 'date'];
        $this->assertSame(['date'], RangeEvidence::untracedDates(['date' => '2026-11-05'], $types, '', $page, true));
        $this->assertSame([], RangeEvidence::untracedDates(['date' => '2026-11-05'], $types, '', $page, true, ['date']));
    }

    public function test_numbers_and_years_are_shown_in_their_written_forms(): void
    {
        $this->assertTrue(RangeEvidence::shown('number', '45.7K', 'Kitchen Lab', '<p>Kitchen Lab · 45.7K subscribers</p>'));
        $this->assertTrue(RangeEvidence::shown('number', '45700', 'Kitchen Lab', '<p>Kitchen Lab · 45.7K subscribers</p>'));
        $this->assertTrue(RangeEvidence::shown('number', '2021', 'An older paper', '<li>An older paper. J. Doe. Energy Lett. (2021)</li>'));
        $this->assertFalse(RangeEvidence::shown('number', '2021', 'An older paper', '<li>An older paper. J. Doe. Energy Lett.</li>'));
    }

    public function test_the_date_values_a_page_does_not_show_as_its_entitys_are_named(): void
    {
        $types = ['name' => 'string', 'starts' => 'date', 'ends' => 'date', 'city' => 'string'];
        $page = '<p>Updated 14 Nov 2026</p>' . str_repeat('<p>Other things.</p>', 80) . '<h2>Data Week</h2><p>Starts 3 May 2027, Lisbon</p>';
        $this->assertSame(['ends'], RangeEvidence::untracedDates(['name' => 'Data Week', 'starts' => '2027-05-03', 'ends' => '2026-11-14', 'city' => 'Lisbon'], $types, 'Data Week', $page));
        $this->assertSame([], RangeEvidence::untracedDates(['starts' => '2027-05-03'], $types, 'Data Week', null), 'no page: nothing to say');
    }

    public function test_a_count_is_shown_only_with_the_word_for_what_it_counts(): void
    {
        // A video card shows its views next to its channel's name: no subscriber count.
        $card = '<li>Investing For Beginners in 75 Minutes Mark Tilbury 768K • 1mo ago</li>';
        $this->assertFalse(RangeEvidence::shown('number', '768K', 'Mark Tilbury', $card, false, 'subscriber_count'));
        $this->assertTrue(RangeEvidence::shown('number', '768K', 'Mark Tilbury', $card), 'no column named: any number shown counts, as before');
        $this->assertTrue(RangeEvidence::shown('number', '2.1M', 'Alpha Money', '<p>Alpha Money. @alpha. 2.1M subscribers • 1.1K videos</p>', false, 'subscriber_count'));
        $this->assertTrue(RangeEvidence::shown('number', '2026', 'A paper', '<p>A paper (2026)</p>', false, 'year'), 'a year is no count');
        $this->assertSame(['subscriber'], RangeEvidence::countedWords('subscriber_count'));
        $this->assertSame(['reviews'], RangeEvidence::countedWords('number_of_reviews'));
        $this->assertSame([], RangeEvidence::countedWords('price'));
        $this->assertTrue(RangeEvidence::shown('phone', '0522 33 44 55', 'Alpha Dental', '<p>Alpha Dental 0522 33 44 55</p>', false, 'phone_number'), 'a phone number is no count');
    }
}
