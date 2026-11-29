<?php

namespace App\Controllers;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Service\{RunService, RunServiceProvider, Workbook};
use Taphra\Exceptions\NotFoundException;

/**
 * The person's marks on the workbook's rows and cells (spec item 22), and the Undo of the latest one:
 *
 *   POST /datasets/{id}/rows/mark    ids[] and mark=cut|restore (the workbook's), or keep|clear, with an optional reason (markRows)
 *   POST /datasets/{id}/cells/mark   row, column and a cell reason or clear (markCell)
 *   POST /datasets/{id}/rows/undo    undo={the latest mark's id} (undo: MarkUndo)
 *   GET  /datasets/{id}/cells/history, POST /datasets/{id}/cells/restore: a value's versions a refresh kept, and putting an
 *        earlier one back (refresh_core: cellHistory, restoreCell)
 *
 * Every mark is recorded as the one that can be taken back (MarkUndo, stats.mark_undo), which the line under the toolbar
 * says ("2 rows cut · Undo"). HTMX gets the state's regions (the counts, that line) with each row marked or put back out of
 * band, replaced in place: every row is on the page, and the row views show or hide it. Without HTMX the page comes back.
 */
final class MarksController extends AppController
{
    use DatasetViews, MarkUser;

    /**
     * POST /datasets/{id}/rows/mark: ids[] and mark=cut|restore|keep|clear, with an optional reason: code
     * (MarkReason) or codes[rowId], and reason or reasons[rowId] (the user's words). The workbook sends cut and restore
     * (a cut row put back and locked, ReviewWorkflow::markRowsWithBefore); keep and clear stay for scripts and older
     * pages. The mark is saved at once, with no LLM call, and labelled in the workspace's label store; the next pass
     * boundary interprets the current marks as steering (RunService::startRun). Ids of other datasets are ignored.
     */
    public function markRows(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $mark  = (string) ($_POST['mark'] ?? '');
        // Row ids are hex; anything else (globs, paths) never reaches the repository.
        $ids = array_values(array_filter(array_map('strval', array_filter((array) ($_POST['ids'] ?? []), 'is_scalar')),
            static fn(string $r): bool => (bool) preg_match(DatasetController::ID_PATTERN, $r)));

        $marked = [];
        if (in_array($mark, ['keep', 'cut', 'clear', 'restore'], true) && $ids !== []) {
            // One shared reason (bulk) covers every row; a per-row reasons[rowId] wins over it. Codes alike.
            $perRow = static function (string $one, string $many) use ($ids): array {
                $shared = is_scalar($_POST[$one] ?? null) ? (string) $_POST[$one] : '';
                $out = $shared === '' ? [] : array_fill_keys($ids, $shared);
                foreach ((array) ($_POST[$many] ?? []) as $rowId => $v) {
                    if (is_scalar($v) && in_array((string) $rowId, $ids, true)) { $out[(string) $rowId] = (string) $v; }
                }
                return $out;
            };
            [$marked, $before] = $svc->markRowsWithBefore($id, $ids, $mark, $perRow('reason', 'reasons'), $perRow('code', 'codes'), $this->markUser());
            if ($marked !== []) {
                $svc->markUndo()->record($id, $mark, $before, array_combine(array_map(static fn(DatasetRow $r): string => $r->id, $marked),
                    array_map(static fn(DatasetRow $r): string => $r->reviewState, $marked)));
            }
        }

        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id));
        }
        return $this->markedRows($svc, $id, $marked);
    }

    /**
     * POST /datasets/{id}/cells/mark: row, column and code (a cell reason: wrong_value,
     * wrong_column, other_entity; or clear), with optional text, and for a wrong column an
     * optional move_to (an empty column of a compatible type). A marked value leaves the row
     * (kept in its history, put back by clearing the mark). Labelled like a row mark.
     *
     * HTMX: the `_state` partial plus the row out of band, or an error line when nothing could be
     * marked. Otherwise: 302 back.
     */
    public function markCell(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $rowId = is_scalar($_POST['row'] ?? null) ? (string) $_POST['row'] : '';
        $column = is_scalar($_POST['column'] ?? null) ? (string) $_POST['column'] : '';
        $code = is_scalar($_POST['code'] ?? null) ? (string) $_POST['code'] : '';
        $text = is_scalar($_POST['text'] ?? null) ? mb_substr((string) $_POST['text'], 0, 300) : '';
        $moveTo = is_scalar($_POST['move_to'] ?? null) ? (string) $_POST['move_to'] : '';
        [$row, $before] = preg_match(DatasetController::ID_PATTERN, $rowId)
            ? $svc->markCellWithBefore($id, $rowId, $column, $code, $text, $this->markUser(), $moveTo !== '' ? $moveTo : null) : [null, null];
        if ($row !== null) { $svc->markUndo()->recordCell($id, $code, $rowId, $column, $before); }

        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id));
        }
        if ($row === null) {
            http_response_code(422);
            return '<span class="msg err bare" role="alert">Couldn\'t mark that cell. Reload and try again.</span>';
        }
        return $this->markedRows($svc, $id, [$row]);
    }

    /**
     * POST /datasets/{id}/rows/undo: undo = the latest mark's id. Each row it changed that still has the mark goes back as
     * it was (MarkUndo); the line under the toolbar then says how it went. HTMX: the state's regions and those rows out of
     * band. Otherwise: 302 back.
     */
    public function undo(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $undoId = is_scalar($_POST['undo'] ?? null) ? (string) $_POST['undo'] : '';
        $undo = $svc->markUndo();
        $rec = $undo->latest($svc->getDataset($id));
        if (preg_match('/^mu_[0-9a-f]{12}$/', $undoId)) { $undo->undo($id, $undoId, $this->markUser()); }

        if (!$this->isHtmx()) {
            return $this->redirectTo('/datasets/' . rawurlencode($id));
        }
        // The rows it may have put back, read again: each replaced in place.
        $ids = is_array($rec) && ($rec['id'] ?? null) === $undoId
            ? (is_array($rec['cell'] ?? null) ? [(string) $rec['cell']['row']] : array_column((array) $rec['rows'], 'id')) : [];
        $rows = $ids === [] ? [] : array_values(array_filter($svc->rows($id), static fn(DatasetRow $r): bool => in_array($r->id, $ids, true)));
        return $this->markedRows($svc, $id, $rows);
    }

    /**
     * GET /datasets/{id}/cells/history?row=&column=: the versions of one value a refresh changed (the parked refresh_core:
     * Refresh\ValueHistory), newest first, for the cell bar's History (_cell_history): each with where and when it was read,
     * an earlier one with Restore. Not found while the switch is off.
     */
    public function cellHistory(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $refresh = \App\Lib\Harvester\Refresh\RefreshSessions::on() ? $svc->refresh() : null;
        if ($refresh === null) { throw new NotFoundException('Not found'); }
        if (!$this->isHtmx()) { return $this->redirectTo('/datasets/' . rawurlencode($id)); }
        $rowId = is_scalar($_GET['row'] ?? null) ? (string) $_GET['row'] : '';
        $column = is_scalar($_GET['column'] ?? null) ? (string) $_GET['column'] : '';
        $columns = Workbook::columns($svc->getDataset($id));
        $versions = preg_match(DatasetController::ID_PATTERN, $rowId) && in_array($column, $columns, true) ? $refresh->cellHistory($id, $rowId, $column) : [];
        http_response_code(200);
        return self::view('_cell_history', ['versions' => $versions]);
    }

    /**
     * POST /datasets/{id}/cells/restore: row, column and version (its place in the value's history, oldest first): that
     * version becomes the value again, kept as a version of its own (RefreshSessions::restore, reversible). HTMX: the state's
     * regions and the row out of band, as a mark answers; an error line when nothing was restored. Otherwise: 302 back.
     */
    public function restoreCell(string $id): string
    {
        $svc = RunServiceProvider::resolve();
        $this->requireDataset($svc, $id);
        $refresh = \App\Lib\Harvester\Refresh\RefreshSessions::on() ? $svc->refresh() : null;
        if ($refresh === null) { throw new NotFoundException('Not found'); }
        $rowId = is_scalar($_POST['row'] ?? null) ? (string) $_POST['row'] : '';
        $column = is_scalar($_POST['column'] ?? null) ? (string) $_POST['column'] : '';
        $version = is_numeric($_POST['version'] ?? null) ? (int) $_POST['version'] : -1;
        $row = preg_match(DatasetController::ID_PATTERN, $rowId) && in_array($column, Workbook::columns($svc->getDataset($id)), true) && $version >= 0
            ? $refresh->restore($id, $rowId, $column, $version, $this->markUser()) : null;
        if (!$this->isHtmx()) { return $this->redirectTo('/datasets/' . rawurlencode($id)); }
        if ($row === null) {
            http_response_code(422);
            return '<span class="msg err bare" role="alert">Couldn\'t restore that value. Reload and try again.</span>';
        }
        return $this->markedRows($svc, $id, [$row]);
    }

    /**
     * The HTMX answer to a mark: the `_state` partial (counts) plus each marked <tr> out of band, replaced in place (and its row
     * on the plan card's first look, when the card shows it).
     *
     * @param list<DatasetRow> $marked
     */
    private function markedRows(RunService $svc, string $id, array $marked): string
    {
        http_response_code(200);
        $dsNow   = $svc->getDataset($id);
        $columns = Workbook::columns($dsNow);
        $hidden  = Workbook::hidden($dsNow);
        $showSources = !Workbook::sourcesHidden($dsNow);
        $html = self::view('_state', ['wb' => (new Workbook($svc))->snapshot($id)['state'], 'region' => 'all']);
        // Each row goes in a <template>: after the leading <div> regions the HTML parser drops
        // a bare <tr>, so htmx would never see it. htmx 2 unwraps templates for oob swaps.
        foreach ($marked as $r) {
            $html .= '<template>' . self::view('_grid_row', ['row' => Workbook::gridRow($r, $columns, $hidden, $showSources), 'datasetId' => $id, 'oob' => true]) . '</template>';
        }
        // A row of the first look the plan card shows (FirstLook) is put back there too, as it is now.
        $look = \App\Lib\Harvester\Service\FirstLook::shownRunOf($dsNow);
        if ($look !== null) {
            $labels = array_map([Workbook::class, 'label'], array_values(array_diff($columns, $hidden)));
            foreach ($marked as $r) {
                if (\App\Lib\Harvester\Service\FirstLook::runOf($r) !== $look) { continue; }
                $html .= '<template>' . self::view('_look_row', ['row' => Workbook::gridRow($r, $columns, $hidden, false), 'labels' => $labels, 'datasetId' => $id, 'oob' => true]) . '</template>';
            }
        }
        return $html;
    }

    /** 404 unless $id is well-formed and names an existing dataset. */
    private function requireDataset(RunService $svc, string $id): void
    {
        if (!preg_match(DatasetController::ID_PATTERN, $id)) {
            throw new NotFoundException('Dataset not found');
        }
        try {
            $svc->getDataset($id);
        } catch (\RuntimeException) {
            throw new NotFoundException('Dataset not found');
        }
    }
}
