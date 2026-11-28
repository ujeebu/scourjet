<?php
namespace Test\Reveal;

use App\Lib\Harvester\Reveal\{PageLayout, RevealControls, RevealRecipe, RevealVocabulary};
use PHPUnit\Framework\TestCase;

/** The reveal's data: the phrase lists, a recipe validated on load, the static control check, the page layout. */
final class RevealRecipeTest extends TestCase
{
    public function test_labels_match_folded_as_whole_words_in_any_listed_language(): void
    {
        $v = RevealVocabulary::installed();
        $this->assertSame('contact', $v->kindOf('  Afficher le TÉLÉPHONE '));
        $this->assertSame('contact', $v->kindOf('View Phone'));
        $this->assertSame('load_more', $v->kindOf('Show more results'));
        $this->assertSame('expand', $v->kindOf('Lire la suite…'));
        $this->assertNull($v->kindOf('Phoneme reader'));
        $this->assertSame('log in', $v->denied('Log in to continue'));
        $this->assertNotNull($v->denied('Tout accepter'));
        $this->assertNotNull($v->denied('Book Now'));
        $this->assertTrue($v->surcharged('Service 0,80 €/min + prix d\'un appel'));
        $this->assertFalse($v->surcharged('Open 9:00 to 18:00, 30 min break'));
        $this->assertTrue($v->barrier('Please verify you are human'));
        $this->assertSame('afficher l email 0 80 € min', RevealVocabulary::fold("Afficher l'Email — 0,80 €/min"));
    }

    public function test_a_valid_recipe_round_trips_as_data(): void
    {
        $r = RevealRecipe::fromArray(['kinds' => ['contact'], 'click' => [['selector' => 'a.viewphone', 'role' => 'button', 'text_pattern' => 'view phone'], ['text_pattern' => 'get the number']],
            'wait_for' => '.phone-number', 'capture_glob' => '/api/contact/*', 'max_clicks' => 3, 'source' => 'learned'], RevealVocabulary::installed());

        $this->assertSame(['contact'], $r->kinds);
        $this->assertSame([['selector' => 'a.viewphone', 'role' => 'button', 'text_pattern' => 'view phone'], ['text_pattern' => 'get the number']], $r->click);
        $this->assertSame(3, $r->maxClicks);
        $this->assertFalse($r->isAuto());
        $again = RevealRecipe::fromArray($r->toArray(), RevealVocabulary::installed());
        $this->assertEquals($r, $again);
        $this->assertSame(['kinds', 'click', 'wait_for', 'capture_glob', 'max_clicks'], array_keys($r->scriptConfig()));
    }

