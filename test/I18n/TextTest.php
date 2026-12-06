<?php

namespace App\Test\I18n;

use App\Lib\I18n\{Formats, Lang, Pseudo, Text, Typography};
use PHPUnit\Framework\TestCase;

/**
 * The text helpers (t, th, ta: English source text as the key), the page's language and its addresses (Lang), French
 * typography, numbers and days by language, and the pseudo-locale.
 */
class TextTest extends TestCase
{
    protected function tearDown(): void
    {
        Lang::pseudo(false);
        Lang::set(Lang::SOURCE);
    }

    public function test_english_is_the_source_text_formatted(): void
    {
        $this->assertSame('Sign in', t('Sign in'));
        $this->assertSame('Trial: 30,000 credits for 14 days, no card.',
            t('Trial: {credits} credits for {days, plural, one {# day} other {# days}}, no card.', ['credits' => '30,000', 'days' => 14]));
        $this->assertSame('1 row', t('{count, plural, one {# row} other {# rows}}', ['count' => 1]));
        $this->assertSame('1,234 rows', t('{count, plural, one {# row} other {# rows}}', ['count' => 1234]), 'as number_format groups it');
        $this->assertSame("You're on the waitlist. We'll email a@b.c when your invite is ready.",
            t("You're on the waitlist. We'll email {email} when your invite is ready.", ['email' => 'a@b.c']), 'straight apostrophes stay');
    }

    public function test_french_and_spanish_come_from_the_catalogs(): void
    {
        Lang::set('fr');
        $this->assertSame('Se connecter', t('Sign in'));
        $this->assertSame('0 ligne', t('{count, plural, one {# row} other {# rows}}', ['count' => 0]), 'French: 0 is singular');
        $this->assertSame("1\u{202F}234 lignes", t('{count, plural, one {# row} other {# rows}}', ['count' => 1234]));
        $this->assertSame('Terminée', t('Done', [], 'run status'), 'a context');
        Lang::set('es');
        $this->assertSame('Iniciar sesión', t('Sign in'));
        $this->assertSame('2 filas de 57 coinciden', t('{matched} of {total, plural, one {# row matches} other {# rows match}}', ['matched' => 2, 'total' => 57]),
            'a translation may put its plural on another argument');
        $this->assertSame('¿Qué precisión tiene ScourJet?', t('How accurate is ScourJet?'));
    }

    public function test_a_string_no_catalog_has_shows_in_english_formatted(): void
    {
        Lang::set('fr');
        $this->assertSame('Not in any catalog, 3 times', t('Not in any catalog, {n} times', ['n' => 3]));
        $this->assertSame('2 widgets', t('{n, plural, one {# widget} other {# widgets}}', ['n' => 2]));
        $this->assertSame('Done', t('Done'), 'the same English with no context is another message');
        $this->assertSame('Done', t('Done', [], 'another context'));
    }

    public function test_french_typography_is_applied_to_the_catalog_text_only(): void
    {
        $this->assertSame("Essai\u{00A0}: 3 crédits.", Typography::apply('Essai : 3 crédits.', 'fr'));
        $this->assertSame("Pourquoi\u{202F}? «\u{00A0}Trouver plus\u{00A0}»\u{202F};", Typography::apply('Pourquoi ? « Trouver plus » ;', 'fr'));
        $this->assertSame('Prueba: 3 créditos.', Typography::apply('Prueba: 3 créditos.', 'es'));
        Lang::set('fr');
        $this->assertSame("Source\u{00A0}: a b :c", t('Source: {host}', ['host' => 'a b :c']), 'a value keeps its own spaces');
        $this->assertSame("Combien coûte une recherche\u{202F}?", t('What does a search cost?'));
    }

    public function test_th_escapes_the_text_and_puts_in_html_values_and_tag_pairs(): void
    {
        $this->assertSame('ScourJet is made by <a href="https://ujeebu.com">Ujeebu</a>.', th('ScourJet is made by {ujeebu}.', ['ujeebu' => '<a href="https://ujeebu.com">Ujeebu</a>']));
        $this->assertSame("Fish &amp; chips &lt;b&gt; it's \"x\"", th("Fish & chips <b> it's \"x\""), 'quotes stay as written, markup is escaped');
        Lang::set('fr');
        $this->assertSame('Vous avez déjà un compte ? <a href="/fr/signin">Connectez-vous</a>',
            str_replace("\u{202F}", ' ', th('Already have an account? <signin>Sign in</signin>', ['signin' => '<a href="/fr/signin">'])));
        $this->assertSame('<b class="n">25</b> lignes', th('{count, plural, one {<b>#</b> row} other {<b>#</b> rows}}', ['b' => '<b class="n">', 'count' => 25]));
        $this->assertSame('Filtrer les lignes', ta('Filter rows'));
        Lang::set('en');
        $this->assertSame('Say &quot;hi&quot; it\'s', ta('Say "hi" it\'s'), 'an attribute escapes double quotes only');
    }

