<?php

declare(strict_types=1);

namespace App\Test\Read;

use App\Lib\Harvester\Read\AppShell;
use PHPUnit\Framework\TestCase;

/**
 * The shell check (Read\AppShell): a rendered page that is a JavaScript app's shell (its chrome only: a language picker, a
 * cookie banner, navigation, a footer, "Loading") against a real page, short or long. TED's two answers of 2026-11-25
 * (its search page read as markdown: the default read, then with wait=8000) are shells; a listing, a short contact page and
 * a short page of prose are not.
 */
final class AppShellTest extends TestCase
{
    private static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/../fixtures/read/app-shell/' . $name);
    }

    public function test_teds_default_read_the_language_picker_only_is_a_shell(): void
    {
        $c = AppShell::check(self::fixture('ted-default.md'));

        $this->assertTrue($c['shell'], $c['why']);
        $this->assertLessThan(AppShell::maxContent(), $c['content']);
        $this->assertGreaterThan(20, $c['chrome'], 'the language picker, its label and the skip link are chrome');
    }

    public function test_teds_read_with_a_wait_the_cookie_banner_is_still_a_shell(): void
    {
        $c = AppShell::check(self::fixture('ted-wait.md'));

        $this->assertTrue($c['shell'], $c['why']);
        $this->assertTrue($c['marker'], '"Loading..." is a framework marker');
    }

    public function test_a_listing_is_no_shell(): void
    {
        $c = AppShell::check(self::fixture('listing.md'));

        $this->assertFalse($c['shell'], $c['why']);
        $this->assertStringContainsString('entries', $c['why']);
    }

    public function test_a_short_contact_page_is_no_shell(): void
    {
        $c = AppShell::check(self::fixture('contact.md'));

        $this->assertFalse($c['shell'], $c['why']);
        $this->assertStringContainsString('contact', $c['why']);
    }

    public function test_a_short_page_of_prose_with_its_navigation_and_footer_is_no_shell(): void
    {
        $c = AppShell::check(self::fixture('about.md'));

        $this->assertFalse($c['shell'], $c['why']);
        $this->assertGreaterThanOrEqual(AppShell::maxContent(), $c['content']);
    }

    public function test_an_empty_app_root_in_the_html_marks_a_page_with_little_text_as_a_shell(): void
    {
        $html = self::fixture('app-root.html');

        $this->assertTrue(AppShell::check("# Search results\n", $html)['shell'], 'an empty root and "enable JavaScript": a shell');
        $this->assertTrue(AppShell::check('', $html)['shell']);
        $this->assertFalse(AppShell::check(self::fixture('listing.md'), $html)['shell'], 'a listing read whole is never a shell');
        $this->assertFalse(AppShell::check("# Search results\n", '<html><body><div id="root"><p>12 offers</p></div></body></html>')['shell'],
            'an app root with content is no marker, and a short page with no chrome is just short');
    }

    public function test_a_short_page_with_no_chrome_and_no_marker_is_just_short(): void
    {
        $this->assertFalse(AppShell::check("# Opening hours\n\nClosed on public holidays.\n")['shell']);
    }

    public function test_the_text_markers_of_an_app_that_did_not_start(): void
    {
        foreach (['You need to enable JavaScript to run this app.', 'Please enable JavaScript in your browser.', 'Loading...', 'Chargement…', 'Cargando...'] as $said) {
            $c = AppShell::check("[Home](/) [Search](/search)\n\n" . $said . "\n");
            $this->assertTrue($c['shell'], $said);
            $this->assertTrue($c['marker'], $said);
        }
    }

    public function test_a_record_given_as_labelled_values_is_no_shell(): void
    {
        $md = "[Home](/) [Tenders](/tenders)\n\n# Cleaning services\n\nBuyer: City of Lille\n\nDeadline: 2026-12-14\n\nValue: EUR 120,000\n\nLoading...\n";

        $this->assertFalse(AppShell::check($md)['shell'], 'three labelled values are a record');
    }

    public function test_is_answers_the_check(): void
    {
        $this->assertTrue(AppShell::is(self::fixture('ted-default.md')));
        $this->assertFalse(AppShell::is(self::fixture('contact.md')));
    }
}