    public function test_a_recipe_naming_a_denied_control_or_code_is_refused(): void
    {
        $v = RevealVocabulary::installed();
        foreach ([
            ['click' => [['text_pattern' => 'Accept all cookies']]],
            ['click' => [['selector' => 'button.login-button']]],
            ['click' => [['selector' => 'a[onclick="x()"]{color:red}']]],
            ['click' => [['selector' => 'javascript:alert(1)']]],
            ['click' => [['role' => 'textbox']]],
            ['click' => [['nothing' => 'here']]],
            ['kinds' => ['submit']],
            ['max_clicks' => 50],
            ['capture_glob' => 'https://x.test/<script>'],
            ['source' => 'llm'],
        ] as $bad) {
            $this->assertNull(RevealRecipe::tryFrom($bad, $v), json_encode($bad));
        }
        try {
            RevealRecipe::fromArray(['click' => [['text_pattern' => 'Se connecter']]], $v);
            $this->fail('denied control accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('denied control', $e->getMessage());
        }
    }

    public function test_an_auto_recipe_names_no_controls(): void
    {
        $r = RevealRecipe::auto(['contact', 'nonsense']);
        $this->assertTrue($r->isAuto());
        $this->assertSame(['contact'], $r->kinds);
        $this->assertSame('auto', $r->source);
        $this->assertSame(RevealRecipe::DEFAULT_MAX_CLICKS, $r->maxClicks);
    }

    public function test_the_static_check_sees_reveal_controls_but_not_denied_form_or_link_ones(): void
    {
        $c = new RevealControls(RevealVocabulary::installed());
        $html = '<html><body>'
            . '<a class="btn viewphone" data-type="call" data-id="99">View Phone</a>'
            . '<button type="button" data-show-phone="1"><i class="icon"></i></button>'
            . '<button>Log in to see the number</button>'
            . '<form><button>Afficher le numéro</button></form>'
            . '<a href="/other">Show phone</a>'
            . '<div hidden><button>Show number</button></div>'
            . '<button style="display:none">Read more</button>'
            . '<summary>Lire la suite</summary>'
            . '</body></html>';

        $found = $c->find($html);
        $this->assertSame([['contact', 'View Phone'], ['contact', ''], ['expand', 'Lire la suite']], array_map(static fn(array $f): array => [$f['kind'], $f['label']], $found));
        $this->assertSame('a.btn.viewphone', $found[0]['path']);
        $this->assertTrue($c->has($html, ['contact']));
        $this->assertFalse($c->has('<button>Load more</button>', ['contact']));
        $this->assertFalse($c->has(''));
    }

    public function test_the_interactive_list_is_compact_and_capped(): void
    {
        $c = new RevealControls(RevealVocabulary::installed());
        $html = '<body><div id="card"><button aria-label="Show contact">☎</button><button>Subscribe</button></div>' . str_repeat('<a href="#x">Tab</a><a href="#y">Other</a>', 200) . '</body>';
        $list = $c->interactive($html, 10);

        $this->assertSame(['tag' => 'button', 'role' => '', 'name' => 'Show contact', 'text' => '☎', 'path' => 'div#card > button'], $list[0]);
        $this->assertCount(3, $list, 'repeated elements are listed once, denied ones never');
    }

    public function test_the_layout_generalises_id_segments(): void
    {
        $this->assertSame('/doctor/kind/city/{slug}', PageLayout::of('https://www.x.test/doctor/kind/city/dr-first-last---some-name-223864?ref=1#top'));
        $this->assertSame('/annonceur/{slug}/{id}/city.php', PageLayout::of('https://x.test/annonceur/name-of-firm/3040980/city.php'));
        $this->assertSame('/company/{slug}', PageLayout::of('https://x.test/company/Some-Company'));
        $this->assertSame('/company/acme', PageLayout::of('https://x.test/company/acme/'));
        $this->assertSame('/', PageLayout::of('https://x.test'));
    }

    public function test_an_id_and_a_slug_are_told_apart_and_a_sub_page_keeps_its_name(): void
    {
        $this->assertSame('/clinics/{id}', PageLayout::of('https://x.test/clinics/fp9p39z9'), 'a code with no word in it is an id');
        $this->assertSame('/clinics/{slug}', PageLayout::of('https://x.test/clinics/dr-marbouh-amine-c88nvyrp'));
        $this->assertSame('/p/{id}', PageLayout::of('https://x.test/p/12'));
        $this->assertNotSame(PageLayout::of('https://x.test/doctor/12345'), PageLayout::of('https://x.test/doctor/dr-amina-benali'), 'two templates: a numbered page and a named one');
        $this->assertSame('/clinic/{slug}/photos-and-videos', PageLayout::of('https://x.test/clinic/smile-center/photos-and-videos'), 'a sub-page is no entity slug');
        $this->assertSame('/clinic/{slug}/prise-de-rendez-vous', PageLayout::of('https://x.test/clinic/smile-center/prise-de-rendez-vous'));
        $this->assertNotSame(PageLayout::of('https://x.test/clinic/smile-center/contact-us'), PageLayout::of('https://x.test/clinic/smile-center/reviews'));
        $this->assertSame('x.test', PageLayout::host('https://WWW.x.test/a'));
    }
}
