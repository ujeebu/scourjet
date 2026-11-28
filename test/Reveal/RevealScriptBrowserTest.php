<?php
namespace Test\Reveal;

use App\Lib\Harvester\Reveal\{RevealRecipe, RevealScript, RevealVocabulary};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The reveal script in a real headless browser. Each fixture page of test/fixtures/reveal is
 * copied to a temp dir with the assembled script run once it has loaded (as a scrape's custom_js
 * runs), loaded from file:// (file access lets its XHR and fetch calls read the api/ files) and
 * dumped once the script is done. A page's recipe is <page>.recipe.json; without one the script
 * auto-detects every kind.
 *
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
final class RevealScriptBrowserTest extends TestCase
{
    private static ?string $chrome = null;
    private static ?string $dir = null;
    /** The run's nonce: the results are read from the marker carrying it. */
    private const NONCE = 'a1b2c3d4e5f60718';

    public static function setUpBeforeClass(): void
    {
        if (getenv('SJ_SKIP_BROWSER')) {
            return;
        }
        foreach (['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser'] as $bin) {
            $path = trim((string) shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
            if ($path !== '' && !str_starts_with($path, '/snap/')) {
                self::$chrome = $path;
                break;
            }
        }
        if (self::$chrome === null) {
            return;
        }
        self::$dir = sys_get_temp_dir() . '/sj-reveal-' . bin2hex(random_bytes(4));
        mkdir(self::$dir . '/api', 0777, true);
        $src = dirname(__DIR__) . '/fixtures/reveal';
        $vocabulary = RevealVocabulary::installed();
        foreach (glob($src . '/{*,api/*}', GLOB_BRACE) ?: [] as $f) {
            if (is_dir($f)) {
                continue;
            }
            $rel = substr($f, strlen($src) + 1);
            $body = (string) file_get_contents($f);
            if (str_ends_with($f, '.html') && !in_array(basename($f), ['other.html', 'submitted.html'], true)) {
                $recipeFile = substr($f, 0, -5) . '.recipe.json';
                $recipe = is_file($recipeFile)
                    ? RevealRecipe::fromArray((array) json_decode((string) file_get_contents($recipeFile), true), $vocabulary)
                    : RevealRecipe::auto(['contact', 'expand', 'load_more']);
                $run = '<script>window.addEventListener("load",function(){setTimeout(function(){(0,eval)('
                    . json_encode(RevealScript::build($recipe, $vocabulary, [], null, self::NONCE), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) . ')},0)})</script>';
                $body = str_ireplace('</body>', $run . '</body>', $body);
            }
            file_put_contents(self::$dir . '/' . $rel, $body);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$dir !== null) {
            exec('rm -rf ' . escapeshellarg(self::$dir));
        }
    }

    /** The page as dumped after the script ran (its results may be gone: a page left). */
    private function dump(string $page): string
    {
        if (self::$chrome === null) {
            $this->markTestSkipped('no Chrome or Chromium to run the reveal script in');
        }
        $profile = self::$dir . '/profile-' . $page;
        return (string) shell_exec('timeout 60 ' . escapeshellarg(self::$chrome) . ' --headless=new --no-sandbox --disable-gpu --allow-file-access-from-files'
            . ' --disable-background-networking --no-first-run --disable-extensions --user-data-dir=' . escapeshellarg($profile)
            . ' --virtual-time-budget=25000 --dump-dom ' . escapeshellarg('file://' . self::$dir . '/' . $page . '.html') . ' 2>/dev/null');
    }

    /** @return array{0: array, 1: string} the script's results and the page as dumped */
    private function reveal(string $page): array
    {
        if (self::$chrome === null) {
            $this->markTestSkipped('no Chrome or Chromium to run the reveal script in');
        }
        $profile = self::$dir . '/profile-' . $page;
        $cmd = 'timeout 60 ' . escapeshellarg(self::$chrome) . ' --headless=new --no-sandbox --disable-gpu --allow-file-access-from-files'
            . ' --disable-background-networking --no-first-run --disable-extensions --user-data-dir=' . escapeshellarg($profile)
            . ' --virtual-time-budget=25000 --dump-dom ' . escapeshellarg('file://' . self::$dir . '/' . $page . '.html') . ' 2>/dev/null';
        $html = (string) shell_exec($cmd);
        $results = RevealScript::results($html, self::NONCE);
        $this->assertNotNull($results, "$page: the script left no results in the page");
        $this->assertSame('done', $results['state'], "$page: the script did not finish");
        $this->assertStringContainsString('data-sj-reveal="done"', $html);
        return [$results, $html];
    }

    /** @return list<string> */
    private static function clicked(string $html): array
    {
        return preg_match('#<body[^>]*\bdata-clicked="([^"]*)"#', $html, $m) ? array_values(array_filter(explode(' ', $m[1]))) : [];
    }

    /** @return list<array{0:string,1:string}> each log entry's decision and label (or reason) */
    private static function decisions(array $r): array
    {
        return array_map(static fn(array $e): array => [(string) $e['decision'], (string) ($e['reason'] ?? $e['label'] ?? '')], $r['log']);
    }

    public function test_a_dom_reveal_shows_the_number_and_leaves_login_and_cookie_buttons_alone(): void
    {
        [$r, $html] = $this->reveal('dom_reveal');

        $this->assertSame([['clicked', 'Afficher le téléphone']], self::decisions($r));
        $this->assertTrue($r['log'][0]['changed']);
        $this->assertSame('afficher le telephone', $r['log'][0]['phrase'], 'the phrase it matched, for a learned recipe');
        $this->assertStringContainsString('05 00 00 00 01', $html);
        $this->assertSame([], self::clicked($html), 'the login and cookie buttons carry no reveal phrase and are never clicked');
        $this->assertSame(['barrier' => null, 'possible_premium_relay' => false], $r['flags']);
    }

    public function test_an_xhr_and_a_fetch_reveal_are_captured_as_json(): void
    {
        [$r, $html] = $this->reveal('xhr_reveal');

        $this->assertSame(['clicked', 'clicked'], array_column($r['log'], 'decision'));
        $this->assertSame('', $r['log'][1]['label'], 'an icon-only control with a contact data attribute');
        $this->assertCount(2, $r['captured'], 'the non-JSON tracking call is not kept');
        $this->assertSame('+33 1 00 00 00 42', $r['captured'][0]['json']['phone']);
        $this->assertSame('contact@example.test', $r['captured'][1]['json']['email']);
        $this->assertStringEndsWith('/api/contact-42.json', $r['captured'][0]['url'], 'the query is stripped');
        $this->assertSame('[redacted]', $r['captured'][0]['json']['token']);
        $this->assertSame('[redacted]', $r['captured'][0]['json']['session_id']);
        $this->assertSame(['csrfToken' => '[redacted]', 'label' => 'ok'], $r['captured'][0]['json']['nested']);
        $this->assertStringContainsString('tel:+33 1 00 00 00 42', $html);
    }

    public function test_a_dialog_reveal_takes_its_second_step_and_flags_the_surcharge(): void
    {
        [$r, $html] = $this->reveal('modal');

        $this->assertSame([['clicked', 'View Phone'], ['clicked', 'No I want to get the number']], self::decisions($r));
        $this->assertTrue($r['log'][1]['surcharge']);
        $this->assertStringContainsString('0899 00 00 01', $r['log'][1]['surcharge_text'], 'the text the surcharge wording was found with');
        $this->assertTrue($r['flags']['possible_premium_relay']);
        $this->assertStringContainsString('0899 00 00 01', $html);
        $this->assertSame([], self::clicked($html), 'the booking link is never clicked');
    }

    public function test_a_dialog_that_asks_for_the_visitors_details_is_opened_but_its_request_never_sent(): void
    {
        [$r, $html] = $this->reveal('request_modal');

        $this->assertSame([['clicked', 'Show phone'], ['skipped', 'with_inputs']], self::decisions($r),
            'the opener only shows the dialog; its button would post the name and phone typed there');
        $this->assertSame('Get phone number', $r['log'][1]['label']);
        $this->assertSame([], self::clicked($html), 'nothing was sent');
        $this->assertSame([], $r['captured']);
    }

    public function test_a_recipe_that_opens_the_dialog_and_names_its_request_button_still_sends_nothing(): void
    {
        [$r, $html] = $this->reveal('request_modal_recipe');

        $this->assertSame([['clicked', '☎'], ['skipped', 'with_inputs']], self::decisions($r), 'a recipe\'s click is held to the same rule');
        $this->assertSame(1, $r['log'][1]['spec']);
        $this->assertSame([], self::clicked($html));
    }

    public function test_a_label_that_asks_for_something_is_never_clicked_unless_it_only_discloses(): void
    {
        [$r, $html] = $this->reveal('request_words');

        $this->assertSame([['skipped', 'request'], ['clicked', 'Demander le numéro de téléphone'], ['clicked', 'I want to get the number']], self::decisions($r),
            '"get" beside a reveal phrase is a request; inside one ("get the number") it is not; a disclosure is clicked whatever its words');
        $this->assertSame([], self::clicked($html));
        $this->assertMatchesRegularExpression('#<p id="tel-2">05 00 00 00 02</p>#', $html);
        $this->assertStringContainsString('05 00 00 00 03', $html);
    }

    public function test_load_more_is_clicked_again_while_it_loads_more(): void
    {
        [$r, $html] = $this->reveal('load_more');

        $this->assertSame([['clicked', 'Load more'], ['clicked', 'Load more']], self::decisions($r));
        $this->assertSame(9, substr_count($html, '<li>'));
    }

    public function test_denied_form_offsite_and_hidden_controls_are_never_clicked(): void
    {
        [$r, $html] = $this->reveal('never_clicked');

        $this->assertSame(0, $r['clicks']);
        $this->assertSame([], self::clicked($html));
        $this->assertSame([
            ['skipped', 'denied'], ['skipped', 'denied'], ['skipped', 'denied'], ['skipped', 'denied'],
            ['skipped', 'in_form'], ['skipped', 'in_form'],
            ['skipped', 'offsite'], ['skipped', 'navigates'], ['skipped', 'new_window'], ['skipped', 'target_visible'], ['skipped', 'download'],
        ], self::decisions($r), 'disabled, hidden, aria-hidden and off-page controls are not even considered');
        $this->assertStringContainsString('<title>Never clicked</title>', $html, 'the page was never left');
    }

    public function test_a_login_dialog_stops_the_reveal(): void
    {
        [$r, $html] = $this->reveal('barrier');

        $this->assertSame([['clicked', 'View phone'], ['stopped', 'login']], self::decisions($r));
        $this->assertSame('login', $r['flags']['barrier']);
        $this->assertSame([], self::clicked($html), 'nothing after the barrier is clicked');
    }

    public function test_a_captcha_stops_it_before_any_click(): void
    {
        [$r, $html] = $this->reveal('captcha');

        $this->assertSame([['stopped', 'captcha']], self::decisions($r));
        $this->assertSame(0, $r['clicks']);
        $this->assertSame([], self::clicked($html));
    }

    public function test_a_recipe_clicks_its_own_control_and_waits_for_its_selector(): void
    {
        [$r, $html] = $this->reveal('recipe');

        $this->assertSame([['clicked', '☎']], self::decisions($r), 'the labelled button the recipe does not name stays alone');
        $this->assertSame('div.card > span.ctl.ctl-phone', $r['log'][0]['path']);
        $this->assertSame(0, $r['log'][0]['spec']);
        $this->assertTrue($r['log'][0]['changed']);
        $this->assertStringContainsString('+44 20 0000 0000', $html);
        $this->assertSame(['recipe'], self::clicked($html), 'only the recipe\'s control was clicked');
    }

    public function test_a_review_forms_own_captcha_and_password_are_no_barrier(): void
    {
        [$r, $html] = $this->reveal('form_captcha');

        $this->assertSame([['clicked', 'Voir le numéro']], self::decisions($r));
        $this->assertNull($r['flags']['barrier']);
        $this->assertStringContainsString('05 00 00 00 07', $html);
        $this->assertSame([], self::clicked($html));
    }

    public function test_a_recipe_control_without_a_text_pattern_still_needs_a_reveal_match(): void
    {
        [$r, $html] = $this->reveal('recipe_unmatched');

        $this->assertSame([['skipped', 'unmatched'], ['clicked', '☎']], self::decisions($r));
        $this->assertSame(['phone'], self::clicked($html));
    }

    public function test_a_form_submitted_by_a_pages_script_is_not_submitted(): void
    {
        [$r, $html] = $this->reveal('form_js');

        $this->assertSame([['clicked', 'Show phone'], ['clicked', 'View email']], self::decisions($r));
        $this->assertSame(['submit', 'request'], self::clicked($html));
        $this->assertStringContainsString('<title>Form by script</title>', $html, 'neither submit() nor requestSubmit() left the page');
    }

    public function test_every_part_of_a_label_is_checked_whole_and_generic_data_words_are_no_contact(): void
    {
        [$r, $html] = $this->reveal('deny_parts');

        $this->assertSame([['skipped', 'denied'], ['skipped', 'denied'], ['skipped', 'denied']], self::decisions($r),
            'a denied data value, a deny word past 120 characters, a denied title; data-number and data-show are no contact controls');
        $this->assertSame([], self::clicked($html));
    }

    public function test_a_link_is_judged_by_where_it_really_goes(): void
    {
        [$r, $html] = $this->reveal('base_href');

        $this->assertSame([['skipped', 'offsite']], self::decisions($r), 'a #fragment under a base on another site leaves the site');
        $this->assertSame([], self::clicked($html));
    }

    public function test_a_marker_the_page_forged_is_not_read(): void
    {
        [$r, $html] = $this->reveal('forged');

        $this->assertSame([['clicked', 'Show phone']], self::decisions($r));
        $this->assertSame([], $r['captured']);
        $this->assertStringContainsString('id="sj-reveal-' . self::NONCE . '"', $html);
    }

    public function test_every_category_of_denied_control_is_left_alone_in_every_language(): void
    {
        [$r, $html] = $this->reveal('deny_languages');

        $this->assertSame(0, $r['clicks'], json_encode(self::decisions($r), JSON_UNESCAPED_UNICODE));
        $this->assertSame([], self::clicked($html));
    }

    public function test_shadow_roots_open_are_read_and_closed_are_skipped(): void
    {
        [$r, $html] = $this->reveal('shadow');

        $this->assertSame(['shadowinner'], self::clicked($html), 'a reveal button in an open shadow root; not a host whose closed root hides its face, nor buttons of shadow forms');
        $this->assertContains(['skipped', 'closed_shadow'], self::decisions($r));
        $this->assertSame(2, count(array_filter(self::decisions($r), static fn(array $d): bool => $d === ['skipped', 'in_form'])));
    }

    public function test_a_button_owned_by_a_form_elsewhere_is_in_that_form(): void
    {
        [$r, $html] = $this->reveal('form_owner');

        $this->assertSame([['skipped', 'in_form']], self::decisions($r));
        $this->assertSame([], self::clicked($html));
    }

    public function test_a_javascript_link_is_never_clicked(): void
    {
        [$r, $html] = $this->reveal('js_href');

        $this->assertSame([['skipped', 'javascript']], self::decisions($r));
        $this->assertSame([], self::clicked($html));
    }

    public function test_a_page_left_by_a_click_carries_no_results(): void
    {
        foreach (['nav_cached_submit', 'nav_assign'] as $page) {
            $html = $this->dump($page);
            $this->assertNull(RevealScript::results($html, self::NONCE), $page);
            $this->assertStringContainsString('navigated', $html, $page);
        }
    }

    public function test_a_page_whose_marker_a_click_removed_ends_the_reveal_without_results(): void
    {
        $html = $this->dump('wipe');

        $this->assertNull(RevealScript::results($html, self::NONCE), 'the marker is never written again');
        $this->assertSame(['wipe'], self::clicked($html), 'nothing is clicked after it');
    }

    public function test_controls_inside_a_consent_banner_or_dialog_are_never_clicked(): void
    {
        [$r, $html] = $this->reveal('consent_banner');

        $this->assertSame([], self::clicked($html), 'neither the banner\'s details toggle nor the consent dialog\'s button');
        $clicked = array_values(array_filter($r['log'], static fn(array $e): bool => $e['decision'] === 'clicked'));
        $this->assertSame(['Afficher le téléphone'], array_column($clicked, 'label'));
        $this->assertStringContainsString('05 00 00 00 07', $html);
        $consent = array_values(array_filter($r['log'], static fn(array $e): bool => ($e['reason'] ?? '') === 'consent'));
        $this->assertSame(['En savoir plus', 'AFFICHER LES DÉTAILS', 'Voir plus'], array_column($consent, 'label'), 'skipped as consent, named in the log');
    }

    public function test_each_control_is_clicked_once_and_never_more_than_max_clicks(): void
    {
        [$r, $html] = $this->reveal('many_controls');

        $marks = self::clicked($html);
        $this->assertCount(3, $marks, 'max_clicks 3, whatever the page offers');
        $this->assertSame($marks, array_values(array_unique($marks)), 'no control twice');
        $this->assertSame(['toggle', 's1', 's2'], $marks);
        $this->assertSame(3, $r['clicks']);
    }
}
