<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunServiceFactory};
use App\Test\Support\{SearchStates, TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * "+ Column" leaves the workbook (spec item 21), in a real headless Chrome against the self-hosted router, at 1440 and 390 px,
 * on a done search with one hidden column: the workbook's toolbar has no "+ Column"; the Columns pane always has "Add a column"
 * and "Hidden columns". A column added there is in the table's header and in the pane, which loads again; "/add Email" from
 * the prompt adds one too; Show on a hidden column in the pane brings it back to the header. No sideways scroll, no dash or
 * exclamation mark.
 */
#[Group('browser')]
final class AddColumnBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];
    private const SCROLL = 'document.documentElement.scrollWidth - document.documentElement.clientWidth';
    private const HEADER = "[...document.querySelectorAll('#wb-head tr.names th[data-col] .hdn')].map(e => e.textContent.trim())";
    private const PANE_COLUMNS = "[...document.querySelectorAll('#details-pane #setup-columns input[name$=\"[name]\"]')].map(i => i.value)";
    private const HAS = "(n => [...document.querySelectorAll('#wb-head tr.names th[data-col] .hdn')].some(e => e.textContent.trim() === n))";

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_add_column_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_add_column_');
    }

    /** @param mixed $violations axe's answer @return list<string> its nodes in the pane's two sections */
    private static function inPane(mixed $violations): array
    {
        if (!is_array($violations)) { return ['axe did not run']; }
        $nodes = [];
        foreach ($violations as $v) {
            foreach ($v['nodes'] as $n) { if (str_contains($n, 'cc-colpane') || str_contains($n, 'data-col-pane') || str_contains($n, '#cp-')) { $nodes[] = $v['id'] . ': ' . $n; } }
        }
        return $nodes;
    }

    public function test_columns_are_added_in_the_columns_pane_and_by_add_not_from_the_workbook(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/storage';
        mkdir($storage);
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $svc = RunServiceFactory::fileBacked($storage, null, $exec, $dispatcher);
        (new \App\Lib\Settings\SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $flows = [];
        $ids = [];
        foreach (self::WIDTHS as $wh) {
            $ids[$wh[0]] = $id = SearchStates::done($svc, $storage, 6, 2, ['extraColumns' => [['name' => 'phone_number', 'type' => 'string']]]);
            $svc->patchDataset($id, static fn(Dataset $d): array => ['output' => array_merge($d->output, ['hidden_columns' => ['phone_number']])]);
            $flows[] = ['name' => 'add-column', 'path' => '/datasets/' . $id, 'widths' => [$wh], 'steps' => [
                ['probe' => 'toolbar-add', 'js' => "[...document.querySelectorAll('.wb-tb *')].filter(e => e.childElementCount === 0 && e.textContent.trim() === '+ Column').map(e => e.outerHTML.slice(0, 120))"],
                ['probe' => 'menu-gone', 'js' => "!document.getElementById('cm-new') && !document.querySelector('[data-add-column]')"],
                ['probe' => 'header-before', 'js' => self::HEADER],
                ['click' => '#wb-chips [data-cmd="columns"]'],
                ['wait' => "!!document.querySelector('#details-pane .cc-colpane form[data-col-pane] input[name=\"name\"]')"],
                ['probe' => 'pane-sections', 'js' => "[...document.querySelectorAll('#details-pane h3')].filter(h => h.getClientRects().length > 0 && !h.classList.contains('sr-only')).map(h => h.textContent.trim())"],
                ['probe' => 'pane-hidden', 'js' => "[...document.querySelectorAll('#details-pane .cc-colpane [data-col-show] button')].map(b => b.textContent.trim())"],
                ['axe' => 'axe-pane', 'rules' => ['label', 'button-name', 'heading-order', 'color-contrast', 'aria-allowed-attr']],
                ['shot' => 'columns-pane'],
                ['focus' => '#details-pane .cc-colpane form[data-col-pane] input[name="name"]'],
                ['type' => 'Opening hours'],
                ['click' => '#details-pane .cc-colpane form[data-col-pane] button[name="column_menu"][value="add"]'],
                ['wait' => self::HAS . "('Opening hours') && [...document.querySelectorAll('#details-pane #setup-columns input[name$=\"[name]\"]')].some(i => i.value === 'Opening hours')"],
                ['pause' => 300],
                ['probe' => 'header-after-pane-add', 'js' => self::HEADER],
                ['probe' => 'pane-columns-after-add', 'js' => self::PANE_COLUMNS],
                ['probe' => 'pane-after-add', 'js' => "[...document.querySelectorAll('#details-pane h3')].filter(h => h.getClientRects().length > 0 && !h.classList.contains('sr-only')).map(h => h.textContent.trim())"],
                ['click' => '#details-pane .cc-colpane [data-col-show] button'],
                ['wait' => self::HAS . "('Phone number') && !document.querySelector('#details-pane .cc-colpane [data-col-show] button')"],
                ['pause' => 300],
                ['probe' => 'header-after-show', 'js' => self::HEADER],
                ['probe' => 'pane-hidden-after-show', 'js' => "(s => s ? s.textContent.replace(/\\s+/g, ' ').trim() : null)(document.querySelector('#details-pane .cc-colpane [data-col-hidden]'))"],
                ['click' => '#details [data-details-close]'],
                ['wait' => "document.getElementById('details').hidden"],
                ['focus' => '#cmp-text'],
                ['type' => '/add Email'],
                ['key' => 'Enter'],
                ['wait' => self::HAS . "('Email') && !document.querySelector('.htmx-request')"],
                ['pause' => 300],
                ['probe' => 'header-after-slash-add', 'js' => self::HEADER],
                ['probe' => 'prompt-after-slash-add', 'js' => "document.getElementById('cmp-text').value"],
                ['probe' => 'scroll', 'js' => self::SCROLL],
                ['copy' => 'copy'],
            ]];
        }
        $this->server = $this->serveApp($storage);
        $out = $this->runFlows($this->server, $flows);
        $p = $out['probes'];
        $o = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertSame([], $out['errors'], $o . "\n" . @file_get_contents($storage . '-server.log'));
        $this->assertSame([], $out['pageErrors'], 'no script error: ' . $o);

        foreach (self::WIDTHS as [$w]) {
            $at = ' at ' . $w . ': ' . $o;
            $this->assertSame([], $p["toolbar-add-$w"], 'no "+ Column" in the workbook' . $at);
            $this->assertTrue($p["menu-gone-$w"], $at);
            $this->assertSame(['Name', 'Phone'], $p["header-before-$w"], 'the hidden column is not in the header' . $at);
            $this->assertSame(['Add a column', 'Hidden columns'], $p["pane-sections-$w"], $at);
            $this->assertSame(['Show Phone number'], $p["pane-hidden-$w"], $at);
            $this->assertSame([], self::inPane($p["axe-pane-$w"]), 'the pane\'s two sections: ' . $at);
            $this->assertContains('Opening hours', $p["header-after-pane-add-$w"], $at);
            $this->assertContains('Opening hours', $p["pane-columns-after-add-$w"], 'the pane loads again with it' . $at);
            $this->assertSame(['Add a column', 'Hidden columns'], $p["pane-after-add-$w"], $at);
            $this->assertContains('Phone number', $p["header-after-show-$w"], 'Show in the pane brings it back' . $at);
            $this->assertStringContainsString('No hidden columns', (string) $p["pane-hidden-after-show-$w"], 'the section stays, saying so' . $at);
            $this->assertContains('Email', $p["header-after-slash-add-$w"], '"/add Email" still adds it' . $at);
            $this->assertSame('', $p["prompt-after-slash-add-$w"], $at);
            $this->assertSame([0, []], [$p["scroll-$w"], $p["copy-$w"]], $at);
            $names = array_column($svc->getDataset($ids[$w])->schema, 'name');
            $this->assertSame(['name', 'phone', 'phone_number', 'Opening hours', 'Email'], $names, 'stored once each' . $at);
            $this->assertSame([], \App\Lib\Harvester\Service\Workbook::hidden($svc->getDataset($ids[$w])), $at);
        }
    }
}
