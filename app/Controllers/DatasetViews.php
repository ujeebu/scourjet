<?php

namespace App\Controllers;

/**
 * The dataset views (app/Views/dataset) for a class that renders them outside a dataset page's own controller: a view with
 * its variables as given (each view escapes what it prints), in a scope of its own, as a string.
 */
trait DatasetViews
{
    /** @param array<string, mixed> $vars */
    private static function view(string $name, array $vars): string
    {
        ob_start();
        try {
            (static function (string $__file, array $__vars): void {
                extract($__vars, EXTR_SKIP);
                include $__file;
            })(APP_VIEW_PATH . SEP . 'dataset' . SEP . $name . '.tpl.php', $vars);
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    /**
     * The ✎ of each of $rows out of band (_row_note), as its note is now (RowNotes): an answer that changed a row's note puts the
     * button back without the row, so a note box open on it stays. A row of the first look the plan card shows ($look: its pass,
     * FirstLook::shownRunOf) has its ✎ there put back too. @param iterable<\App\Lib\Harvester\Domain\DatasetRow> $rows
     */
    private static function rowNotesOob(iterable $rows, ?string $look = null): string
    {
        $out = '';
        $h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        foreach ($rows as $r) {
            $note = (string) (\App\Lib\Harvester\Service\RowNotes::of($r)['text'] ?? '');
            $out .= self::view('_row_note', ['h' => $h, 'rowId' => $r->id, 'note' => $note, 'oob' => true]);
            if ($look !== null && \App\Lib\Harvester\Service\FirstLook::runOf($r) === $look) {
                $out .= self::view('_row_note', ['h' => $h, 'rowId' => $r->id, 'note' => $note, 'oob' => true, 'idPrefix' => 'pcsn-']);
            }
        }
        return $out;
    }
}
