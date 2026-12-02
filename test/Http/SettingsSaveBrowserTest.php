<?php

namespace App\Test\Http;

use App\Lib\Settings\SettingsStore;
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Every Save in Settings, in a real headless Chrome against the self-hosted app: clicked twice while its answer is on its way
 * (each POST held 800 ms), it shows a spinner with its busy words at once, takes no second click and sends one request; the
 * answer then puts the form back with its words. A QA pass reported the AI limit's Save left as it was and sending two
 * POSTs (QA A-6): its driver's second click waited for the button's aria-disabled to clear, so it was a second save after
 * the first was answered; a click while one is on its way is swallowed (sj.js sjBusy). SJ_FLOW_SHOTS=<dir> keeps the screenshots.
 */
#[Group('browser')]
final class SettingsSaveBrowserTest extends TestCase
{
    use BrowserFlows;

    /** Every POST the page makes is counted and held 800 ms before it leaves. */
    private const HOLD = <<<'JS'
(() => {
  window.__posts = [];
  const open = XMLHttpRequest.prototype.open, send = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.open = function (m, u) { this.__m = String(m).toUpperCase(); this.__u = String(u); return open.apply(this, arguments); };
  XMLHttpRequest.prototype.send = function (b) {
    const x = this;
    if (x.__m !== 'POST') { return send.call(x, b); }
    window.__posts.push(x.__u);
    setTimeout(() => send.call(x, b), 800);
  };
  return true;
})()
JS;

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_settings_save_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_settings_save_');
    }

    /** Two clicks on the form's Save (the form whose action is $action, its first submit), then how the button looks. */
    private static function twice(string $action, string $button = 'button[type="submit"]'): string
    {
        $b = "document.querySelector('form[action=\"" . $action . "\"] " . str_replace("'", "\\'", $button) . "')";
        return '(() => { const b = ' . $b . '; b.scrollIntoView({block: "center"}); b.click(); b.click();'
            . ' return {busy: b.classList.contains("is-busy"), spin: !!b.querySelector(".spin"), disabled: b.getAttribute("aria-disabled"), words: b.textContent.trim()}; })()';
    }

    public function test_every_save_shows_its_spinner_and_sends_one_request_however_often_it_is_clicked(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/storage';
        mkdir($storage);
        (new SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used'], 'llm' => ['budget_monthly_usd' => 2]]);
        $this->server = $this->serveApp($storage, ['SJ_PARKED_ON' => 'data_apis']);
        $saves = [
            'llm' => [['/settings/llm', 'Saving…']],
            'notifications' => [['/settings/notifications', 'Saving…'], ['/settings/search', 'Saving…'], ['/settings/export', 'Saving…'], ['/settings/mail', 'Saving…']],
            'providers' => [['/settings/connections', 'Saving…']],
            'routing' => [['/settings/roles', 'Saving…']],
            'sources' => [['/settings/sources', 'Saving…']],
        ];
        $flows = [];
        foreach ($saves as $tab => $forms) {
            foreach ($forms as $i => [$action]) {
                $flows[] = ['name' => "$tab-$i", 'path' => '/settings?tab=' . $tab, 'widths' => [[1280, 900]], 'steps' => [
                    ['js' => self::HOLD],
                    ['probe' => "pending-$tab-$i", 'js' => self::twice($action)],
                    ...($tab === 'llm' ? [['shot' => 'settings-save-pending']] : []),
                    ['pause' => 1600],
                    ['probe' => "posts-$tab-$i", 'js' => 'window.__posts.length'],
                    ['probe' => "after-$tab-$i", 'js' => "(() => { const b = document.querySelector('form[action=\"" . $action . "\"] button[type=\"submit\"]'); return b ? {busy: b.classList.contains('is-busy'), words: b.textContent.trim()} : null; })()"],
                ]];
            }
        }
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o);
        $this->assertSame([], $out['pageErrors'], $o);
        foreach ($saves as $tab => $forms) {
            foreach ($forms as $i => [$action, $busy]) {
                $this->assertSame(['busy' => true, 'spin' => true, 'disabled' => 'true', 'words' => $busy], $p["pending-$tab-$i-1280"], "$action, pending: $o");
                $this->assertSame(1, $p["posts-$tab-$i-1280"], "$action: one request for two clicks: $o");
                $this->assertFalse($p["after-$tab-$i-1280"]['busy'] ?? true, "$action: its own words once answered: $o");
            }
        }
    }
}
