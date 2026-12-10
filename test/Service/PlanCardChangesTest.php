<?php
namespace App\Test\Service;

use App\Lib\Harvester\Service\PlanCard;
use App\Lib\Harvester\Steering\ChangeReading;
use PHPUnit\Framework\TestCase;

/**
 * PlanCard::changes (preflight C18): each line that differs between two cards, in words, in the card's order (Request, One row,
 * Columns, Where, How many, Sites, Searches, Keep); the request's lines from a reading's conditions; Sites without what the
 * searches say; Keep without the rules that only restate a changed line.
 */
final class PlanCardChangesTest extends TestCase
{
    /** A card as build() makes it, $over its parts changed. */
    private static function card(array $over = []): array
    {
        return array_replace([
            'planId' => 'p1', 'request' => 'Dentists in Casablanca', 'row' => ['kind' => 'dentist', 'criteria' => '', 'reading' => false],
            'columns' => [['name' => 'name', 'label' => 'Name', 'required' => true], ['name' => 'phone_number', 'label' => 'Phone number', 'required' => false]],
            'where' => 'Casablanca', 'rows' => 200,
            'sites' => [['label' => 'web search', 'kind' => 'web', 'value' => '', 'removable' => false], ['label' => 'pagesjaunes.ma', 'kind' => 'site_query', 'value' => 'pagesjaunes.ma', 'removable' => true],
                ['label' => 'dabadoc.com', 'kind' => 'seed', 'value' => 'https://www.dabadoc.com/ma', 'removable' => true]],
            'searches' => ['dentists casablanca', 'site:pagesjaunes.ma dentiste'],
            'keep' => [['text' => 'Each row is one dentist', 'kind' => 'row', 'value' => ''], ['text' => 'Only in Casablanca', 'kind' => 'where', 'value' => ''],
                ['text' => 'Only rows that have name', 'kind' => 'required', 'value' => 'name']],
        ], $over);
    }

    public function test_the_same_card_has_no_changes(): void
    {
        $this->assertSame([], PlanCard::changes(self::card(), self::card()));
    }

    public function test_every_line_in_the_cards_order_and_keep_without_what_other_lines_say(): void
    {
        $after = self::card([
            'request' => 'Dental clinics in Maarif', 'row' => ['kind' => 'dental clinic', 'criteria' => 'Open on Saturdays', 'reading' => true],
            'columns' => [['name' => 'phone_number', 'label' => 'Phone number', 'required' => false], ['name' => 'Opening hours', 'label' => 'Opening hours', 'required' => true]],
            'where' => '', 'rows' => 1,
            // Only web search: the site: search went with its search, and the seed went
            'sites' => [['label' => 'web search', 'kind' => 'web', 'value' => '', 'removable' => false], ['label' => 'jobs.example search', 'kind' => 'site_search', 'value' => 'jobs.example', 'removable' => true]],
            'searches' => ['dentists maarif'],
            'keep' => [['text' => 'Each row is one dental clinic: open on saturdays', 'kind' => 'row', 'value' => ''],
                ['text' => 'Only rows that have opening hours', 'kind' => 'required', 'value' => 'Opening hours'], ['text' => 'Not rows whose name is "Chain"', 'kind' => 'exclude', 'value' => '0']],
        ]);

        $c = PlanCard::changes(self::card(), $after);

        $this->assertSame(['request', 'row', 'columns', 'where', 'rows', 'sites', 'searches', 'keep'], array_column($c, 'key'));
        $this->assertSame(['Request', 'One row', 'Columns', 'Where', 'How many', 'Sites', 'Searches', 'Keep'], array_column($c, 'what'));
        $by = array_column($c, null, 'key');
        $this->assertSame(['Dentists in Casablanca', 'Dental clinics in Maarif'], [$by['request']['from'], $by['request']['to']]);
        $this->assertSame(['dentist', 'dental clinic: open on Saturdays'], [$by['row']['from'], $by['row']['to']]);
        $this->assertSame(['', 'Opening hours added, Name removed'], [$by['columns']['from'], $by['columns']['to']]);
        $this->assertSame(['Casablanca', 'Anywhere'], [$by['where']['from'], $by['where']['to']]);
        $this->assertSame(['Up to 200 rows', 'Up to 1 row'], [$by['rows']['from'], $by['rows']['to']]);
        $this->assertSame('jobs.example search added; dabadoc.com removed', $by['sites']['to'], 'the site: search\'s site is the searches\' to say');
        $this->assertSame(['2 searches replaced by 1', ['Removed: dentists casablanca', 'Removed: site:pagesjaunes.ma dentiste', 'Added: dentists maarif']],
            [$by['searches']['to'], $by['searches']['detail']]);
        // The row, the place and the required columns added or removed are their own lines: Keep says only the rule that is new.
        $this->assertSame(['Every row it finds', 'Not rows whose name is "Chain"'], [$by['keep']['from'], $by['keep']['to']]);
        foreach ($c as $line) { $this->assertSame(['key', 'what', 'from', 'to', 'detail'], array_keys($line)); }
    }

