<?php
namespace Test\Read;

use App\Lib\Harvester\Read\SelectorRecipe;
use PHPUnit\Framework\TestCase;

/**
 * Rules induced from what the reading LLM read on a layout's first pages, and read back with no
 * LLM: anchored in the entity's own block, never a value from elsewhere on the page.
 */
final class SelectorRecipeTest extends TestCase
{
    private const TYPES = ['name' => 'string', 'phone' => 'phone', 'email' => 'email', 'city' => 'string'];

    /**
     * A detail page: the site's nav (its own phone), the entity's card, and a sidebar of other
     * entities written with the same markup as the card.
     *
     * @param list<string> $cards extra cards (a page of several entities)
     */
    private static function page(string $name, ?string $phone, ?string $email, string $city, array $cards = [], string $extra = ''): string
    {
        $card = static fn(string $n, ?string $p, ?string $e, string $c): string => "<div class=\"card\"><h1>{$n}</h1><ul class=\"info\"><li>Dentist</li><li>{$c}</li></ul>"
            . '<div class="contact">' . ($p !== null ? "<span class=\"tel\">{$p}</span>" : '') . ($e !== null ? "<a class=\"mail\" href=\"mailto:{$e}\">Write to us</a>" : '') . '</div></div>';
        return "<html><head><title>{$name} | Site</title></head><body><nav class=\"top\"><span class=\"tel\">05 00 00 00 00</span></nav>"
            . '<main class="content">' . $card($name, $phone, $email, $city) . implode('', array_map(static fn(string $n): string => $card($n, '05 99 99 99 99', null, 'Rabat'), $cards)) . $extra . '</main>'
            . '<aside class="side"><h3>Other dentists</h3><div class="mini"><h4>Dr Someone Else</h4><span class="tel">06 11 22 33 44</span></div></aside>'
            . '<footer><p>Call us: <span class="tel">05 00 00 00 01</span></p></footer></body></html>';
    }

    /** @return list<array{html: string, values: array<string,string>}> */
    private static function training(): array
    {
        return [
            ['html' => self::page('Dr Amina Benali', '05 22 33 44 55', 'amina@a.test', 'Rabat'), 'values' => ['name' => 'Dr Amina Benali', 'phone' => '+212522334455', 'email' => 'amina@a.test', 'city' => 'Rabat']],
            ['html' => self::page('Dr Karim Idrissi', '05 37 11 22 33', null, 'Fes'), 'values' => ['name' => 'Dr. Karim Idrissi', 'phone' => '0537112233', 'city' => 'Fes']],
            ['html' => self::page('Cabinet Nour', '06 61 00 11 22', 'nour@b.test', 'Casablanca'), 'values' => ['name' => 'Cabinet Nour', 'phone' => '0661001122', 'email' => 'nour@b.test', 'city' => 'Casablanca']],
        ];
    }

    public function test_rules_are_anchored_in_the_entitys_block_and_never_match_the_nav_sidebar_or_footer(): void
    {
        $recipe = SelectorRecipe::induce(self::training(), self::TYPES);

        $this->assertNotNull($recipe);
        $this->assertSame('div.card', $recipe['block']);
        $this->assertSame('div.card > h1', $recipe['rules']['name']['selector'], 'an anchored selector before a bare tag');
        $this->assertNotSame('span.tel', $recipe['rules']['phone']['selector'], 'span.tel also matches the nav, the sidebar and the footer');
        $this->assertSame('div.card span', $recipe['rules']['phone']['selector'], 'anchored by the card');
        $this->assertSame('div.contact>span.tel', $recipe['rules']['phone']['path']);
        $this->assertSame('href', $recipe['rules']['email']['attribute']);
        $this->assertStringContainsString('li:nth-of-type(2)', $recipe['rules']['city']['selector']);
        $this->assertSame([], $recipe['empty']);
        $this->assertNotSame('', $recipe['fingerprint']);
    }

    public function test_the_recipe_reads_a_later_page_of_the_layout(): void
    {
        $recipe = SelectorRecipe::induce(self::training(), self::TYPES);

        $out = SelectorRecipe::apply($recipe, self::page('Dr Sara Alaoui', '05 24 99 88 77', null, 'Marrakech'), self::TYPES);

        $this->assertSame(['name' => 'Dr Sara Alaoui', 'phone' => '05 24 99 88 77', 'city' => 'Marrakech'], $out);
    }

