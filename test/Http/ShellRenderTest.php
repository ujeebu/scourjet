<?php

namespace App\Test\Http;

use App\Lib\Notify\NotificationStore;

class ShellRenderTest extends ScourjetHttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        putenv('SCOURJET_STORAGE=' . $this->tmpDir);
        putenv('SCOURJET_EDITION');
    }

    protected function tearDown(): void
    {
        putenv('SCOURJET_STORAGE');
        putenv('SCOURJET_EDITION');
        parent::tearDown();
    }

    public function test_shell_has_top_nav_links(): void
    {
        $body = $this->get('/')->assertOk()->getBody();
        foreach (['/', '/searches', '/usage', '/settings'] as $href) {
            $this->assertStringContainsString('href="' . $href . '"', $body, "missing nav link $href");
        }
        $this->assertStringContainsString('href="/credits"', $body);
        // New search in the top bar; the app's places in the account menu (round 10).
        $this->assertMatchesRegularExpression('#<a class="btn ghost sm newsearch" href="/"[^>]*>.*?<span class="lbl">New search</span></a>#s', $body);
        $this->assertMatchesRegularExpression('#<div class="menu acct-menu" id="accountMenu" hidden>.*<nav class="acct-nav" aria-label="Main">\s*<a href="/searches"[^>]*>Searches</a>#s', $body);
    }

    public function test_usage_route_renders(): void
    {
        $this->get('/usage')->assertOk();
    }

    public function test_shell_loads_only_sj_css_and_no_mono_font(): void
    {
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertStringContainsString('/css/sj.css', $body);
        $this->assertStringNotContainsString('scourjet.css', $body);
        $this->assertStringContainsString('/js/sj.js', $body);
        $this->assertStringNotContainsString('JetBrains', $body);
        $this->assertStringNotContainsString('Fira', $body);
        $this->assertStringNotContainsString('fonts.googleapis.com', $body);
    }

    public function test_shell_shows_edition_in_account_menu(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        $this->assertSame('Community', $this->accountMenuEdition($this->get('/')->assertOk()->getBody()));

        // 'cloud' now reads as the hosted edition: no app page without a signed-in account; signed
        // out, / is the public landing page (HostedLandingTest).
        putenv('SCOURJET_EDITION=cloud');
        $this->get('/')->assertOk()->assertSee('id="lp-title"')->assertDontSee('id="accountMenu"');
        $r = $this->get('/searches');
        $r->assertStatus(302);
        $this->assertSame('/signin?next=%2Fsearches', $r->getHeader('Location'));
    }

    private function accountMenuEdition(string $body): string
    {
        $this->assertMatchesRegularExpression('#<div class="menu acct-menu" id="accountMenu"[^>]*>(.*?)</div>\s*</span>#s', $body);
        preg_match('#<div class="menu acct-menu" id="accountMenu"[^>]*>(.*?)</div>\s*</span>#s', $body, $m);
        $this->assertStringContainsString('href="/billing"', $m[1]);
        preg_match('#<span class="n">([^<]*)</span>#', $m[1], $e);
        return $e[1] ?? '';
    }

    public function test_layout_leaks_no_stray_comment_text(): void
    {
        $body = $this->get('/')->assertOk()->getBody();
        // Every "-->" closes a comment that was opened: none of the layout's notes render as text.
        $this->assertSame(substr_count($body, '<!--'), substr_count($body, '-->'));
        // The confirm-dialog note is inside its comment, not loose text after </main>.
        $this->assertMatchesRegularExpression('#<!-- Confirm dialog for \[data-confirm\][^>]*-->\s*<div id="sj-confirm"#', $body);
    }

    public function test_page_title_comes_from_the_page(): void
    {
        $this->assertMatchesRegularExpression('#<title>Settings · ScourJet</title>#', $this->get('/settings')->assertOk()->getBody());
        $this->assertMatchesRegularExpression('#<title>New search · ScourJet</title>#', $this->get('/')->assertOk()->getBody());
        $this->assertMatchesRegularExpression('#<title>Usage · ScourJet</title>#', $this->get('/usage')->assertOk()->getBody());
    }

    public function test_shell_bell_shows_the_new_count(): void
    {
        $store = new NotificationStore($this->tmpDir);
        foreach (['One', 'Two', 'Three'] as $title) {
            $store->add('default', ['title' => $title, 'body' => 'b', 'datasetId' => '']);
        }
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('/data-menu-badge>3</', $body);
        $this->assertStringContainsString('aria-label="Notifications, 3 new"', $body);
        // Opening the panel makes them seen, not read (sj.js); Mark all is offered.
        $this->assertStringNotContainsString('data-menu-post="/notifications/read"', $body);
        $this->assertMatchesRegularExpression('#<button type="button" class="textbtn nall" data-notif-all>Mark all as read</button>#', $body);
        $this->assertSame(3, substr_count($body, '<i class="ndot" aria-hidden="true"></i>'));
        $this->assertSame(3, substr_count($body, 'aria-label="Unread: '));
        $this->assertStringNotContainsString('<div class="nsec">', $body, 'one kind only: no section headings');
    }

    public function test_shell_bell_has_no_badge_when_nothing_unread(): void
    {
        $body = $this->get('/')->assertOk()->getBody();
        $this->assertStringNotContainsString('data-menu-badge', $body);
    }
}