    public function test_a_readings_conditions_are_the_request_lines(): void
    {
        $r = ChangeReading::fromArray(['request' => ['changed' => true, 'after' => 'Remote PHP jobs'],
            'conditions' => [['what' => 'Nationality', 'before' => 'Canada or Morocco', 'after' => 'any country'], ['what' => 'Degree', 'before' => "master's", 'after' => 'any']]]);

        $c = PlanCard::changes(self::card(), self::card(['request' => 'Remote PHP jobs']), $r);

        $this->assertSame([['request', 'Nationality', 'Canada or Morocco', 'any country'], ['request', 'Degree', "master's", 'any']],
            array_map(static fn(array $l): array => [$l['key'], $l['what'], $l['from'], $l['to']], $c));
        $this->assertSame([['key' => 'request', 'what' => 'Request', 'from' => 'Dentists in Casablanca', 'to' => 'Remote PHP jobs', 'detail' => []]],
            PlanCard::changes(self::card(), self::card(['request' => 'Remote PHP jobs']), ChangeReading::fromArray([])), 'no conditions: the request itself');
    }

    public function test_searches_and_columns_say_only_what_they_did(): void
    {
        $c = PlanCard::changes(self::card(), self::card(['searches' => ['dentists casablanca']]));
        $this->assertSame([['searches', '1 removed', ['Removed: site:pagesjaunes.ma dentiste']]], array_map(static fn(array $l): array => [$l['key'], $l['to'], $l['detail']], $c),
            'the site: search\'s site is no Sites line of its own');
        $this->assertSame('2 added', PlanCard::changes(self::card(), self::card(['searches' => [...self::card()['searches'], 'a', 'b']]))[0]['to']);
        $this->assertSame('1 search replaced by 2', PlanCard::changes(self::card(), self::card(['searches' => ['dentists casablanca', 'a', 'b']]))[0]['to']);
        $this->assertSame('Order changed', PlanCard::changes(self::card(), self::card(['columns' => array_reverse(self::card()['columns'])]))[0]['to']);
        $this->assertSame(['Up to 200 rows', 'No limit'], array_slice(array_values(PlanCard::changes(self::card(), self::card(['rows' => 0]))[0]), 2, 2));
    }

    public function test_keep_says_a_rule_that_changed_beside_a_changed_place(): void
    {
        $after = self::card(['where' => 'Maarif', 'keep' => [['text' => 'Each row is one dentist', 'kind' => 'row', 'value' => ''], ['text' => 'Only in Maarif', 'kind' => 'where', 'value' => ''],
            ['text' => 'Only rows that have name', 'kind' => 'required', 'value' => 'name'], ['text' => 'Not rows whose name has "lab"', 'kind' => 'exclude', 'value' => '0']]]);

        $c = PlanCard::changes(self::card(), $after);

        $this->assertSame(['Where', 'Keep'], array_column($c, 'what'));
        $this->assertSame(['Each row is one dentist; Only rows that have name', 'Each row is one dentist; Only rows that have name; Not rows whose name has "lab"'], [$c[1]['from'], $c[1]['to']]);
    }
}
