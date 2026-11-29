<?php
namespace App\Lib\Harvester\Service;

/**
 * A note deleted from the command center's feed (spec item 17, its third part), so a note saved by mistake (a question,
 * before questions got their own reply) can go. "Delete note" on every note in the feed asks first; the note leaves the
 * search's notes (RunService::deleteNote), and the profile before it comes back with it when it was the newest note and
 * nothing rewrote the profile since (exact). Else its words leave the row check and the rules it added stay. What it did is
 * said as a command line (AssistReply::command, REPLY) and kept on the search's log (RunService::noteDeleted), so the feed keeps
 * the note's words marked "Deleted" with that line after them. A row the note was about (its ✎: RowNotes) loses it too. All the
 * words a person sees of it are here.
 */
final class NoteDeletion
{
    /** The reply's name (AssistReply::command): its line in the feed is marked with it (data-cc-reply). */
    public const REPLY = 'note_deleted';

    public const BUTTON = 'Delete note';
    public const CONFIRM_TITLE = 'Delete this note?';
    public const CONFIRM = "Runs from now on won't use it. Its words stay here, marked deleted.";
    public const CONFIRM_OK = 'Delete';
    public const CONFIRM_CANCEL = 'Keep it';
    /** The chip of a note deleted. */
    public const CHIP = 'Deleted';

    public const EXACT = "Note deleted. Runs from now on don't use it.";
    public const RULES_STAY = 'Note deleted. Its words leave the row check. A rule it added to the search stays: Start over clears them all.';
    public const GONE = 'That note was deleted already.';

    /** How much of the note the button's name quotes. */
    private const LABEL_CHARS = 60;

    /** @var \Closure(string): array<string, mixed> the search's state (Workbook::state) */
    private readonly \Closure $state;

    /** @param ?\Closure(string): array<string, mixed> $state the search's state by its id (default: Workbook's) */
    public function __construct(private readonly RunService $svc, ?\Closure $state = null)
    {
        $this->state = $state ?? fn(string $id): array => (new Workbook($this->svc))->snapshot($id)['state'];
    }

    /**
     * Deletes note $noteId of search $id, and takes it off the row it was about. @param ?list<\App\Lib\Harvester\Domain\DatasetRow> $rows
     * set to the rows that lost it, as they are now @return array<string, mixed> what it did, as a reply (AssistReply::command)
     */
    public function delete(string $id, string $noteId, ?array &$rows = null): array
    {
        $out = $this->svc->deleteNote($id, $noteId);
        $rows = (new RowNotes($this->svc))->forget($id, $noteId);
        if ($out === null) { return AssistReply::command(self::REPLY, self::GONE); }
        $reply = AssistReply::command(self::REPLY, $out['exact'] ? $this->exact($id, $out['note']) : self::RULES_STAY);
        $this->svc->noteDeleted($id, $out['note'], $reply);
        return $reply;
    }

    /** The button's name for a screen reader: its visible words first (WCAG 2.5.3, the label in the name), then the note's first words. */
    public static function label(string $text): string
    {
        return self::BUTTON . ': ' . rtrim(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, self::LABEL_CHARS));
    }

    /** The exact deletion's words: the run that used the note goes on as it started, while it does. @param array<string, mixed> $note */
    private function exact(string $id, array $note): string
    {
        $run = $note['run'] ?? null;
        if ($run === null) { return self::EXACT; }
        $wb = ($this->state)($id);
        return ($wb['status'] ?? '') === 'running' && (int) ($wb['run'] ?? 0) === (int) $run
            ? 'Note deleted. Run ' . (int) $run . " goes on as it is, and later runs don't use it." : self::EXACT;
    }
}
