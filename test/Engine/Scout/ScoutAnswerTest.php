<?php

declare(strict_types=1);

namespace App\Test\Engine\Scout;

use App\Lib\Engine\Scout\{LiveScoutSource, ScoutAnswer, ScoutRow, WebSearchModel};
use App\Lib\Harvester\Domain\Dataset;
use PHPUnit\Framework\TestCase;

/** A first answer read from a head-to-head run's stored rows, or from a live model's JSON: its rows, cited pages and sites. */
final class ScoutAnswerTest extends TestCase
{
    public function test_a_stored_answer_gives_its_rows_with_their_pages_and_values_pages(): void
    {
        $a = ScoutAnswer::fromStoredSearch(ScoutFixture::teaShops(), 'chatgpt in run x', true);
        $this->assertCount(6, $a->rows);
        $this->assertTrue($a->searched);
        $first = $a->rows[0];
        $this->assertSame(['Shop' => 'Gruener Teeladen', 'Website' => 'https://teeladen.example/', 'City' => 'Hanau', 'Price' => '5.29'], $first->values);
        $this->assertSame('https://www.teeladen.example/gruener-tee', $first->page);
        $this->assertSame(['City' => ['https://teeladen.example/impressum']], $first->valueSources);
        $this->assertSame('Gruener Teeladen', $first->name());
    }

    public function test_a_rows_name_is_its_first_text_value_never_a_rank_a_price_or_an_address(): void
    {
        $this->assertSame('Noma', (new ScoutRow(['Rank' => '1', 'Restaurant' => 'Noma', 'City' => 'Copenhagen'], ''))->name());
        $this->assertSame('Shop One', (new ScoutRow(['Website' => 'https://shop.example/', 'Name' => 'Shop One'], ''))->name());
        $this->assertSame('Shop Two', (new ScoutRow(['Website' => 'shop.example/tea', 'Name' => 'Shop Two'], ''))->name());
        $this->assertSame('', (new ScoutRow(['Rank' => '2', 'Price' => '4.90'], ''))->name());
    }

    public function test_its_pages_are_each_cited_page_once_the_pages_most_rows_cite_first(): void
    {
        $a = ScoutAnswer::fromStoredSearch(ScoutFixture::teaShops(), 'x', true);
        $pages = $a->pages();
        $this->assertSame(['url' => 'https://list.example/best-tea-shops', 'rows' => ['Das Sylter Teehaus', 'Tee Kontor Kiel']], $pages[0], 'a page two rows cite: read once, first');
        $this->assertSame(['https://list.example/best-tea-shops', 'https://www.teeladen.example/gruener-tee', 'https://hamburg.example/shop/gruener-tee', 'https://herzberg.example/'],
            array_column($pages, 'url'), 'then in the order cited; a row with no page is no candidate');
        $hosts = $a->hosts();
        $this->assertSame(['list.example', 'teeladen.example', 'hamburg.example', 'herzberg.example'], array_keys($hosts), 'by bare host, the most rows first');
        $this->assertSame(2, $hosts['list.example']['rows']);
    }

    public function test_its_cited_addresses_are_its_rows_pages_and_its_values_pages_by_one_key(): void
    {
        $a = ScoutAnswer::fromStoredSearch(ScoutFixture::teaShops(), 'x', true);
        $this->assertContains('https://teeladen.example/impressum', $a->citations());
        $keys = $a->citedKeys();
        $this->assertArrayHasKey(ScoutAnswer::pageKey('http://teeladen.example/gruener-tee/'), $keys, 'www, the scheme and a closing slash aside');
        $this->assertArrayHasKey(ScoutAnswer::pageKey('https://TEELADEN.example/impressum#top'), $keys, 'case of the host and a fragment aside');
        $this->assertArrayNotHasKey(ScoutAnswer::pageKey('https://teeladen.example/other'), $keys);
        $this->assertSame('https://list.example/a?b=1', ScoutAnswer::pageKey('http://www.LIST.example/a/?b=1'));
    }

    public function test_the_plan_keeps_its_cited_pages_with_their_rows_capped_the_rows_left_out_counted(): void
    {
        $a = ScoutAnswer::fromStoredSearch(ScoutFixture::teaShops(), 'chatgpt in run x', true);
        $body = $a->toBody(2);
        $this->assertSame(['from' => 'chatgpt in run x', 'searched' => true, 'rows' => 6], array_intersect_key($body, ['from' => 1, 'searched' => 1, 'rows' => 1]));
        $this->assertSame(['https://list.example/best-tea-shops', 'https://www.teeladen.example/gruener-tee'], array_column($body['pages'], 'url'));
        $this->assertSame(2, $body['rows_left_out'], 'the two rows of the pages past the cap');
        $this->assertArrayNotHasKey('rows_left_out', $a->toBody(60));
    }

    public function test_a_live_answer_is_its_json_rows_read_by_rules_and_none_when_it_has_no_row(): void
    {
        $model = new class implements WebSearchModel {
            public array $asked = [];
            public ?string $reply = null;
            public function answer(string $prompt): ?string { $this->asked[] = $prompt; return $this->reply; }
            public function name(): string { return 'a cheap model with web search'; }
            public function searches(): bool { return true; }
        };
        $d = Dataset::fromArray(['id' => 'ds1', 'workspaceId' => 'w', 'name' => 'x', 'templateKey' => 'custom', 'objective' => ScoutFixture::REQUEST, 'providers' => [],
            'dedupKey' => [], 'output' => [], 'status' => \App\Lib\Harvester\Domain\DatasetStatus::cases()[0]->value, 'stats' => [],
            'schema' => [['name' => 'Shop'], ['name' => 'City']], 'sources' => [], 'budget' => ['max_rows' => 25]]);
        $model->reply = "Here it is:\n```json\n[{\"Shop\": \"Shop One\", \"City\": \"Kiel\", \"source_url\": \"https://one.example/tea\", \"value_sources\": {\"City\": \"https://one.example/contact\"}},"
            . " {\"Shop\": \"\", \"City\": \"\", \"source_url\": \"\"}]\n```";
        $a = (new LiveScoutSource($model))->answer($d);
        $this->assertNotNull($a);
        $this->assertSame('a cheap model with web search', $a->from);
        $this->assertCount(1, $a->rows, 'a row with no value is none');
        $this->assertSame(['Shop' => 'Shop One', 'City' => 'Kiel'], $a->rows[0]->values);
        $this->assertSame('https://one.example/tea', $a->rows[0]->page);
        $this->assertSame(['City' => ['https://one.example/contact']], $a->rows[0]->valueSources);
        $this->assertStringContainsString('Request: ' . ScoutFixture::REQUEST, $model->asked[0]);
        $this->assertStringContainsString('up to 25', $model->asked[0], "the search's row target");
        $this->assertStringContainsString('Columns: "Shop", "City"', $model->asked[0]);

        $model->reply = 'I could not find any.';
        $this->assertNull((new LiveScoutSource($model))->answer($d));
        $model->reply = null;
        $this->assertNull((new LiveScoutSource($model))->answer($d));
    }
}
