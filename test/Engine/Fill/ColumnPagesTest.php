<?php

declare(strict_types=1);

namespace App\Test\Engine\Fill;

use App\Lib\Engine\Fill\ColumnPages;
use PHPUnit\Framework\TestCase;

/** Which page of an entity's own site is likely to hold an empty column: by what the column means, rules as data. */
final class ColumnPagesTest extends TestCase
{
    public function test_a_column_gets_the_kinds_of_page_its_meaning_names_in_order(): void
    {
        $p = ColumnPages::load();
        $this->assertSame(['subject', 'pricing', 'shop'], $p->kindsFor('Price of 100 g green tea (EUR)', 'price'));
        $this->assertSame(['subject', 'pricing', 'shop', 'about'], $p->kindsFor('Free plan', 'string'), 'a plan is a price; free adds its own kinds after');
        $this->assertSame(['news', 'subject'], $p->kindsFor('Stand', 'string'));
        $this->assertSame(['services', 'about', 'contact'], $p->kindsFor('Languages', 'string'));
        $this->assertSame(['contact', 'legal', 'about'], $p->kindsFor('Pays', 'string'), 'any language the engine reads');
        $this->assertSame(['jobs', 'subject'], $p->kindsFor('Remote policy', 'string'));
        $this->assertSame(['awards', 'news', 'about', 'subject'], $p->kindsFor('Michelin stars', 'number'));
        $this->assertSame(['contact', 'legal', 'about'], $p->kindsFor('Where', 'address'), 'by its type when no word says');
        $this->assertSame(['about', 'services'], $p->kindsFor('Vibe', 'string'), 'no rule: the default');
    }

    public function test_what_a_column_is_about_is_its_name_less_the_rule_words_stop_words_and_units(): void
    {
        $p = ColumnPages::load();
        $this->assertSame('green tea', $p->subjectOf('Price of 100 g green tea (EUR)'));
        $this->assertSame('', $p->subjectOf('Stand'));
        $this->assertSame('', $p->subjectOf('Cheapest paid plan (per month)'), 'a lone word under five letters says nothing');
        $this->assertSame('espresso machine', $p->subjectOf('Price of the espresso machine'));
    }

    public function test_a_link_of_a_kind_on_the_sites_own_pages_by_its_text_or_its_path(): void
    {
        $p = ColumnPages::load();
        $site = 'https://www.tee.test/';
        $links = [
            ['https://other.test/preise', 'Preise'],
            ['https://www.tee.test/', 'Start'],
            ['https://www.tee.test/c/gruener-tee', 'Grüner Tee'],
            ['https://www.tee.test/s/tee', 'Tee'],
            ['https://www.tee.test/unsere-preise/', 'Unsere Konditionen'],
            ['https://www.tee.test/ueber-uns', 'Über uns'],
            ['https://www.tee.test/kontakt', 'Kontakt'],
            ['https://shop.tee.test/messen-2027', 'Termine'],
        ];
        $this->assertSame('https://www.tee.test/unsere-preise/', $p->link('pricing', $links, $site), 'a path segment of the kind, the other host never');
        $this->assertSame('https://www.tee.test/ueber-uns', $p->link('about', $links, $site));
        $this->assertSame('https://www.tee.test/kontakt', $p->link('contact', $links, $site), 'contact reads the contact links too');
        $this->assertSame('https://shop.tee.test/messen-2027', $p->link('news', $links, $site), 'a subdomain of the site is the site');
        $this->assertSame('https://www.tee.test/c/gruener-tee', $p->link('subject', $links, $site, ['grüner tee', 'green tea']), 'every word of a phrase in the link text');
        $this->assertNull($p->link('subject', $links, $site, ['oolong']));
        $this->assertNull($p->link('menu', $links, $site));
    }

    public function test_the_pages_already_planned_are_not_given_again(): void
    {
        $p = ColumnPages::load();
        $links = [['https://a.test/preise', 'Preise'], ['https://a.test/tarife', 'Tarife']];
        $this->assertSame('https://a.test/tarife', $p->link('pricing', $links, 'https://a.test/', [], ['https://a.test/preise']));
    }
}