    public function test_a_field_missing_from_the_entitys_block_is_empty_never_a_sidebar_neighbours_value(): void
    {
        $recipe = SelectorRecipe::induce(self::training(), self::TYPES);
        // The entity shows no phone; the sidebar's neighbour does, in the same markup.
        $page = self::page('Dr Sara Alaoui', null, null, 'Marrakech');

        $out = SelectorRecipe::apply($recipe, $page, self::TYPES);

        $this->assertSame(['name' => 'Dr Sara Alaoui', 'city' => 'Marrakech'], $out, 'the phone is empty: the LLM path is never handed a neighbour\'s value');
    }

    public function test_a_page_of_several_entities_is_not_read_with_a_record_recipe(): void
    {
        $recipe = SelectorRecipe::induce(self::training(), self::TYPES);

        $this->assertNull(SelectorRecipe::apply($recipe, self::page('Dr Sara Alaoui', '05 24 99 88 77', null, 'Marrakech', ['Dr Other One']), self::TYPES),
            'two entity blocks: the page is not one record');

        $pages = self::training();
        $pages[1]['html'] = self::page('Dr Karim Idrissi', '05 37 11 22 33', null, 'Fes', ['Dr Other One']);
        $this->assertNull(SelectorRecipe::induce($pages, self::TYPES), 'nor learned from');
    }

    public function test_two_templates_under_one_layout_key_never_share_a_recipe(): void
    {
        $other = '<html><body><div class="profile-v2"><header class="hero"><h1>Dr Sara Alaoui</h1></header><section class="facts"><div class="contact"><span class="tel">05 24 99 88 77</span></div></section>'
            . '<div class="card"><h1>Dr Sara Alaoui</h1><ul class="info"><li>Dentist</li><li>Marrakech</li></ul><div class="contact"><span class="tel">05 24 99 88 77</span></div></div></div></body></html>';
        $recipe = SelectorRecipe::induce(self::training(), self::TYPES);

        $this->assertNull(SelectorRecipe::apply($recipe, $other, self::TYPES), 'another page skeleton: the recipe declines it');

        $pages = self::training();
        $pages[2]['html'] = $other;
        $pages[2]['values'] = ['name' => 'Dr Sara Alaoui', 'phone' => '0524998877', 'city' => 'Marrakech'];
        $this->assertNull(SelectorRecipe::induce($pages, self::TYPES), 'training pages of two skeletons teach nothing');
    }

    public function test_a_bare_tag_is_taken_only_when_nothing_anchored_reproduces_and_no_anchored_block_means_no_recipe(): void
    {
        $bare = static fn(string $n, string $p): string => "<html><body><div><h1>{$n}</h1><p>{$p}</p></div></body></html>";
        $pages = [];
        foreach ([['Dr A Alami', '05 22 33 44 55'], ['Dr B Bennani', '05 22 33 44 66'], ['Dr C Chraibi', '05 22 33 44 77']] as [$n, $p]) {
            $pages[] = ['html' => $bare($n, $p), 'values' => ['name' => $n, 'phone' => $p]];
        }
        $this->assertNull(SelectorRecipe::induce($pages, ['name' => 'string', 'phone' => 'phone']), 'no class, id, itemprop or data attribute to anchor the entity\'s block');

        $anchored = static fn(string $n, string $p): string => "<html><body><div data-entity=\"doctor\"><h1>{$n}</h1><p>{$p}</p></div></body></html>";
        foreach ($pages as $i => &$page) {
            $page['html'] = $anchored($page['values']['name'], $page['values']['phone']);
        }
        unset($page);
        $recipe = SelectorRecipe::induce($pages, ['name' => 'string', 'phone' => 'phone']);
        $this->assertSame('div[data-entity="doctor"]', $recipe['block']);
        $this->assertSame('div[data-entity="doctor"] > h1', $recipe['rules']['name']['selector']);
    }

    public function test_a_value_no_rule_reproduces_on_every_page_rejects_the_recipe(): void
    {
        $pages = self::training();
        $pages[1]['values']['name'] = 'Karim Idrissi, dental surgeon';   // the LLM's own wording, on no element

        $this->assertNull(SelectorRecipe::induce($pages, self::TYPES), 'a recipe must reproduce every value the LLM read');
    }

    public function test_a_rule_that_gives_a_value_where_the_llm_read_none_is_not_accepted(): void
    {
        $pages = self::training();
        unset($pages[0]['values']['city']);   // the LLM left the city out on page 1; every page shows one in the same place

        $this->assertNull(SelectorRecipe::induce($pages, self::TYPES), 'no extra values: a rule must give nothing where the LLM read nothing');
    }

