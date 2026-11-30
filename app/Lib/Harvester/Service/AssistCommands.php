<?php
namespace App\Lib\Harvester\Service;

/**
 * The command center's commands (spec 3.3, 6.4): each a slash form, valid only where the search's state allows it, and
 * each mapped to what its button already does (the same form, the same view over the table). No AI, free. A
 * command typed where it is not valid gets why, in plain words. Generic: no command is about one kind of search.
 */
final class AssistCommands
{
    /**
     * Every command, in the chips' order: its chip label, its slash form, and what it does on the page (`form`: the same
     * POST as the header's button; `tab`: opens that Details tab; `panel`: a Details panel action; `fill`: puts its slash
     * form in the composer for the rest to be typed; `notes`: shows the notes). Exporting is the table's (its Export
     * button), never the command center's (operator, 2026-11-23).
     */
    public const ALL = [
        'pause'      => ['label' => 'Pause', 'slash' => '/pause', 'does' => 'form'],
        'resume'     => ['label' => 'Resume', 'slash' => '/resume', 'does' => 'form'],
        'stop'       => ['label' => 'Stop', 'slash' => '/stop', 'does' => 'form'],
        'cancel'     => ['label' => 'Cancel', 'slash' => '/cancel', 'does' => 'form'],
        'more'       => ['label' => 'Find more', 'slash' => '/more', 'does' => 'form'],
        'restart'    => ['label' => 'Start over', 'slash' => '/restart', 'does' => 'form'],
        'duplicates' => ['label' => 'Review duplicates', 'slash' => '/duplicates', 'does' => 'panel'],
        'add'        => ['label' => 'Add a column', 'slash' => '/add', 'does' => 'fill'],
        'columns'    => ['label' => 'Columns', 'slash' => '/columns', 'does' => 'tab'],
        'sources'    => ['label' => 'Sources', 'slash' => '/sources', 'does' => 'tab'],
        'runs'       => ['label' => 'Runs', 'slash' => '/runs', 'does' => 'tab'],
        'setup'      => ['label' => 'Advanced setup', 'slash' => '/setup', 'does' => 'tab'],
        'activity'   => ['label' => 'Activity', 'slash' => '/activity', 'does' => 'tab'],
        'plan'       => ['label' => 'The plan', 'slash' => '/plan', 'does' => 'tab'],
        'notes'      => ['label' => 'Your notes', 'slash' => '/notes', 'does' => 'notes'],
        'help'       => ['label' => 'Help', 'slash' => '/help', 'does' => 'help'],
    ];

    /** What each command is for, in the command list and in /help. */
    public const WHAT = [
        'pause' => 'Pause the run', 'resume' => 'Go on with the run', 'stop' => 'Stop the search', 'cancel' => 'Cancel the search before it runs',
        'more' => 'Run the search again for more rows', 'sources' => 'See the sources', 'runs' => 'See the runs', 'setup' => 'Change the setup',
        'activity' => 'See what happened',
        'restart' => 'Delete the rows and run the search from the start', 'duplicates' => 'Look at the rows that may be the same',
        'add' => 'Add a column, e.g. /add Phone', 'columns' => 'Change the columns',
        'plan' => 'See the plan', 'notes' => 'See your notes for the next run', 'help' => 'List these commands',
    ];

    /**
     * The commands valid for the state $wb (Workbook::state()), in order, keyed by name. Help is valid always but is never a
     * chip (it lives in the command list).
     *
     * @return array<string, array{label: string, slash: string, does: string}>
     */
    public static function valid(array $wb): array
    {
        $out = [];
        foreach (self::ALL as $name => $c) {
            if (self::why($name, $wb) === null) { $out[$name] = $c; }
        }
        return $out;
    }

    /** Why $name is not valid now, in plain words, or null when it is (an unknown name: what to type instead). */
    public static function why(string $name, array $wb): ?string
    {
        $status = (string) ($wb['status'] ?? '');
        $count = (int) ($wb['count'] ?? 0);
        return match ($name) {
            'pause'      => $status === 'running' ? null : "This search isn't running, so there is nothing to pause.",
            'resume'     => $status === 'paused' ? null : "This search isn't paused, so there is nothing to resume.",
            'stop'       => in_array($status, ['planning', 'running', 'paused'], true) ? null : "This search isn't running, so there is nothing to stop.",
            'cancel'     => $status === 'planning' || ($status === 'waiting' && ((int) ($wb['passes'] ?? 0) === 0 || !empty($wb['looked']))) ? null : 'Cancel is there before the first run. Use /stop to stop a search.',
            'more'       => in_array($status, ['done', 'stopped'], true) ? null
                : ($status === 'waiting' ? 'This search waits for your OK first.' : 'Find more starts once this search has finished.'),
            'restart'    => ($wb['startOver'] ?? null) !== null ? null : 'Start over is there once nothing runs and nothing is being planned.',
            'duplicates' => $count >= 2 ? null : 'Reviewing duplicates needs at least 2 rows.',
            'notes'      => ($wb['notes'] ?? []) !== [] ? null : 'There are no notes yet. Write what to change below.',
            'add', 'columns', 'plan', 'help', 'sources', 'runs', 'setup', 'activity' => null,
            default      => 'There is no command ' . self::slashOf($name) . '. Type /help to see them.',
        };
    }

    /** The command a typed slash text names ("/Pause now" => pause, "/add Phone" => add) and what follows it. @return array{0: string, 1: string} */
    public static function parse(string $text): array
    {
        $t = ltrim($text);
        if (!str_starts_with($t, '/')) { return ['', '']; }
        $word = mb_strtolower((string) preg_replace('/\s.*$/su', '', mb_substr($t, 1)));
        $rest = trim((string) preg_replace('/^\S*\s*/u', '', mb_substr($t, 1)));
        foreach (self::ALL as $name => $c) {
            if ($word === mb_substr($c['slash'], 1)) { return [$name, $rest]; }
        }
        return [$word, $rest];
    }

    /** /help's list: every command valid now with what it does, then the others with why not. @return list<array{slash: string, what: string, why: ?string}> */
    public static function help(array $wb): array
    {
        $out = [];
        foreach (self::ALL as $name => $c) {
            $out[] = ['slash' => $c['slash'], 'what' => self::WHAT[$name], 'why' => self::why($name, $wb)];
        }
        return $out;
    }

    private static function slashOf(string $word): string
    {
        return '/' . mb_substr((string) preg_replace('/[^\p{L}\p{N}_-]/u', '', $word), 0, 30);
    }
}
