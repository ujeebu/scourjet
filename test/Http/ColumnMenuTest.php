<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{DatasetRow, Run, RunStatus, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileRowRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider, Workbook};

/** The column header menu: POST /datasets/{id}/schema with column_menu=save|add|hide|show|remove. */
class ColumnMenuTest extends ScourjetHttpTestCase
{
    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        parent::tearDown();
    }

    private function seed(bool $withRun = false): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ]);
        if ($withRun) {
            $this->addRow($ds->id, ['name' => 'Dr Amal', 'phone' => '+212522000001']);
            (new FileRunRepository($this->tmpDir . '/runs'))->save(new Run(bin2hex(random_bytes(8)), $ds->id, 'plan', 1,
                RunStatus::Complete, '2026-11-01T10:00:00Z', '2026-11-01T10:04:00Z', [], null));
        }
        return $ds->id;
    }

    private function addRow(string $dsId, array $fields): void
    {
        $id = bin2hex(random_bytes(8));
        (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow(
            $id, $dsId, 1, $fields, ['host' => 'clinic.example', 'url' => 'https://clinic.example/c'], [], 80, 'pending', null, $id,
        ));
    }

    private function menu(string $id, array $body): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->post('/datasets/' . $id . '/schema', $body); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    public function test_column_menus_link_to_the_columns_tab(): void
    {
        // The table's Columns menu links to the pane; before there is a table, the command center's Columns opens it (spec item 21).
        $body = $this->get('/datasets/' . $this->seed(true))->assertOk()->getBody();
        $this->assertStringContainsString('href="#details=columns" data-details="columns">Edit all columns</a>', $body);
        $this->assertStringContainsString('data-cmd="columns">Columns</button>', $this->get('/datasets/' . $this->seed())->assertOk()->getBody());
    }

    /** The Columns pane as the page loads it (spec item 21: adding a column and the hidden columns' Show are there). */
    private function pane(string $id): string
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->get('/datasets/' . $id . '/details/columns')->assertOk()->getBody(); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    public function test_add_column_appears_in_header_and_schema(): void
    {
        $id = $this->seed(true);   // adding is allowed after rows exist
        $res = $this->menu($id, ['column_menu' => 'add', 'name' => 'email', 'type' => 'email', 'validation' => 'email'])->assertOk();
        $res->assertSee('Email')->assertDontSee('<html');   // the refreshed header rows

        $fields = $this->svc->getDataset($id)->schema;
        $this->assertSame(['name', 'phone', 'email'], array_column($fields, 'name'));
        $this->assertSame('email', $fields[2]['type']);
        $this->assertSame('email', $fields[2]['validator']);

        $page = $this->get('/datasets/' . $id)->assertOk();
        $this->assertStringContainsString('Fills from the next run', $this->pane($id), 'the add form, in the Columns pane');
        $this->assertMatchesRegularExpression('#<th[^>]*>.*Email#s', $page->getBody());
        // The existing row shows the new column as missing.
        $this->assertStringContainsString('aria-label="missing"', $page->getBody());
    }

    public function test_fill_prompt_shows_estimate(): void
    {
        $id = $this->seed(true);
        $rowId = bin2hex(random_bytes(8));
        (new FileRowRepository($this->tmpDir . '/rows'))->save(new DatasetRow($rowId, $id, 1, ['name' => 'Dr Bina'],
            ['host' => 'dir.example', 'url' => 'https://dir.example/list', 'detail_url' => 'https://dir.example/p/bina'], [], 80, 'pending', null, $rowId));
        $this->svc->updateDataset($id, ['search' => ['id' => 's1', 'status' => 'done', 'stopReason' => 'max_rows',
            'passLog' => ['r1' => ['rows' => 2, 'credits' => 30, 'seconds' => 60, 'pages' => 10]]]]);

        $res = $this->menu($id, ['column_menu' => 'add', 'name' => 'email', 'type' => 'email'])->assertOk();
        $body = $res->getBody();

        // One of the two rows has a page to read it from: 3 credits per page (30 over 10), and the
        // LLM read priced apart.
        $this->assertStringContainsString('<div id="wb-strip" hx-swap-oob="true" aria-live="polite">', $body);
        // The price in the edition's units, as the next run's is (SpendCopy): 3 credits and $0.007 of AI.
        $this->assertStringContainsString('Fill <b>Email</b> for 1 of the 2 existing rows? <b>About 3 credits and under $0.01 of AI</b> (0 rows from saved pages, 1 needs a fresh read).', $body);
        $this->assertStringContainsString('action="/datasets/' . $id . '/search/fill"', $body);
        $this->assertStringContainsString('<input type="hidden" name="field" value="email"><button class="btn" type="submit" autofocus data-busy="Starting…">Fill now</button>', $body);
        $this->assertStringContainsString('"message":"Column added."', $res->getHeader('HX-Trigger'), 'no "fills from the next pass" on a finished search');
        $this->assertStringContainsString('action="/datasets/' . $id . '/search/later"', $body);
        $this->assertStringContainsString('>Later</button>', $body);

        // A row whose page is saved is read again from the saved copy: only the LLM read is paid.
        $this->svc->pageCache($this->svc->getDataset($id))->put('https://dir.example/p/bina', 'markdown', '# Dr Bina', 3, 'markdown');
        $body = $this->menu($id, ['column_menu' => 'add', 'name' => 'fax', 'type' => 'phone'])->assertOk()->getBody();
        $this->assertStringContainsString('Fill <b>Fax</b> for 1 of the 2 existing rows? <b>Under $0.01 of AI</b> (1 row from saved pages, 0 need a fresh read).', $body, 'never "about under"');

        // At its credit cap the search stays done: a red notice instead of the decision.
        $this->svc->updateDataset($id, ['search' => ['id' => 's1', 'status' => 'done', 'stopReason' => 'max_credits', 'credits' => 3000]]);
        $body = $this->menu($id, ['column_menu' => 'add', 'name' => 'mobile2', 'type' => 'phone'])->assertOk()->getBody();
        $this->assertStringContainsString('<p class="msg err" role="alert">Can\'t fill Mobile2: this search has used its 3,000-credit limit.', $body);
        $this->assertStringNotContainsString('Fill now', $body);

        // A running search fills a new column in its next round: no prompt.
        $this->svc->updateDataset($id, ['search' => ['id' => 's1', 'status' => 'running']]);
        $this->assertStringNotContainsString('wb-strip', $this->menu($id, ['column_menu' => 'add', 'name' => 'mobile', 'type' => 'phone'])->getBody());
    }

    public function test_fill_now_at_the_credit_cap_is_refused_in_red(): void
    {
        $id = $this->seed(true);
        $this->svc->updateDataset($id, ['search' => ['id' => 's1', 'status' => 'done', 'stopReason' => 'max_credits', 'credits' => 3000]]);
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { $res = $this->post('/datasets/' . $id . '/search/fill', ['field' => 'phone']); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
        $res->assertOk();
        $this->assertStringContainsString('used its credit limit', $res->getHeader('HX-Trigger'));
        $this->assertStringContainsString('"type":"error"', $res->getHeader('HX-Trigger'));
        $this->assertSame('done', $this->svc->getDataset($id)->search['status']);
    }

    public function test_fill_later_leaves_the_column_empty(): void
    {
        $id = $this->seed(true);
        $this->svc->updateDataset($id, ['search' => ['id' => 's1', 'status' => 'done', 'stopReason' => 'max_rows']]);
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { $res = $this->post('/datasets/' . $id . '/search/later', []); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
        $res->assertOk()->assertSee('id="wb-strip"')->assertDontSee('Fill now');
        $this->assertSame('done', $this->svc->getDataset($id)->search['status']);
    }

    public function test_add_column_rejects_an_existing_name(): void
    {
        $id = $this->seed();
        $this->menu($id, ['column_menu' => 'add', 'name' => 'Phone', 'type' => 'string'])->assertOk();
        $this->menu($id, ['column_menu' => 'add', 'name' => 'phone', 'type' => 'string'])->assertOk();
        $this->assertSame(['name', 'phone'], array_column($this->svc->getDataset($id)->schema, 'name'));
    }

    public function test_toggle_unique_updates_dedup_key(): void
    {
        $id = $this->seed();
        $this->menu($id, ['column_menu' => 'save', 'col' => '0', 'name' => 'name', 'type' => 'string', 'unique' => '1'])->assertOk();
        $this->assertSame(['name'], $this->svc->getDataset($id)->dedupKey);

        $this->menu($id, ['column_menu' => 'save', 'col' => '1', 'name' => 'phone', 'type' => 'phone', 'unique' => '1'])->assertOk();
        $this->assertSame(['name+phone'], $this->svc->getDataset($id)->dedupKey);   // one rule: ticked fields make one key

        $this->menu($id, ['column_menu' => 'save', 'col' => '0', 'name' => 'name', 'type' => 'string'])->assertOk();
        $this->assertSame(['phone'], $this->svc->getDataset($id)->dedupKey);
        $this->menu($id, ['column_menu' => 'save', 'col' => '1', 'name' => 'phone', 'type' => 'phone'])->assertOk();
        $this->assertSame([], $this->svc->getDataset($id)->dedupKey);   // no ticks clears it
    }

    public function test_save_sets_validator_and_argument(): void
    {
        $id = $this->seed();
        $this->menu($id, ['column_menu' => 'save', 'col' => '1', 'name' => 'phone', 'type' => 'phone', 'validation' => 'phone', 'validation_arg' => 'MA'])->assertOk();
        $this->assertSame('phone:MA', $this->svc->getDataset($id)->schema[1]['validator']);
    }

    public function test_hide_column_persists(): void
    {
        $id = $this->seed(true);
        $this->menu($id, ['column_menu' => 'hide', 'col' => '1'])->assertOk();
        $ds = $this->svc->getDataset($id);
        $this->assertSame(['phone'], $ds->output['hidden_columns']);
        $this->assertSame(['name', 'phone'], array_column($ds->schema, 'name'), 'hiding keeps the column in the schema');

        $page = $this->get('/datasets/' . $id)->assertOk()->assertSee('Dr Amal')->assertDontSee('+212522000001');
        $this->assertStringNotContainsString('<span class="hdn">Phone</span>', $page->getBody());
        $this->assertStringContainsString('Show Phone', $this->pane($id), 'the Columns pane offers it back');

        // Streamed rows follow the same rule, and a row stays complete by its hidden values too.
        $row = $this->svc->rows($id)[0];
        $g = Workbook::gridRow($row, Workbook::columns($ds), Workbook::hidden($ds));
        $this->assertSame(['Dr Amal'], $g['cells']);
        $this->assertTrue($g['complete']);

        $this->menu($id, ['column_menu' => 'show', 'col' => '1'])->assertOk();
        $this->assertSame([], $this->svc->getDataset($id)->output['hidden_columns']);
        $this->get('/datasets/' . $id)->assertSee('+212522000001');
    }

    public function test_names_and_types_stay_fixed_once_rows_exist(): void
    {
        $id = $this->seed(true);
        $this->menu($id, ['column_menu' => 'save', 'col' => '0', 'name' => 'renamed', 'type' => 'number', 'unique' => '1'])->assertOk();
        $f = $this->svc->getDataset($id)->schema[0];
        $this->assertSame('name', $f['name']);
        $this->assertSame('string', $f['type']);
        $this->assertSame(['name'], $this->svc->getDataset($id)->dedupKey);
        $this->get('/datasets/' . $id)->assertSee('fixed once rows exist');
    }

    public function test_rename_before_the_first_pass_moves_hidden_and_unique(): void
    {
        $id = $this->seed();
        $this->menu($id, ['column_menu' => 'hide', 'col' => '1']);
        $this->menu($id, ['column_menu' => 'save', 'col' => '1', 'name' => 'mobile', 'type' => 'phone', 'unique' => '1'])->assertOk();
        $ds = $this->svc->getDataset($id);
        $this->assertSame(['name', 'mobile'], array_column($ds->schema, 'name'));
        $this->assertSame(['mobile'], $ds->output['hidden_columns']);
        $this->assertSame(['mobile'], $ds->dedupKey);
    }

    public function test_remove_column_drops_it_from_schema_hidden_and_key(): void
    {
        $id = $this->seed();
        $this->menu($id, ['column_menu' => 'save', 'col' => '1', 'name' => 'phone', 'type' => 'phone', 'unique' => '1']);
        $this->menu($id, ['column_menu' => 'remove', 'col' => '1'])->assertOk();
        $ds = $this->svc->getDataset($id);
        $this->assertSame(['name'], array_column($ds->schema, 'name'));
        $this->assertSame([], $ds->dedupKey);

        $this->menu($id, ['column_menu' => 'remove', 'col' => '0'])->assertOk();   // the last column stays
        $this->assertSame(['name'], array_column($this->svc->getDataset($id)->schema, 'name'));
    }

    public function test_page_has_a_menu_per_column_and_the_columns_pane_the_empty_one_for_new(): void
    {
        $id = $this->seed(true);
        $page = $this->get('/datasets/' . $id)->assertOk();
        $body = $page->getBody();
        $this->assertSame(2, preg_match_all('#<th[^>]*>\s*<button[^>]*data-menu data-menu-target="\#cm-\d+"#', $body));
        // Adding a column is the command center's (spec item 21): no "+ Column" in the workbook, the Columns pane has the form.
        $this->assertStringNotContainsString('cm-new', $body);
        $this->assertStringContainsString('Remove column', $body);
        $this->assertStringNotContainsString('confirm(', $body);
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { $pane = $this->get('/datasets/' . $id . '/details/columns')->assertOk()->getBody(); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
        $this->assertMatchesRegularExpression('#<h3 id="cp-add">Add a column</h3>\s*<form class="cmform" method="post" action="/datasets/' . $id . '/schema" data-col-pane>#', $pane);
        $this->assertStringContainsString('Fills from the next run', $pane);
        $this->assertStringContainsString('<button class="btn sm" type="submit" name="column_menu" value="add" data-busy="Adding…">Add column</button>', $pane);
        $this->assertStringContainsString('<h3 id="cp-hidden">Hidden columns</h3>', $pane);
        $this->assertStringNotContainsString('data-col-add', $pane, 'one way to add a column');
    }

    public function test_without_htmx_the_post_redirects_back(): void
    {
        $id = $this->seed();
        $this->post('/datasets/' . $id . '/schema', ['column_menu' => 'hide', 'col' => '0'])->assertRedirect('/datasets/' . $id);
    }

    public function test_column_edits_keep_other_schema_keys(): void
    {
        $id = $this->seed();
        $ds = $this->svc->getDataset($id);
        $schema = $ds->schema;
        $schema[1]['description'] = 'Reception line';
        $this->svc->updateDataset($id, ['schema' => $schema]);
        $this->menu($id, ['column_menu' => 'add', 'name' => 'email', 'type' => 'email'])->assertOk();
        $this->menu($id, ['column_menu' => 'save', 'col' => '1', 'name' => 'mobile', 'type' => 'phone'])->assertOk();
        $this->menu($id, ['column_menu' => 'remove', 'col' => '0'])->assertOk();
        $f = $this->svc->getDataset($id)->schema;
        $this->assertSame(['mobile', 'email'], array_column($f, 'name'));
        $this->assertSame('Reception line', $f[0]['description']);
    }

    public function test_remove_warns_when_the_column_is_part_of_the_duplicate_rule(): void
    {
        $id = $this->seed(true);
        $this->menu($id, ['column_menu' => 'save', 'col' => '0', 'name' => 'name', 'unique' => '1']);
        $body = $this->get('/datasets/' . $id)->getBody();
        $this->assertSame(1, substr_count($body, 'part of the duplicate rule'));
    }
}
