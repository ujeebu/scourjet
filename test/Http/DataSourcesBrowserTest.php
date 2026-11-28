<?php

namespace App\Test\Http;

use App\Lib\Settings\{DataSourceSettings, SettingsStore};
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Settings > Data sources in a real headless Chrome against the self-hosted app, at 1366 and 390 px: every shipped source on
 * one list, each record kind on one line, no sideways scroll; the search box narrows the list as it is typed ("hugging": the
 * two Hugging Face sources) and says so when nothing matches; a switch saved from the form (HTMX, in place) is what the count
 * and a reload show, and what the install keeps. SJ_FLOW_SHOTS=<dir> keeps the screenshots.
 */
#[Group('browser')]
final class DataSourcesBrowserTest extends TestCase
{
    use BrowserFlows;

    private const SCROLL = 'document.documentElement.scrollWidth - document.documentElement.clientWidth';
    private const SHOWN = "[...document.querySelectorAll('#ds-list .srcs-row')].filter(r => !r.hidden).map(r => r.querySelector('.srcs-sw b').textContent.trim())";
    private const KINDS = "[...document.querySelectorAll('#ds-list .srcs-row:not([hidden]) .srcs-kind')].map(k => Math.round(k.getBoundingClientRect().height))";
    private const TED = "document.querySelector('input[name=\"on[]\"][value=\"ted\"]').checked";
    private const COUNT = "document.getElementById('ds-count').textContent.trim()";

    /** The row of a source, by its id, as an expression. */
    private static function row(string $id): string
    {
        return "document.querySelector('input[name=\"on[]\"][value=\"" . $id . "\"]').closest('.srcs-row')";
    }

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_sources_browser_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_sources_browser_');
    }

    public function test_the_list_narrows_as_typed_keeps_each_kind_on_one_line_and_a_saved_switch_is_kept(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/storage';
        mkdir($storage);
        (new SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $this->server = $this->serveApp($storage, ['SJ_PARKED_ON' => 'data_apis']);
        $look = static fn(string $name): array => [
            ['probe' => $name . '-shown', 'js' => self::SHOWN],
            ['probe' => $name . '-kinds', 'js' => self::KINDS],
            ['probe' => $name . '-scroll', 'js' => self::SCROLL],
        ];
        $steps = static fn(bool $turnOff): array => [
            ...$look('all'),
            ['probe' => 'dash', 'js' => "document.body.innerText.includes('\\u2014')"],
            ['shot' => 'data-sources'],
            ['js' => self::row('github') . ".scrollIntoView({block: 'start'})"],
            ['shot' => 'data-sources-keys'],
            ['probe' => 'keyed', 'js' => '(() => { const r = ' . self::row('github') . "; return [r.querySelector('input[name=\"on[]\"]').disabled, "
                . "r.querySelector('.tag').textContent.trim(), r.querySelector('input[type=\"password\"]').getBoundingClientRect().width > 150]; })()"],
            ['js' => '(() => { const d = ' . self::row('youtube') . ".querySelector('details'); d.open = true; d.scrollIntoView({block: 'center'}); })()"],
            ['shot' => 'data-sources-terms'],
            ['probe' => 'terms', 'js' => self::row('youtube') . ".querySelector('details p').textContent.slice(0, 40)"],
            ['js' => 'window.scrollTo(0, 0)'],
            ['focus' => '#ds-find'], ['type' => 'hugging'], ['pause' => 200],
            ...$look('hugging'),
            ['shot' => 'data-sources-search'],
            ['js' => "(() => { const b = document.getElementById('ds-find'); b.value = 'zzzz'; b.dispatchEvent(new Event('input')); })()"],
            ['probe' => 'none', 'js' => "[document.querySelectorAll('#ds-list .srcs-row:not([hidden])').length, !document.getElementById('ds-none').hidden]"],
            ['js' => "(() => { const b = document.getElementById('ds-find'); b.value = ''; b.dispatchEvent(new Event('input')); })()"],
            ['probe' => 'before', 'js' => '[' . self::TED . ', ' . self::COUNT . ']'],
            ['js' => "document.querySelector('input[name=\"on[]\"][value=\"ted\"]').checked = " . ($turnOff ? 'false' : 'true')],
            ['click' => '.srcs button[type="submit"]', 'after' => 600],
            ['wait' => self::COUNT . " === '" . ($turnOff ? '15' : '16') . " of 18 on'", 'ms' => 8000],
            ['probe' => 'after', 'js' => '[' . self::TED . ', ' . self::COUNT . ']'],
            ['shot' => 'data-sources-saved'],
            ['go' => true],
            ['probe' => 'reloaded', 'js' => '[' . self::TED . ', ' . self::COUNT . ']'],
        ];
        $flows = [
            ['name' => 'sources', 'path' => '/settings?tab=sources', 'widths' => [[1366, 900]], 'steps' => $steps(true)],
            ['name' => 'sources', 'path' => '/settings?tab=sources', 'widths' => [[390, 844]], 'steps' => $steps(false)],
        ];
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o);
        $this->assertSame([], $out['pageErrors'], $o);
        foreach ([1366, 390] as $w) {
            $this->assertCount(18, $p["all-shown-$w"], $o);
            $this->assertSame(0, $p["all-scroll-$w"], "no sideways scroll at $w");
            $this->assertSame(0, $p["hugging-scroll-$w"], "no sideways scroll at $w");
            $this->assertLessThanOrEqual(20, max($p["all-kinds-$w"]), "each kind on one line at $w: " . json_encode($p["all-kinds-$w"]));
            $this->assertSame(['Hugging Face datasets', 'Hugging Face models'], $p["hugging-shown-$w"]);
            $this->assertSame([0, true], $p["none-$w"], 'No source matches.');
            $this->assertFalse($p["dash-$w"], 'no em dash');
            $this->assertSame([true, 'Needs its key', true], $p["keyed-$w"], 'a source that needs a key waits for it, its field at a usable width');
            $this->assertSame('Data read without a person\'s sign-in (No', $p["terms-$w"], 'its terms open on their storage rules');
        }
        $this->assertSame([[true, '16 of 18 on'], [false, '15 of 18 on'], [false, '15 of 18 on']], [$p['before-1366'], $p['after-1366'], $p['reloaded-1366']]);
        $this->assertSame([[false, '15 of 18 on'], [true, '16 of 18 on'], [true, '16 of 18 on']], [$p['before-390'], $p['after-390'], $p['reloaded-390']]);
        $this->assertTrue((new DataSourceSettings(new SettingsStore($storage)))->choice()->offers(\App\Lib\Engine\DataApi\DataApis::installed()->get('ted')),
            'on again, as its default: nothing kept');
    }
}
