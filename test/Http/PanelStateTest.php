<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{SearchState, WorkspaceContext};
use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};
use App\Lib\Settings\{ColumnWidths, SettingsStore};

/**
 * The Details panel's state (spec 2.7): POST /settings/ui keeps it for the person (open, width within 320 to 640 px,
 * nothing else), and the workbook renders it at first paint: docked, folded or not, at that width; a first visit is
 * open at the window's own default width. The panel is complementary content (aria-label Details), not a dialog, with
 * its splitter and its rail. No Find duplicates anywhere: the line under the marks line says them after a pass.
 */
class PanelStateTest extends ScourjetHttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
    }

    private function page(): string
    {
        $svc = RunServiceProvider::resolve();
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string']]);
        $svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'done'])->toArray()]);
        return $this->get('/datasets/' . $ds->id)->assertOk()->getBody();
    }

    public function test_a_first_visit_opens_the_command_center(): void
    {
        // Spec 6.4: the command center on the left, open at first paint; the views over the table, closed.
        $page = $this->page();
        $this->assertMatchesRegularExpression('#<div class="view live cc-on" id="workbook"[^>]*data-screen="workbook"#', $page);
        $this->assertStringContainsString('<aside class="cc" id="cc" aria-label="Command center"', $page);
        $this->assertMatchesRegularExpression('#<button class="circ sm cc-fold" type="button" data-cc-fold aria-controls="cc" aria-expanded="true" aria-label="Fold the command center"#', $page);
        $this->assertStringContainsString('<aside class="sheet" id="details" aria-label="Search views" data-base=', $page);
        $this->assertMatchesRegularExpression('#<aside class="sheet" id="details"[^>]*hidden>#', $page);
        $this->assertStringNotContainsString('Find duplicates', $page, 'no button: the look after each pass says them (#wb-dupes)');
        $this->assertStringNotContainsString('role="separator"', $page, 'no resize handle: the frame is 400 px');
    }

    public function test_the_state_is_saved_within_its_bounds_and_rendered_at_first_paint(): void
    {
        $this->post('/settings/ui', ['panel_open' => '0', 'panel_width' => '512', 'theme' => 'dark'])->assertStatus(204);
        $this->assertSame(['open' => false, 'width' => 512], (new SettingsStore($this->tmpDir))->get('default')['ui']['panel']);
        $page = $this->page();
        $this->assertMatchesRegularExpression('#<div class="view live cc-on cc-folded" id="workbook"#', $page, 'folded, remembered, at first paint');
        $this->assertArrayNotHasKey('theme', (new SettingsStore($this->tmpDir))->get('default')['ui'], 'only the panel\'s two keys');

        $this->post('/settings/ui', ['panel_width' => '9000'])->assertStatus(204);
        $this->assertSame(640, (new SettingsStore($this->tmpDir))->get('default')['ui']['panel']['width']);
        $this->post('/settings/ui', ['panel_width' => '100', 'panel_open' => '1'])->assertStatus(204);
        $this->assertSame(['open' => true, 'width' => 320], (new SettingsStore($this->tmpDir))->get('default')['ui']['panel']);
        $this->post('/settings/ui', ['panel_width' => '0'])->assertStatus(204);
        $this->assertNull((new SettingsStore($this->tmpDir))->get('default')['ui']['panel']['width'], '0: back to the window\'s default');
        $this->assertMatchesRegularExpression('#<div class="view live cc-on" id="workbook"#', $this->page());
    }

    public function test_column_widths_are_saved_per_search_and_rendered_with_the_grid(): void
    {
        $svc = RunServiceProvider::resolve();
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string'], ['name' => 'phone', 'type' => 'string']]);
        $svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'done'])->toArray()]);
        $row = \App\Lib\Harvester\Service\RunService::newRowId();   // a row, so the grid is on the page
        (new \App\Lib\Harvester\Repository\File\FileRowRepository($this->tmpDir . '/rows'))->save(new \App\Lib\Harvester\Domain\DatasetRow($row, $ds->id, 1,
            ['name' => 'Clinic A', 'phone' => '1'], ['host' => 'rows.example', 'url' => 'https://rows.example/a'], [], 80, 'pending', null, $row));
        $widths = fn(string $id): array => ColumnWidths::of((new SettingsStore($this->tmpDir))->get('default'), $id);

        $this->post('/settings/ui', ['col_widths_ds' => $ds->id, 'col_widths' => '{"name":180}'])->assertStatus(204);
        $this->assertSame(['name' => 180], $widths($ds->id));
        $this->post('/settings/ui', ['col_widths_ds' => $ds->id, 'col_widths' => 'not json'])->assertStatus(204);
        $this->assertSame(['name' => 180], $widths($ds->id), 'no object: nothing saved');
        $this->assertArrayNotHasKey('panel', (new SettingsStore($this->tmpDir))->get('default')['ui'], 'the panel untouched');

        // A search that is not the person's workspace's (none by that id, a path, another workspace's): refused, nothing saved.
        $other = $svc->createCustomDataset(new WorkspaceContext('ws_other'), 'Bakeries in Porto', [['name' => 'name', 'type' => 'string']]);
        foreach (['ds1', '../' . $ds->id, $other->id] as $id) {
            $this->post('/settings/ui', ['col_widths_ds' => $id, 'col_widths' => '{"name":300}', 'panel_open' => '0'])->assertStatus(404);
            $this->assertSame([], $widths($id), $id);
        }
        $this->assertArrayNotHasKey('panel', (new SettingsStore($this->tmpDir))->get('default')['ui'], 'a refused post saves nothing at all');
        $this->assertSame(['name' => 180], $widths($ds->id));

        $this->post('/settings/ui', ['col_widths_ds' => $ds->id, 'col_widths' => '{"phone":240}'])->assertStatus(204);
        $page = $this->get('/datasets/' . $ds->id)->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<table class="grid" style="min-width:\d+px" data-col-default="150" data-col-widths="\{&quot;phone&quot;:240\}">#', $page);
        $this->assertStringContainsString('<col data-col="name"><col data-col="phone">', $page);
        $this->post('/settings/ui', ['col_widths_ds' => $ds->id, 'col_widths' => '{}'])->assertStatus(204);
        $this->assertStringContainsString('data-col-widths="{}"', $this->get('/datasets/' . $ds->id)->getBody(), 'cleared');
    }
}
