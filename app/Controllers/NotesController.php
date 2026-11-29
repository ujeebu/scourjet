<?php

namespace App\Controllers;

use App\Lib\Harvester\Service\{NoteDeletion, RunServiceProvider, Workbook};
use Taphra\Exceptions\NotFoundException;

/**
 * The person's notes in the command center's feed (spec item 17, its third part).
 *
 *   POST /datasets/{id}/notes/{noteId}/delete   "Delete note" (NoteDeletion), asked first on the page
 *
 * HTMX gets the line of what the deletion did, for the feed (_cc_reply), with the state's regions that name the notes out of
 * band (the notes, the count on Steer, the commands' "uses your N new notes", the plan-ready line) and the ✎ of a row the note
 * was about (RowNotes); the page then draws the feed again (cc-note-delete.js). Without HTMX the page comes back. A malformed
 * id, or an unknown search, is not found.
 */
final class NotesController extends AppController
{
    use DatasetViews, InFlightGuard;

    /** Dataset and note ids are short hex or slug strings; anything else is a 404. */
    private const ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    /** The state's regions that name the notes, put back with the answer. */
    private const REGIONS = ['notes', 'steern', 'chips', 'ready'];

    public function delete(string $id, string $noteId): string
    {
        $svc = RunServiceProvider::resolve();
        if (!preg_match(self::ID_PATTERN, $id) || !preg_match(self::ID_PATTERN, $noteId)) { throw new NotFoundException('Note not found'); }
        try { $svc->getDataset($id); } catch (\RuntimeException) { throw new NotFoundException('Dataset not found'); }
        return $this->oneChange($svc, $id, fn(): string => $this->deleteNow($svc, $id, $noteId));   // one change at a time (InFlightGuard)
    }

    /** delete, once it may go on. */
    private function deleteNow(\App\Lib\Harvester\Service\RunService $svc, string $id, string $noteId): string
    {
        $reply = (new NoteDeletion($svc))->delete($id, $noteId, $rows);
        if (!$this->isHtmx()) { return $this->redirectTo('/datasets/' . rawurlencode($id)); }
        http_response_code(200);
        $wb = (new Workbook($svc))->snapshot($id)['state'];
        $out = self::view('_cc_reply', ['words' => '', 'reply' => $reply, 'card' => null, 'datasetId' => $id, 'wb' => $wb, 'live' => false]);
        foreach (self::REGIONS as $region) { $out .= self::view('_state', ['wb' => $wb, 'region' => $region, 'forceOob' => true]); }
        return $out . self::rowNotesOob($rows ?? [], \App\Lib\Harvester\Service\FirstLook::shownRunOf($svc->getDataset($id)));
    }
}