    public function test_a_field_the_llm_never_read_on_the_layout_is_kept_as_empty(): void
    {
        $pages = self::training();
        foreach ($pages as &$p) { unset($p['values']['city']); }
        unset($p);
        $types = self::TYPES + ['website' => 'url'];

        $recipe = SelectorRecipe::induce($pages, $types);

        $this->assertNotNull($recipe);
        $this->assertEqualsCanonicalizing(['city', 'website'], $recipe['empty']);
        $this->assertArrayNotHasKey('city', $recipe['rules']);
    }

    public function test_a_value_given_only_by_the_entitys_structured_data_is_read_by_its_path_there(): void
    {
        $page = static fn(string $name, ?string $phone, array $more = []): string => '<html><head><script type="application/ld+json">'
            . json_encode(['@context' => 'https://schema.org', '@graph' => [
                ['@type' => 'WebSite', 'name' => 'Directory', 'telephone' => '+212500000000'],
                ['@type' => 'Dentist', 'name' => $name] + ($phone !== null ? ['telephone' => $phone] : []),
                ...$more]])
            . '</script></head><body><div class="card"><h1>' . $name . '</h1><button>Show the number</button></div></body></html>';
        $types = ['name' => 'string', 'phone' => 'phone'];
        $pages = [];
        foreach ([['Dr A Alami', '+212520006130'], ['Dr B Bennani', '+212522212876'], ['Dr C Chraibi', '+212522487569']] as [$n, $t]) {
            $pages[] = ['html' => $page($n, $t), 'values' => ['name' => $n, 'phone' => $t]];
        }

        $recipe = SelectorRecipe::induce($pages, $types);

        $this->assertSame(['type' => 'jsonld', 'path' => 'telephone', 'node_type' => 'Dentist'], $recipe['rules']['phone']);
        $this->assertSame(['name' => 'Dr D Daoudi', 'phone' => '+212522989846'], SelectorRecipe::apply($recipe, $page('Dr D Daoudi', '+212522989846'), $types));
        $this->assertSame(['name' => 'Dr D Daoudi'], SelectorRecipe::apply($recipe, $page('Dr D Daoudi', null), $types), 'the site\'s own node never stands in for the entity');
        $this->assertNull(SelectorRecipe::apply($recipe, $page('Dr D Daoudi', '+212522989846', [['@type' => 'Dentist', 'name' => 'Dr E', 'telephone' => '+212522000001']]), $types),
            'two entity nodes: not one record');
    }

    public function test_values_agree_by_what_they_are_not_by_how_they_are_written(): void
    {
        $this->assertTrue(SelectorRecipe::same('phone', '+212 5 22 33 44 55', '0522334455'));
        $this->assertTrue(SelectorRecipe::same('email', 'A@B.test', 'a@b.test'));
        $this->assertTrue(SelectorRecipe::same('url', 'https://www.a.test/', 'http://a.test'));
        $this->assertTrue(SelectorRecipe::same('string', 'Dr. Karim  Idrissi', 'dr karim idrissi'));
        $this->assertFalse(SelectorRecipe::same('string', 'Dr Karim', 'Dr Karim Idrissi'));
        $this->assertFalse(SelectorRecipe::same('phone', '0522334455', '0522334456'));
    }

    public function test_a_neighbours_phone_outside_the_block_never_fills_a_missing_one_even_when_training_pages_had_none(): void
    {
        $page = static fn(string $name, ?string $phone, string $after = ''): string => '<html><body><div class="card"><h1>' . $name . '</h1>'
            . ($phone !== null ? '<span class="tel">' . $phone . '</span>' : '') . '</div>' . $after . '</body></html>';
        $types = ['name' => 'string', 'phone' => 'phone'];
        $pages = [];
        foreach ([['Dr A Alami', '05 22 33 44 55'], ['Dr B Bennani', '05 22 33 44 66'], ['Dr C Chraibi', '05 22 33 44 77']] as [$n, $p]) {
            $pages[] = ['html' => $page($n, $p), 'values' => ['name' => $n, 'phone' => $p]];
        }
        $recipe = SelectorRecipe::induce($pages, $types);

        $out = SelectorRecipe::apply($recipe, $page('Dr D Daoudi', null, '<div class="related"><h4>Dr E Neighbour</h4><span class="tel">06 99 88 77 66</span></div>'), $types);

        $this->assertSame(['name' => 'Dr D Daoudi'], $out, 'the neighbour\'s phone is on the page and passes the trace check, but it is not in the entity\'s block');
    }
}
