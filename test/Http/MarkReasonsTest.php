<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Feedback\LabelStore;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileRowRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};

/**
 * Structured marks over HTTP: a reason code with a row mark (POST /datasets/{id}/rows/mark) and
 * a cell marked wrong (POST /datasets/{id}/cells/mark), both labelled per workspace.
 */
class MarkReasonsTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST'], $_SERVER['PHP_AUTH_USER']);
        parent::tearDown();
    }

    private function seed(): string
    {
        return $this->svc->createCustomDataset(WorkspaceContext::default(), 'Shops in town', [
            ['name' => 'name', 'type' => 'string', 'required' => true],
            ['name' => 'phone', 'type' => 'phone'],
        ])->id;
    }

    private function addRow(string $dsId, string $name, string $phone = '+212522000001'): string
    {
        $id = RunService::newRowId();
        (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow(
            $id, $dsId, 1, ['name' => $name, 'phone' => $phone],
            ['host' => 'shops.example', 'url' => 'https://shops.example/list'], [], 80, 'pending', null, $id,
        ));
        return $id;
    }

    private function htmx(string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try {
            return $this->post($path, $body);
        } finally {
            unset($_SERVER['HTTP_HX_REQUEST']);
        }
    }

    private function labels(): LabelStore
    {
        return new LabelStore($this->tmpDir . '/labels');
    }

    public function test_a_cut_with_a_reason_code_shows_its_reason_and_is_labelled(): void
    {
        $id = $this->seed();
        $r = $this->addRow($id, 'Shop A');
        $_SERVER['PHP_AUTH_USER'] = 'alice';

        $body = $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$r], 'mark' => 'cut', 'sheet' => 'cut',
            'codes' => [$r => 'duplicate'], 'reasons' => [$r => 'same as Shop B']])->assertOk()->getBody();

        $this->assertStringContainsString('data-code="duplicate"', $body);
        $this->assertStringContainsString('data-reason="Duplicate: same as Shop B"', $body);
        $l = $this->labels()->current('default');
        $this->assertSame(['cut', 'duplicate', 'alice'], [$l[0]['mark'], $l[0]['code'], $l[0]['user']]);
    }

    public function test_a_bulk_cut_takes_one_shared_code(): void
    {
        $id = $this->seed();
        $a = $this->addRow($id, 'A');
        $b = $this->addRow($id, 'B');
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$a, $b], 'mark' => 'cut', 'code' => 'outside_area'])->assertOk();
        $this->assertSame(['outside_area', 'outside_area'], array_map(fn($x) => $x->reviewCode, $this->svc->rows($id, ['includeCut' => true])));
        $this->assertCount(2, $this->labels()->current('default'));
    }

    public function test_a_marked_cell_shows_struck_leaves_the_export_and_comes_back_when_cleared(): void
    {
        $id = $this->seed();
        $r = $this->addRow($id, 'Shop A', '+212522999999');

        $body = $this->htmx('/datasets/' . $id . '/cells/mark', ['row' => $r, 'column' => 'phone', 'code' => 'other_entity'])->assertOk()->getBody();
        $this->assertStringContainsString('data-cell-marks="', $body);
        $this->assertMatchesRegularExpression('#<td dir="auto" class="mk" title="Marked wrong, left out: \+212522999999">\+212522999999</td>#', $body, 'visible as marked');
        $this->assertSame('other_entity', $this->labels()->current('default')[0]['code']);
        $csv = $this->get('/datasets/' . $id . '/export?format=csv')->getBody();
        $this->assertStringContainsString('Shop A', $csv);
        $this->assertStringNotContainsString('212522999999', $csv, 'out of the export');

        $back = $this->htmx('/datasets/' . $id . '/cells/mark', ['row' => $r, 'column' => 'phone', 'code' => 'clear'])->assertOk()->getBody();
        $this->assertStringContainsString('title="+212522999999">+212522999999</td>', $back);
        $this->assertStringNotContainsString('data-cell-marks', $back);
    }

    public function test_a_wrong_column_value_moves_where_the_menu_says(): void
    {
        $id = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Shops', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'phone'], ['name' => 'notes', 'type' => 'string'],
        ])->id;
        $r = $this->addRow($id, 'Shop A', 'closed on mondays');
        $this->get('/datasets/' . $id)->assertOk()->assertSee('data-col="notes" data-type="string"')->assertSee('data-move-list');
        $body = $this->htmx('/datasets/' . $id . '/cells/mark', ['row' => $r, 'column' => 'phone', 'code' => 'wrong_column', 'move_to' => 'notes'])->assertOk()->getBody();
        $this->assertStringContainsString('>closed on mondays</td>', $body);
        $this->assertSame('closed on mondays', $this->svc->rows($id)[0]->fields['notes']);
        $this->assertSame(422, $this->htmx('/datasets/' . $id . '/cells/mark', ['row' => $r, 'column' => 'name', 'code' => 'wrong_column', 'move_to' => 'phone'])->getStatus());
    }

    public function test_a_cell_mark_on_an_unknown_column_or_reason_is_refused(): void
    {
        $id = $this->seed();
        $r = $this->addRow($id, 'Shop A');
        $bad = $this->htmx('/datasets/' . $id . '/cells/mark', ['row' => $r, 'column' => 'nope', 'code' => 'wrong_value']);
        $this->assertSame(422, $bad->getStatus());
        $this->assertStringContainsString('class="msg err bare" role="alert"', $bad->getBody());
        $this->assertSame(422, $this->htmx('/datasets/' . $id . '/cells/mark', ['row' => $r, 'column' => 'phone', 'code' => 'duplicate'])->getStatus());
        $this->assertSame([], $this->labels()->all('default'));
    }

    public function test_the_grid_header_names_each_column_for_the_cell_bar(): void
    {
        $id = $this->seed();
        $this->addRow($id, 'Shop A');
        $this->get('/datasets/' . $id)->assertOk()->assertSee('data-col="phone"');
    }

    public function test_the_cell_bar_offers_mark_wrong(): void
    {
        $id = $this->seed();
        $this->addRow($id, 'Shop A');
        $body = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('id="wb-mark"', $body);
        foreach (['wrong_value', 'wrong_column', 'other_entity', 'clear'] as $code) {
            $this->assertStringContainsString('data-cell-code="' . $code . '"', $body);
        }
        // What the picker and the menu do on clicks: MarkPickerBrowserTest.
    }
}
