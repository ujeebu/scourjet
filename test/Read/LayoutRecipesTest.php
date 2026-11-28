<?php
namespace Test\Read;

use App\Lib\Harvester\Knowledge\RulesStore;
use App\Lib\Harvester\Read\LayoutRecipes;
use PHPUnit\Framework\TestCase;

/** A layout's detail pages are read by its learned recipe once the reading LLM read its first pages; spot checks keep it honest. */
final class LayoutRecipesTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'dentist_name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'phone_number', 'type' => 'phone', 'role' => 'contact'],
    ];

    private static function page(string $name, string $phone): string
    {
        return "<html><body><nav><a href=\"/\">Home</a></nav><div class=\"card\"><h1>{$name}</h1>"
            . "<p class=\"about\">" . str_repeat('A dental practice with a long history of care. ', 20) . "</p>"
            . "<span class=\"tel\">{$phone}</span></div></body></html>";
    }

    private static function url(int $i): string
    {
        return "https://www.dir.test/dentist/rabat/practice-{$i}";
    }

    /** @return array{0: string, 1: string, 2: list<array<string,string>>} url, html, what the LLM read */
    private static function read(int $i, ?string $name = null, ?string $phone = null): array
    {
        $name ??= "Dr Name{$i} Surname";
        $phone ??= sprintf('05 37 %02d %02d %02d', $i, $i + 1, $i + 2);
        return [self::url($i), self::page($name, $phone), [['dentist_name' => $name, 'phone_number' => $phone]]];
    }

    private function learned(RulesStore $store, int $spotEvery = 10): LayoutRecipes
    {
        $r = new LayoutRecipes($store, 3, $spotEvery, 3, static fn(): int => 1000);
        foreach ([1, 2, 3] as $i) {
            [$url, $html, $entries] = self::read($i);
            $this->assertNull($r->read($url, $html, self::SCHEMA, 'record'), 'no recipe yet: the LLM reads the page');
            $r->observe($url, $html, self::SCHEMA, 'record', $entries);
        }
        return $r;
    }

    public function test_the_first_pages_the_llm_read_teach_a_recipe_that_reads_the_next_page_with_no_llm_call(): void
    {
        $store = new RulesStore(null);
        $r = $this->learned($store);

        $this->assertNotNull($store->recipe('dir.test', '/dentist/rabat/{slug}', 'record', 1000), 'kept per host and layout');
        [$url, $html] = self::read(4);
        $this->assertSame([['dentist_name' => 'Dr Name4 Surname', 'phone_number' => '05 37 04 05 06']], $r->read($url, $html, self::SCHEMA, 'record'));
        $this->assertSame(1, $r->stats()['recipe_reads']);
        $this->assertSame(1, $r->stats()['induced']);
    }

    public function test_every_kth_recipe_page_is_read_by_the_llm_too_and_an_agreeing_check_keeps_the_recipe(): void
    {
        $store = new RulesStore(null);
        $r = $this->learned($store, 2);
        [$u4, $h4] = self::read(4);
        $this->assertNotNull($r->read($u4, $h4, self::SCHEMA, 'record'));

        [$u5, $h5, $e5] = self::read(5);
        $this->assertNull($r->read($u5, $h5, self::SCHEMA, 'record'), 'the 2nd recipe page is a spot check: the LLM reads it');
        $r->observe($u5, $h5, self::SCHEMA, 'record', $e5);

        $meta = $store->recipe('dir.test', '/dentist/rabat/{slug}', 'record', 1000)['meta'];
        $this->assertSame(1, $meta['checks']);
        $this->assertSame(1, $meta['agreed']);
        $this->assertSame(['spot_checks' => 1, 'agreed' => 1, 'mismatched' => 0, 'recipe_values' => 2, 'recipe_values_agreeing' => 2],
            array_intersect_key($r->stats(), array_flip(['spot_checks', 'agreed', 'mismatched', 'recipe_values', 'recipe_values_agreeing'])));
    }

    public function test_a_spot_check_that_disagrees_drops_the_recipe_and_the_layout_goes_back_to_the_llm(): void
    {
        $store = new RulesStore(null);
        $r = $this->learned($store, 1);
        [$u4, $h4] = self::read(4);
        $this->assertNull($r->read($u4, $h4, self::SCHEMA, 'record'));
        $r->observe($u4, $h4, self::SCHEMA, 'record', [['dentist_name' => 'Dr Name4 Surname', 'phone_number' => '0661000000']]);

        $this->assertNull($store->recipe('dir.test', '/dentist/rabat/{slug}', 'record', 1000));
        [$u6, $h6] = self::read(6);
        $this->assertNull($r->read($u6, $h6, self::SCHEMA, 'record'));
        $this->assertSame(1, $r->stats()['mismatched']);
    }

    public function test_a_recipe_is_not_used_for_a_search_that_wants_a_field_it_does_not_know(): void
    {
        $store = new RulesStore(null);
        $r = $this->learned($store);
        [$url, $html] = self::read(4);
        $schema = [...self::SCHEMA, ['name' => 'email', 'type' => 'email', 'role' => 'contact']];

        $this->assertNull($r->read($url, $html, $schema, 'record'));
    }

    public function test_a_value_the_page_does_not_show_never_teaches_a_recipe(): void
    {
        $store = new RulesStore(null);
        $r = new LayoutRecipes($store, 3, 10, 3, static fn(): int => 1000);
        foreach ([1, 2, 3] as $i) {
            [$url, $html, $entries] = self::read($i);
            if ($i === 2) {
                $entries[0]['phone_number'] = '0699887766';   // not on the page
            }
            $r->observe($url, $html, self::SCHEMA, 'record', $entries);
        }
        $this->assertNull($store->recipe('dir.test', '/dentist/rabat/{slug}', 'record', 1000), 'only two pages had traced values');
    }

    public function test_listing_pages_are_left_to_the_llm(): void
    {
        $store = new RulesStore(null);
        $r = new LayoutRecipes($store, 3, 10, 3, static fn(): int => 1000);
        foreach ([1, 2, 3] as $i) {
            [$url, $html, $entries] = self::read($i);
            $r->observe($url, $html, self::SCHEMA, 'listing', $entries);
        }
        [$url, $html] = self::read(4);
        $this->assertNull($r->read($url, $html, self::SCHEMA, 'listing'));
        $this->assertSame([], $store->hostFacts());
        $this->assertNull($store->recipe('dir.test', '/dentist/rabat/{slug}', 'listing', 1000));
    }

    public function test_only_pages_the_llm_read_as_exactly_one_entry_teach_a_recipe(): void
    {
        $store = new RulesStore(null);
        $r = new LayoutRecipes($store, 3, 10, 3, static fn(): int => 1000);
        foreach ([1, 2, 3] as $i) {
            [$url, $html, $entries] = self::read($i);
            $entries[] = ['dentist_name' => 'Dr Other Entry', 'phone_number' => '0600000000'];   // two entries: not one record
            $r->observe($url, $html, self::SCHEMA, 'record', $entries);
        }
        $this->assertNull($store->recipe('dir.test', '/dentist/rabat/{slug}', 'record', 1000));
        $this->assertSame(0, $r->stats()['induced']);
    }

    public function test_a_spot_check_slot_is_not_spent_on_a_page_the_recipe_cannot_read(): void
    {
        $store = new RulesStore(null);
        $r = $this->learned($store, 1);
        $other = '<html><body><section class="other"><h2>Another template</h2></section></body></html>';
        $this->assertNull($r->read(self::url(4), $other, self::SCHEMA, 'record'), 'another skeleton: the LLM reads it, no check');
        [$u5, $h5, $e5] = self::read(5);
        $this->assertNull($r->read($u5, $h5, self::SCHEMA, 'record'), 'the next readable page is the spot check');
        $r->observe($u5, $h5, self::SCHEMA, 'record', $e5);
        $this->assertSame(1, $r->stats()['spot_checks']);
    }

    public function test_a_failed_spot_check_hands_over_every_page_read_since_the_last_agreeing_check_to_be_flagged(): void
    {
        $store = new RulesStore(null);
        $flagged = [];
        $r = new LayoutRecipes($store, 3, 3, 3, static fn(): int => 1000, 30, static function (string $host, array $urls) use (&$flagged): void {
            $flagged[$host] = $urls;
        });
        foreach ([1, 2, 3] as $i) {
            [$url, $html, $entries] = self::read($i);
            $r->observe($url, $html, self::SCHEMA, 'record', $entries);
        }
        foreach ([4, 5] as $i) {
            [$u, $h] = self::read($i);
            $this->assertNotNull($r->read($u, $h, self::SCHEMA, 'record'));
        }
        [$u6, $h6] = self::read(6);
        $this->assertNull($r->read($u6, $h6, self::SCHEMA, 'record'), 'the 3rd recipe page is a spot check');
        $r->observe($u6, $h6, self::SCHEMA, 'record', [['dentist_name' => 'Dr Name6 Surname', 'phone_number' => '0661000000']]);

        $this->assertSame(['dir.test' => [self::url(4), self::url(5), self::url(6)]], $flagged);
        $this->assertNull($store->recipe('dir.test', '/dentist/rabat/{slug}', 'record', 1000));
    }

    public function test_a_spot_check_the_llm_could_not_read_is_forgotten(): void
    {
        $store = new RulesStore(null);
        $r = $this->learned($store, 1);
        [$u4, $h4] = self::read(4);
        $this->assertNull($r->read($u4, $h4, self::SCHEMA, 'record'));
        $r->abandon($u4);   // the LLM read failed
        $r->observe($u4, $h4, self::SCHEMA, 'record', self::read(4)[2]);
        $this->assertSame(0, $r->stats()['spot_checks'], 'no comparison with a read that did not happen');
    }

    public function test_recipe_reads_are_written_to_the_store_in_batches(): void
    {
        $store = new RulesStore(null);
        $r = $this->learned($store);
        foreach ([4, 5] as $i) {
            [$u, $h] = self::read($i);
            $r->read($u, $h, self::SCHEMA, 'record');
        }
        $this->assertNull($store->recipeReadOf('dir.test', self::url(4)), 'not written page by page');
        $r->flush();
        $this->assertSame('/dentist/rabat/{slug}', $store->recipeReadOf('dir.test', self::url(4))['layout']);
        $this->assertSame(2, $store->recipe('dir.test', '/dentist/rabat/{slug}', 'record', 1000)['meta']['uses']);
    }

    public function test_the_pages_kept_to_learn_from_are_bounded_by_their_size_the_latest_layouts_kept(): void
    {
        $store = new RulesStore(null);
        $r = new LayoutRecipes($store, 3, 10, 3, static fn(): int => 1000);
        $big = static fn(string $name, string $phone): string => str_replace('</body>', '<p>' . str_repeat('Long page text to read through. ', 20_000) . '</p></body>', self::page($name, $phone));
        $letters = static fn(int $n): string => 'city' . chr(97 + intdiv($n, 26)) . chr(97 + $n % 26);
        for ($l = 0; $l < 40; $l++) {
            foreach ([1, 2] as $i) {
                $name = "Dr Name{$i} Surname";
                $phone = sprintf('05 37 %02d %02d %02d', $i, $l, $i + 2);
                $r->observe("https://www.dir.test/dentist/{$letters($l)}/practice-{$i}", $big($name, $phone), self::SCHEMA, 'record', [['dentist_name' => $name, 'phone_number' => $phone]]);
            }
            $this->assertLessThanOrEqual(LayoutRecipes::MAX_EXAMPLE_BYTES, $r->exampleBytes(), 'pages kept to learn from stay within their budget');
        }
        // The latest layout still has its two pages: its third teaches the recipe.
        $phone = sprintf('05 37 %02d %02d %02d', 3, 39, 5);
        $r->observe("https://www.dir.test/dentist/{$letters(39)}/practice-3", $big('Dr Name3 Surname', $phone), self::SCHEMA, 'record', [['dentist_name' => 'Dr Name3 Surname', 'phone_number' => $phone]]);
        $this->assertSame(1, $r->stats()['induced']);
    }
}
