<?php
namespace App\Lib\Harvester\Service;

/**
 * "Apply this change": what a change saved while a pass runs can do, said only where the engine
 * does it. Every change offers From the next pass (the default: the pass running now goes on as
 * it started) and Stop and start over with it (RunService::stopAndStartOver). Also apply to the
 * rows found so far is offered only where it is true:
 *   add     a new column: its fill for the rows found so far (SearchLoop::fillAfterThisPass);
 *   steer   a steering note: its rules checked on the rows found so far (ReviewWorkflow::applySteeringToRows).
 * The others have no such step: a limit is a cap, not a value filter (a lower row limit holds the
 * rows past it as leads when the pass ends, as it always does); keywords, seed URLs, reading and
 * providers are about pages not read yet; a column's check, Unique or Required apply as rows are
 * read (a duplicate rule merges the rows found so far at the next pass's start); a removed column
 * leaves the table at once anyway.
 *
 * Changes the pass never reads (the name, the schedule, delivery, a column hidden or shown) are
 * saved as they always were, with no question.
 */
final class ApplyChange
{
    public const NEXT = 'next';
    public const EXISTING = 'existing';
    public const RESTART = 'restart';

    /** kind => what From the next pass means for it. */
    private const NEXT_LINE = [
        'limits'    => 'The current run keeps its limits. The next decision and the runs after it use the new ones.',
        'reading'   => 'The current run reads pages as it started.',
        'providers' => 'The current run keeps its providers.',
        'plan'      => 'The current run keeps its keywords and seed URLs.',
        'columns'   => 'The current run keeps the columns as they were.',
        'column'    => 'The current run keeps the column as it was.',
        'remove'    => 'It leaves the table now. The current run still reads it; the next one does not.',
        'add'       => 'New rows get it. The rows found so far get it if another run starts.',
        'dedup'     => 'The next run merges the rows found so far that match, then searches.',
        'steer'     => 'The current run goes on as it is. Your note waits for the next run.',
    ];

    /** kind => [label, line] of Also apply to the rows found so far, where the engine does it. */
    private const EXISTING_OPTION = [
        'add'   => ['Also fill it for the rows found so far', 'Their own pages are read for it: by the next run, or right after this one if it is the last. If that costs more than your Ask me past limit, you are asked first.'],
        'steer' => ['Also check the rows found so far', 'Rows it rules out by a value, such as a city or a site, are cut with the reason. You can put them back from Cut rows.'],
    ];

    /** The kinds of change that ask. */
    public static function kinds(): array
    {
        return array_keys(self::NEXT_LINE);
    }

    /** Whether Also apply to the rows found so far is offered for $kind. */
    public static function offersExisting(string $kind): bool
    {
        return isset(self::EXISTING_OPTION[$kind]);
    }

    /**
     * The dialog's options for $kind, in order, the first the default.
     *
     * @return list<array{value: string, label: string, line: string, danger: bool}>
     */
    public static function options(string $kind, string $restartWarning): array
    {
        $out = [['value' => self::NEXT, 'label' => 'From the next run', 'line' => self::NEXT_LINE[$kind] ?? self::NEXT_LINE['columns'], 'danger' => false]];
        if (isset(self::EXISTING_OPTION[$kind])) {
            [$label, $line] = self::EXISTING_OPTION[$kind];
            $out[] = ['value' => self::EXISTING, 'label' => $label, 'line' => $line, 'danger' => false];
        }
        $out[] = ['value' => self::RESTART, 'label' => 'Stop and start over with it', 'line' => $restartWarning, 'danger' => true];
        return $out;
    }

    /** The choice posted with a change ('' when none, or not one of the three). */
    public static function posted(array $post): string
    {
        $v = is_scalar($post['apply'] ?? null) ? (string) $post['apply'] : '';
        return in_array($v, [self::NEXT, self::EXISTING, self::RESTART], true) ? $v : '';
    }
}
