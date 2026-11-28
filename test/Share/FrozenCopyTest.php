<?php

namespace App\Test\Share;

use App\Lib\Harvester\Domain\{DatasetRow, Run, RunStatus, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileRowRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory};
use App\Lib\Share\{ColumnPrivacy, FrozenCopy};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The frozen copy a share link or an example shows (design section 3): the table's main view (found and not cut rows, in
 * table order, the shown columns, each value with its source), the request, "Collected on", the sites; never a column about
 * a person, a phone or an email column, a cut row, a mark or a note; refused when one row is a person; at most the cap.
 */
class FrozenCopyTest extends TestCase
{
    private string $dir;
    private RunService $svc;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_share_copy_');
        $this->svc = RunServiceFactory::fileBacked($this->dir);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_share_copy_');
    }

    /** @param list<array<string, mixed>> $schema @param array<string, mixed> $sources */
    private function search(array $schema, array $sources = ['entity_type' => 'bakery']): string
    {
        $ds = $this->svc->createCustomDataset(new WorkspaceContext('ws_a', 'cloud'), 'Bakeries in Porto with their phone and website', $schema, $sources);
        $this->svc->updateDataset($ds->id, ['request' => 'Bakeries in Porto with phone and website']);
        return $ds->id;
    }

    /** @param array<string, mixed> $fields @param array<string, string> $own column => the page that gave its value */
    private function row(string $ds, string $id, array $fields, array $own = [], string $state = 'pending', int $cycle = 1, array $flags = []): void
    {
        $sources = [];
        foreach ($own as $col => $url) {
            $sources[$col] = [['value' => $fields[$col], 'host' => (string) parse_url($url, PHP_URL_HOST), 'url' => $url, 'at' => '2026-11-20T10:00:00Z', 'flags' => $flags]];
        }
        (new FileRowRepository($this->dir . '/rows'))->save(new DatasetRow($id, $ds, $cycle, $fields,
            ['host' => 'list.example', 'url' => 'https://list.example/page'], [], 80, $state, $state === 'cut' ? 'not a bakery' : null, $id,
            $sources));
    }

    private function finishedRun(string $ds, string $finished, int $cycle = 1): void
    {
        (new FileRunRepository($this->dir . '/runs'))->save(new Run('run' . $cycle . substr(md5($finished), 0, 6), $ds, 'pv1', $cycle, RunStatus::Complete,
            '2026-11-20T09:00:00Z', $finished, [], null));
    }

    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
        ['name' => 'phone', 'type' => 'phone', 'validator' => 'phone'],
        ['name' => 'contact_email', 'type' => 'string', 'validator' => 'email'],
        ['name' => 'owner_name', 'type' => 'string'],
        ['name' => 'manager', 'type' => 'person'],
        ['name' => 'website', 'type' => 'url', 'validator' => 'url'],
        ['name' => 'city', 'type' => 'string'],
    ];

    public function test_the_copy_drops_person_phone_and_email_columns_and_names_why(): void
    {
        $ds = $this->search(self::SCHEMA);
        $this->row($ds, 'a1', ['name' => 'Padaria Ribeiro', 'phone' => '+351 22 000 0000', 'contact_email' => 'a@b.example', 'owner_name' => 'Ana Ribeiro',
            'manager' => 'Rui', 'website' => 'https://ribeiro.example', 'city' => 'Porto'], ['name' => 'https://guide.example/ribeiro', 'city' => 'https://city.example/r']);
        $copy = FrozenCopy::of($this->svc, $ds, 500, 1_800_000_000);

        $this->assertSame('', $copy['refusal']);
        $this->assertSame(['name', 'website', 'city'], array_column($copy['copy']['columns'], 'name'));
        $this->assertSame(['Name', 'Website', 'City'], array_column($copy['copy']['columns'], 'label'));
        $this->assertSame([
            ['name' => 'phone', 'label' => 'Phone', 'why' => ColumnPrivacy::CONTACT],
            ['name' => 'contact_email', 'label' => 'Contact email', 'why' => ColumnPrivacy::PERSON],
            ['name' => 'owner_name', 'label' => 'Owner name', 'why' => ColumnPrivacy::PERSON],
            ['name' => 'manager', 'label' => 'Manager', 'why' => ColumnPrivacy::PERSON],
        ], $copy['copy']['removed']);
        $json = (string) json_encode($copy);
        foreach (['+351', 'a@b.example', 'Ana Ribeiro', 'Rui'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, $secret . ' never leaves the account');
        }
        // Each value with its own page, else the row's.
        $this->assertSame([['Padaria Ribeiro', 'https://guide.example/ribeiro'], ['https://ribeiro.example', 'https://list.example/page'], ['Porto', 'https://city.example/r']],
            $copy['copy']['rows'][0]);
        $this->assertSame(['guide.example', 'list.example', 'city.example'], $copy['copy']['sites']);
        $this->assertSame('Bakeries in Porto with phone and website', $copy['copy']['request']);
    }

    public function test_an_email_by_type_or_a_phone_by_name_is_removed_too(): void
    {
        $privacy = ColumnPrivacy::default();
        $this->assertSame(ColumnPrivacy::CONTACT, $privacy->why(['name' => 'reach', 'type' => 'email']));
        $this->assertSame(ColumnPrivacy::CONTACT, $privacy->why(['name' => 'office_tel', 'type' => 'string']));
        $this->assertSame(ColumnPrivacy::CONTACT, $privacy->why(['name' => 'mainPhone', 'type' => 'string']));
        $this->assertSame(ColumnPrivacy::CONTACT, $privacy->why(['name' => 'x', 'type' => 'string', 'validator' => 'phone:PT']));
        $this->assertSame(ColumnPrivacy::PERSON, $privacy->why(['name' => 'x', 'type' => 'role']));
        $this->assertSame(ColumnPrivacy::PERSON, $privacy->why(['name' => 'x', 'type' => 'string', 'person' => true]));
        $this->assertSame('', $privacy->why(['name' => 'ticket_price', 'type' => 'price']));
        $this->assertSame('', $privacy->why(['name' => 'telescope_size', 'type' => 'string']), 'a whole word, not a part of one');
    }

    public function test_a_row_kind_that_is_a_kind_of_person_is_refused_in_the_singular_or_the_plural(): void
    {
        $privacy = ColumnPrivacy::default();
        foreach (['dentist', 'dentists', 'real estate agents', 'LinkedIn profile', 'personal finance YouTuber', 'lead', 'attorneys'] as $kind) {
            $ds = $this->search([['name' => 'name', 'type' => 'string', 'role' => 'identity']], ['entity_type' => $kind]);
            $this->assertTrue($privacy->rowIsPerson($this->svc->getDataset($ds)), $kind);
        }
        // An older search says its row kind only in its identity column's name, or in the request's reading.
        $byName = $this->search([['name' => 'dentist_name', 'type' => 'string', 'role' => 'identity'], ['name' => 'website', 'type' => 'url']], []);
        $this->assertTrue($privacy->rowIsPerson($this->svc->getDataset($byName)), 'dentist_name');
        $byReading = $this->search([['name' => 'name', 'type' => 'string', 'role' => 'identity']], ['understanding' => ['kind' => 'orthodontists']]);
        $this->assertTrue($privacy->rowIsPerson($this->svc->getDataset($byReading)), 'the reading\'s kind');
        $plain = $this->search([['name' => 'name', 'type' => 'string', 'role' => 'identity']], []);
        $this->assertTrue($privacy->rowIsPerson($this->svc->getDataset($plain), 'lawyer'), 'the plan\'s kind');
        $this->assertFalse($privacy->rowIsPerson($this->svc->getDataset($plain), 'law firm'));
        $this->assertFalse($privacy->rowIsPerson($this->svc->getDataset($this->search([['name' => 'conference_name', 'type' => 'string', 'role' => 'identity']], [])), 'conference_name'));
        foreach (['dental clinic', 'tech conference', 'climate tech startup', 'smartphone offer', 'YouTube channel', 'plumbing business'] as $kind) {
            $ds = $this->search([['name' => 'name', 'type' => 'string', 'role' => 'identity']], ['entity_type' => $kind]);
            $this->assertFalse($privacy->rowIsPerson($this->svc->getDataset($ds)), $kind);
        }
    }

    public function test_a_search_whose_row_is_a_person_is_refused(): void
    {
        $byKind = $this->search([['name' => 'name', 'type' => 'string', 'role' => 'identity']], ['entity_type' => 'company founder']);
        $this->row($byKind, 'p1', ['name' => 'Someone']);
        $this->assertSame(FrozenCopy::PERSON, FrozenCopy::of($this->svc, $byKind, 500, 1_800_000_000)['refusal']);
        $this->assertNull(FrozenCopy::of($this->svc, $byKind, 500, 1_800_000_000)['copy']);

        $byIdentity = $this->search([['name' => 'contact_person', 'type' => 'string', 'role' => 'identity'], ['name' => 'city', 'type' => 'string']], ['entity_type' => 'listing']);
        $this->row($byIdentity, 'p2', ['contact_person' => 'Someone', 'city' => 'Porto']);
        $this->assertSame(FrozenCopy::PERSON, FrozenCopy::of($this->svc, $byIdentity, 500, 1_800_000_000)['refusal']);
        $this->assertNotSame('', FrozenCopy::refusalText(FrozenCopy::PERSON));
    }

    public function test_cut_rows_rows_to_check_hidden_columns_marks_and_notes_stay_out_and_the_order_is_the_table_s(): void
    {
        $ds = $this->search([['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'city', 'type' => 'string'], ['name' => 'note_col', 'type' => 'string']]);
        $this->svc->updateDataset($ds, ['output' => ['hidden_columns' => ['note_col']]]);
        $this->row($ds, 'b2', ['name' => 'Second', 'city' => 'Porto', 'note_col' => 'hidden'], cycle: 2);
        $this->row($ds, 'a1', ['name' => 'First', 'city' => 'Porto', 'note_col' => 'hidden'], state: 'kept');
        $this->row($ds, 'c3', ['name' => 'Cut one', 'city' => 'Porto'], state: 'cut');
        // A row a check left unconfirmed waits for the person's check (RowChecks): not a result, not shared.
        putenv(\App\Lib\Harvester\Parked::ENV . '=' . \App\Lib\Harvester\Judge\KindCheck::QUALIFIER_SWITCH);
        $this->row($ds, 'd4', ['name' => 'To check', 'city' => 'Porto'], ['name' => 'https://x.example/'], flags: [\App\Lib\Harvester\Judge\KindCheck::UNCONFIRMED]);
        try {
            $copy = FrozenCopy::of($this->svc, $ds, 500, 1_800_000_000)['copy'];
        } finally {
            putenv(\App\Lib\Harvester\Parked::ENV);
        }
        $this->assertSame(['First', 'Second'], array_map(static fn(array $r): string => $r[0][0], $copy['rows']));
        $this->assertSame(['name', 'city'], array_column($copy['columns'], 'name'));
        $json = (string) json_encode($copy);
        foreach (['Cut one', 'To check', 'not a bakery', 'hidden', 'kept', 'ws_a'] as $absent) {
            $this->assertStringNotContainsString($absent, $json, $absent);
        }
    }

    public function test_the_copy_holds_at_most_the_cap_in_table_order_and_counts_what_it_left_out(): void
    {
        $ds = $this->search([['name' => 'name', 'type' => 'string', 'role' => 'identity']]);
        for ($i = 1; $i <= 7; $i++) { $this->row($ds, sprintf('r%02d', $i), ['name' => 'Row ' . $i]); }
        $copy = FrozenCopy::of($this->svc, $ds, 5, 1_800_000_000)['copy'];
        $this->assertCount(5, $copy['rows']);
        $this->assertSame(7, $copy['total']);
        $this->assertSame('Row 5', $copy['rows'][4][0][0]);
    }

    public function test_collected_on_is_the_newest_run_s_end_and_a_search_with_no_row_is_not_shared(): void
    {
        $ds = $this->search([['name' => 'name', 'type' => 'string', 'role' => 'identity']]);
        $this->assertSame(FrozenCopy::EMPTY, FrozenCopy::of($this->svc, $ds, 500, 1_800_000_000)['refusal']);
        $this->row($ds, 'a1', ['name' => 'One']);
        $this->finishedRun($ds, '2026-11-20T12:00:00+00:00', 1);
        $this->finishedRun($ds, '2026-11-21T08:30:00+00:00', 2);
        $copy = FrozenCopy::of($this->svc, $ds, 500, 1_800_000_000)['copy'];
        $this->assertSame('2026-11-21T08:30:00Z', $copy['collected']);
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', 1_800_000_000), $copy['made']);
    }

    public function test_values_are_kept_as_plain_text_and_only_web_links_are_sources(): void
    {
        $ds = $this->search([['name' => 'name', 'type' => 'string', 'role' => 'identity']]);
        $this->row($ds, 'a1', ['name' => '<script>alert(1)</script>'], ['name' => 'javascript:alert(1)']);
        $copy = FrozenCopy::of($this->svc, $ds, 500, 1_800_000_000)['copy'];
        $this->assertSame(['<script>alert(1)</script>', 'https://list.example/page'], $copy['rows'][0][0], 'stored as text, escaped where shown; a non-web source is never a link');
    }
}
