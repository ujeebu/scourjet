<?php

namespace App\Test\Http;

use App\Lib\Harvester\Policy\{ContentChecks, ContentPolicy, PolicyCheck};
use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};
use App\Test\Support\FakePolicyLlm;
use PHPUnit\Framework\Attributes\Group;

/**
 * Home after the content check refused a request sent with its columns (review item 8), in a real headless Chrome as the
 * server renders it: Start is off while the request and its columns are as refused, on again once the refused column's
 * chip is removed, off again when the same column is put back, and on once the text changes.
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
class HomeRefusedBrowserTest extends ScourjetHttpTestCase
{
    use BrowserPage;

    private const DRIVER = <<<'JS'
var out = {}, $ = function (s) { return document.querySelector(s); };
try {
  var go = $('#go'), prompt = $('#prompt'), col = $('#colInput');
  var state = function () { return { off: go.disabled, cols: Array.prototype.map.call(document.querySelectorAll('#colBox input[type=hidden]'), function (i) { return i.value; }) }; };
  out.start = state();
  out.colsShown = !$('#colBox').hidden;   // a refused request's columns are open
  document.querySelectorAll('#colBox .sx-chip button')[1].click();
  out.removed = state();
  col.value = 'Home address';
  col.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
  out.putBack = state();
  prompt.value = prompt.value + ' in Leeds';
  prompt.dispatchEvent(new Event('input', { bubbles: true }));
  out.edited = state();
} catch (e) { out.error = String(e && e.stack || e); }
document.body.setAttribute('data-result', JSON.stringify(out));
JS;

    protected function tearDown(): void
    {
        ContentChecks::install(null);
        parent::tearDown();
    }

    public function test_start_comes_back_when_the_refused_column_is_removed(): void
    {
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
        ContentChecks::install(PolicyCheck::of(new ContentPolicy(new FakePolicyLlm(['private_people' => ['home address']]), $this->tmpDir . '/policy'), false));
        $to = (string) $this->post('/searches', ['prompt' => 'Nurses', 'columns' => ['Name', 'Home address']])->getHeader('Location');
        $html = $this->get($to)->assertOk()->getBody();
        $this->assertStringContainsString('id="go-refused"', $html);
        $out = $this->runInBrowser($html, '', self::DRIVER);

        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? ''));
        $this->assertSame(['off' => true, 'cols' => ['Name', 'Home address']], $out['start'], 'as refused: Start off');
        $this->assertTrue($out['colsShown'], 'its columns shown');
        $this->assertSame(['off' => false, 'cols' => ['Name']], $out['removed'], 'the refused column removed: Start on');
        $this->assertSame(['off' => true, 'cols' => ['Name', 'Home address']], $out['putBack'], 'put back as it was: off again');
        $this->assertFalse($out['edited']['off'], 'the text changed: on');
    }
}
