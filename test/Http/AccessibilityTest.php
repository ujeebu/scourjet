<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{DatasetRow, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider};

/**
 * Accessibility, mobile and design-rule checks across the shell, home, Searches and the
 * workbook (spec: Accessibility, Mobile, Visual language).
 */
class AccessibilityTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        putenv('SCOURJET_STORAGE=' . $this->tmpDir);
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        putenv('SCOURJET_STORAGE');
        parent::tearDown();
    }

    /** A running search with one row, so the workbook renders its grid, row actions and menus. */
    private function workbookId(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'required' => true],
            ['name' => 'phone', 'type' => 'string'],
        ]);
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'running'])->toArray()]);
        $rowId = bin2hex(random_bytes(8));
        (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow(
            $rowId, $ds->id, 1, ['name' => 'Dr Amal', 'phone' => '+212522000001'],
            ['host' => 'clinic.example', 'url' => 'https://clinic.example/'], [], 80, 'pending', null, $rowId,
        ));
        return $ds->id;
    }

    private function css(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/app/Static/css/sj.css');
    }

    /** The rules inside the last `@media (max-width: 820px)` block. */
    private function smallScreenCss(): string
    {
        $css = $this->css();
        $at = strrpos($css, '@media (max-width: 820px)');
        $this->assertNotFalse($at, 'no small-screen block');
        return substr($css, $at);
    }

    /** @return array<string,string> url => HTML for the pages under test. */
    private function pages(): array
    {
        $this->svc->createFromPrompt(WorkspaceContext::default(), 'Argan oil brands');
        $wb = '/datasets/' . $this->workbookId();
        $out = [];
        foreach (['/', '/searches', $wb] as $url) {
            $out[$url] = $this->get($url)->assertOk()->getBody();
        }
        return $out;
    }

    public function test_icon_buttons_have_labels(): void
    {
        foreach ($this->pages() as $url => $html) {
            $doc = new \DOMDocument();
            libxml_use_internal_errors(true);
            $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
            libxml_clear_errors();
            $n = 0;
            foreach (['button', 'summary'] as $tag) {
                foreach ($doc->getElementsByTagName($tag) as $b) {
                    /** @var \DOMElement $b */
                    // "No text" = no letters or digits (a glyph such as ✕ or ⋯ is not a label).
                    if (preg_match('/[\p{L}\p{N}]/u', $b->textContent)) { continue; }
                    $n++;
                    $label = trim($b->getAttribute('aria-label'));
                    $this->assertNotSame('', $label, "icon-only <$tag> without aria-label on $url: " . $doc->saveHTML($b));
                    $this->assertNotSame('', trim($b->getAttribute('title')), "icon-only <$tag> without title on $url: " . $doc->saveHTML($b));
                }
            }
            $this->assertGreaterThan(0, $n, "expected some icon buttons on $url");
        }
    }

    public function test_live_region_present(): void
    {
        foreach ($this->pages() as $url => $html) {
            $this->assertMatchesRegularExpression('#<div id="sj-live"[^>]*role="status"[^>]*aria-live="polite"#', $html, "no live region on $url");
            // The live region is for state changes: row counts and rows are never announced.
            preg_match_all('#<[^>]*\baria-live="[^"]*"[^>]*>#', $html, $m);
            foreach ($m[0] as $tag) {
                $this->assertDoesNotMatchRegularExpression('/id="(wb-rows|wb-count|wb-state|export-note|wb-gridbox)"/', $tag, "row counts announced on $url");
            }
        }
    }

    public function test_no_orange_outside_decision_elements(): void
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $this->css());
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
        $hits = 0;
        foreach ($rules as [, $selector, $body]) {
            if (!preg_match('/#ff8368|var\(--orange\)/i', $body)) { continue; }
            $hits++;
            $selector = trim($selector);
            $ok = $selector === ':root' || preg_match('/^\.strip\b|^\.st\.need\b/', $selector);
            $this->assertTrue((bool) $ok, "orange used outside the decision elements: $selector");
        }
        $this->assertGreaterThanOrEqual(2, $hits);
    }

    public function test_status_palette_tokens_are_defined_once_and_used_by_each_state(): void
    {
        $css = $this->css();
        $root = substr($css, (int) strpos($css, ':root {'), (int) strpos($css, '}', (int) strpos($css, ':root {')) - (int) strpos($css, ':root {'));
        foreach (['run', 'done', 'plan', 'pause', 'stop', 'err'] as $t) {
            foreach (['--st-' . $t, '--st-' . $t . '-bg'] as $tok) {
                $this->assertSame(1, preg_match_all('/' . preg_quote($tok, '/') . ':/', $css), "$tok defined once");
                $this->assertStringContainsString($tok . ':', $root, "$tok lives on :root");
            }
        }
        foreach (['run' => 'run', 'plan' => 'plan', 'done' => 'done', 'paused' => 'pause', 'stopped' => 'stop', 'err' => 'err'] as $cls => $tok) {
            $this->assertMatchesRegularExpression('/\.st\.' . $cls . ' \{[^}]*background: var\(--st-' . $tok . '-bg\);[^}]*color: var\(--st-' . $tok . '\);/', $css, ".st.$cls is tinted");
        }
        $this->assertMatchesRegularExpression('/\.st\.need \{[^}]*background: var\(--orange\)/', $css, 'a decision keeps the orange');
        $this->assertMatchesRegularExpression('/\.grid tr\.kept td\.rh \{[^}]*var\(--st-done-bg\)/', $css, 'kept rows are green-tinted');
        $this->assertMatchesRegularExpression('/\.grid tr\.cut td\.rh \{[^}]*var\(--st-stop-bg\)/', $css, 'cut rows are red-tinted');
        $this->assertMatchesRegularExpression('/\.seg button\[data-view="cut"\]\[aria-checked="true"\] \{[^}]*var\(--st-stop-bg\)/', $css, 'the Cut view, picked, is red-tinted');
        $this->assertDoesNotMatchRegularExpression('/\.seg button\[aria-pressed="true"\] \{[^}]*background: var\(--ink\)/', $css, 'an active chip is tinted, not black');
    }

    public function test_state_pills_carry_their_state_class(): void
    {
        $states = ['planning' => 'plan', 'running' => 'run', 'waiting' => 'need', 'paused' => 'paused', 'done' => 'done', 'stopped' => 'stopped'];
        $ids = [];
        foreach ($states as $status => $cls) {
            $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Search ' . $status, [['name' => 'name', 'type' => 'string']]);
            $patch = ['status' => $status];
            if ($status === 'waiting') { $patch['pending'] = ['kind' => 'credits', 'spent' => 10, 'limit' => 10]; }
            $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with($patch)->toArray()]);
            $ids[$status] = $ds->id;
        }
        $failed = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Search failed', [['name' => 'name', 'type' => 'string']]);
        $this->svc->updateDataset($failed->id, ['search' => SearchState::fresh([])->with(['status' => 'stopped', 'error' => 'worker_died'])->toArray()]);

        $list = $this->get('/searches')->assertOk()->getBody();
        $home = $this->get('/')->assertOk()->getBody();
        foreach ($states as $status => $cls) {
            $this->assertMatchesRegularExpression('#<span class="st ' . $cls . '">' . preg_quote(\App\Lib\Harvester\Service\SearchCopy::pill($status), '#') . '</span>#', $list, "$status pill on Searches");
            $wb = $this->get('/datasets/' . $ids[$status])->assertOk()->getBody();
            // The run on screen ("Run 1") stands before the pill (operator feedback 2026-11-18, spec 6.1).
            $this->assertMatchesRegularExpression('#<div id="wb-state"[^>]*>\s*(<span class="runno" id="wb-run">Run \d+</span>\s*)?<span class="st ' . $cls . '">#', $wb, "$status pill in the workbook toolbar");
        }
        $this->assertStringContainsString('<span class="st err">Stopped</span>', $list, 'an error reads red');
        $this->assertMatchesRegularExpression('#<i class="sx-pill (plan|run|need|paused|done|stopped|err)">#', $home, 'home pills are tinted too');
    }

    public function test_brand_mark_lockup_and_favicon(): void
    {
        $html = $this->get('/')->assertOk()->getBody();
        // One home link holds the whole brand (the emblem, named ScourJet, and the drawn wordmark); "by ujeebu" is part
        // of it, not a link to ujeebu.com of its own.
        $this->assertStringContainsString('<a class="logo brand" href="/">' . \App\Lib\Logo::lockup() . '<span class="by-uj">by ujeebu</span></a>', $html);
        $this->assertStringContainsString('<svg class="logo-mark" viewBox="0 0 48 48" width="26" height="26" role="img" aria-label="ScourJet"', $html);
        $this->assertStringNotContainsString('<a class="by-uj"', $html);
        $this->assertStringNotContainsString('.by-uj i', $this->css(), 'no orange dot beside "by ujeebu"');
        $this->assertStringContainsString('<link rel="icon" type="image/svg+xml" href="/favicon.svg">', $html);
        $root = dirname(__DIR__, 2) . '/app/Static';
        $this->assertFileExists($root . '/favicon.svg');
        $this->assertStringContainsString('#FF876A', file_get_contents($root . '/favicon.svg'));
        $this->assertStringContainsString('--orange: #ff8368;', $this->css());
        $this->assertStringContainsString('--logo-ink: #161C2B;', $this->css());
    }

    public function test_no_monospace_font_in_css(): void
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $this->css());
        $this->assertDoesNotMatchRegularExpression('/monospace|ui-monospace|Menlo|Consolas|Courier|JetBrains|Fira (Code|Mono)|SF Mono/i', $css);
        $this->assertFileDoesNotExist(dirname(__DIR__, 2) . '/app/Static/css/scourjet.css');
    }

    public function test_reduced_motion_rules_exist(): void
    {
        $css = $this->css();
        $this->assertMatchesRegularExpression('/@media \(prefers-reduced-motion: reduce\)\s*\{[^}]*animation: none !important;[^}]*transition: none !important;/s', $css);
    }

    public function test_the_account_menu_holds_the_places_and_no_menu_button_is_left(): void
    {
        $html = $this->get('/')->assertOk()->getBody();
        // No hamburger: the account menu holds Searches, Usage, Billing and Settings (round 10).
        $this->assertStringNotContainsString('navbtn', $html);
        $this->assertStringNotContainsString('id="navMenu"', $html);
        $this->assertMatchesRegularExpression('#<button class="circ sm avatar"[^>]*data-menu-target="\#accountMenu"[^>]*aria-label="Account and pages"#', $html);
        $this->assertMatchesRegularExpression('#<nav class="acct-nav" aria-label="Main">.*href="/searches".*href="/usage".*href="/billing".*href="/settings".*</nav>.*href="/credits"#s', $html);
        $small = $this->smallScreenCss();
        $this->assertStringContainsString('.nav, .hide-sm { display: none !important; }', $small);
        $this->assertStringContainsString('.top .newsearch { width: 40px; height: 40px;', $small, 'New search keeps a 40 px place on a phone');
    }

    public function test_small_screens_have_40px_touch_targets(): void
    {
        $small = $this->smallScreenCss();
        $this->assertMatchesRegularExpression('/\.btn, \.btn\.sm,[^{]*\{ min-height: 40px; \}/', $small);
        $this->assertMatchesRegularExpression('/\.circ, \.circ\.sm, \.btn\.ic, \.ra button[^{]*\{ width: 40px; height: 40px;/', $small);
        $this->assertStringContainsString('.grid .ra { position: static; opacity: 1; pointer-events: auto; }', $small);
    }

    public function test_small_screens_never_hide_grid_columns_silently(): void
    {
        $this->assertDoesNotMatchRegularExpression('/\.grid \.src[^{]*\{[^}]*display: none/', $this->css());
        $html = $this->get('/datasets/' . $this->workbookId())->assertOk()->getBody();
        // The column-visibility menu lists every column with a Shown toggle.
        $this->assertMatchesRegularExpression('#data-menu-target="\#cols-menu"[^>]*>Columns</button>#', $html);
        $this->assertMatchesRegularExpression('#id="cols-menu".*name="column_menu" value="hide" aria-pressed="true"[^>]*>Name</button>.*>Phone</button>#s', $html);
    }

    public function test_the_decision_strip_is_in_the_command_centers_feed(): void
    {
        $html = $this->get('/datasets/' . $this->workbookId())->assertOk()->getBody();
        // Spec 6.4: a decision the search waits for is said in the feed, above the buttons and the prompt; no bottom dock.
        $this->assertMatchesRegularExpression('#<div class="cc-feed" id="cc-feed"[^>]*>.*<div id="wb-strip".*</div>\s*<div class="cc-foot">#s', $html);
        $this->assertStringNotContainsString('id="wb-dock"', $html);
        $this->assertStringNotContainsString('.dock', $this->smallScreenCss());
    }

    public function test_no_inline_colours_on_any_page(): void
    {
        $id = $this->workbookId();
        foreach (['/', '/searches', '/datasets/' . $id, '/usage', '/credits', '/settings'] as $url) {
            $html = $this->get($url)->assertOk()->getBody();
            $this->assertStringContainsString('id="sj-onboard-banner"', $html, "onboarding should render without a key on $url");
            $this->assertSame(0, preg_match('/style="[^"]*(#[0-9a-fA-F]{3,6}|rgba?\()/', $html, $m), "inline colour on $url: " . ($m[0] ?? ''));
            $this->assertSame(0, preg_match('/#(F4500C|C23E06|161613|C2452D|1B1B18)/i', $html), "legacy colour on $url");
        }
    }

    public function test_legacy_html_routes_are_gone(): void
    {
        $id = $this->workbookId();
        $this->post('/datasets/' . $id . '/plan/draft-from-review', [])->assertNotFound();
        $this->post('/datasets/' . $id . '/run/start', [])->assertNotFound();
        $this->post('/runs/abc/cancel', [])->assertNotFound();
        $this->get('/runs/abc/stream')->assertNotFound();
        foreach (['dataset_tabs', 'dataset_command_bar', 'run_event', 'cost_entry', 'dataset_row', 'lead_row'] as $el) {
            $this->assertFileDoesNotExist(dirname(__DIR__, 2) . '/app/Elements/' . $el . '.elm.php');
        }
    }
}