    public function test_the_pseudo_locale_brackets_and_accents_every_string_and_keeps_its_structure(): void
    {
        Lang::pseudo(true);
        Lang::set('en');
        $this->assertSame(Lang::PSEUDO, Lang::current());
        $s = t('Sign in');
        $this->assertStringStartsWith(Pseudo::OPEN . 'Šíĝñ íñ', $s);
        $this->assertStringEndsWith(Pseudo::CLOSE, $s);
        $this->assertGreaterThan(mb_strlen('Sign in') * 1.2, mb_strlen($s), 'about a third longer');
        $this->assertStringContainsString('Ana', t('Hello {name}', ['name' => 'Ana']), 'values are put in as they are');
        $this->assertStringContainsString('2 ŕóŵš', t('{count, plural, one {# row} other {# rows}}', ['count' => 2]), 'plurals still work');
        $this->assertStringContainsString('<a href="/x">', th('Read <l>this</l>.', ['l' => '<a href="/x">']), 'tags still work');
        Lang::set('fr');
        $this->assertSame('Se connecter', t('Sign in'), 'other languages are not pseudo');
    }

    public function test_numbers_and_days_by_language(): void
    {
        $this->assertSame('30,000', Formats::number(30000));
        $this->assertSame('21 November 2026', Formats::day(gmmktime(10, 0, 0, 11, 21, 2026)));
        $this->assertSame('15 November 2026', Formats::englishDay('15 November 2026'));
        Lang::set('fr');
        $this->assertSame("30\u{202F}000", Formats::number(30000));
        $this->assertSame('21 novembre 2026', Formats::day(gmmktime(10, 0, 0, 11, 21, 2026)));
        $this->assertSame('15 novembre 2026', Formats::englishDay('15 November 2026'));
        $this->assertSame('not a day', Formats::englishDay('not a day'));
        Lang::set('es');
        $this->assertSame('30.000', Formats::number(30000));
        $this->assertSame('21 de noviembre de 2026', Formats::day(gmmktime(23, 30, 0, 11, 21, 2026)), 'the day in UTC');
    }

    public function test_addresses_by_language(): void
    {
        $this->assertSame('/why-scourjet', Lang::path('/why-scourjet'));
        $this->assertSame('/fr/why-scourjet', Lang::path('/why-scourjet', 'fr'));
        $this->assertSame('/es/', Lang::path('/', 'es'));
        $this->assertSame('/fr/#how', Lang::path('/#how', 'fr'));
        $this->assertSame('/fr/signin?existing=1', Lang::path('/signin?existing=1', 'fr'));
        $this->assertSame('/fr/examples/bakeries-in-porto', Lang::path('/examples/bakeries-in-porto', 'fr'));
        $this->assertSame('/signin/ujeebu', Lang::path('/signin/ujeebu', 'fr'), 'a page with no other language');
        $this->assertSame('/searches', Lang::path('/searches', 'es'), 'the app');
        $this->assertSame('https://x.example/a', Lang::path('https://x.example/a', 'fr'));
        Lang::set('fr');
        $this->assertSame('/fr/policy', Lang::path('/policy'), 'the page\'s language by default');
        $this->assertSame(['fr', '/'], Lang::split('/fr'));
        $this->assertSame(['fr', '/'], Lang::split('/fr/'));
        $this->assertSame(['es', '/examples/a-b'], Lang::split('/es/examples/a-b'));
        $this->assertSame(['en', '/fresh'], Lang::split('/fresh'));
        $this->assertSame(['en', '/de/why-scourjet'], Lang::split('/de/why-scourjet'));
        $this->assertTrue(Lang::localized('/signup', 'POST'));
        $this->assertFalse(Lang::localized('/signin', 'POST'), 'no form posts to sign-in');
        $this->assertFalse(Lang::localized('/examples/Bad_Slug'));
        $this->assertSame(['en' => 'https://s.example/why-scourjet', 'fr' => 'https://s.example/fr/why-scourjet',
            'es' => 'https://s.example/es/why-scourjet', 'x-default' => 'https://s.example/why-scourjet'], Lang::alternates('/why-scourjet', 'https://s.example/'));
        $this->assertSame([], Lang::alternates('/why-scourjet', ''), 'hreflang needs whole addresses');
        $this->assertSame('https://s.example/fr/', Lang::canonical('/', 'https://s.example'));
    }
}
