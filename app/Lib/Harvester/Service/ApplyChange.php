<?php
namespace App\Lib\Harvester\Service;

/**
 * "Apply this change": what a change saved while a pass runs can do, said only where the engine
 * does it. Every change can apply From the next pass (the default: the pass running now goes on as
 * it started). Stop and start over with it (RunService::stopAndStartOver) is offered only where
 * starting over can change what is found: the plan's keywords and seed URLs, reading, providers,
 * the columns, a column's check, a new column. A limit, a removed column, a duplicate rule and a
 * steering note are applied in full by the next pass anyway (a limit from the next decision, a
 * duplicate rule merging the rows found so far at the next pass's start), so starting over for
 * them would only delete what was found (a time limit raised mid-run once cost a search all its
 * rows that way). Also apply to the rows found so far is offered only where it is true:
 *   add     a new column: its fill for the rows found so far (SearchLoop::fillAfterThisPass);
 *   steer   a steering note: its rules checked on the rows found so far (ReviewWorkflow::applySteeringToRows).
 * The others have no such step: a limit is a cap, not a value filter (a lower row limit holds the
 * rows past it as leads when the pass ends, as it always does); keywords, seed URLs, reading and
 * providers are about pages not read yet; a column's check, Unique or Required apply as rows are
 * read (a duplicate rule merges the rows found so far at the next pass's start); a removed column
 * leaves the table at once anyway.
 *
 * A kind left with From the next pass alone does not ask (asks): it saves as that choice does. So
 * do the changes the pass never reads (the name, the schedule, delivery, a column hidden or shown),
 * as they always did.
 */
final class ApplyChange
{
    public const NEXT = 'next';
    public const EXISTING = 'existing';
    public const RESTART = 'restart';

    /**
     * The field Start over's second question adds to apply=restart once its OK is pressed (sj.js). A restart without it
     * comes from a page whose script predates that question (a tab opened before the deploy): it would wipe in one click,
     * so it is no restart, and nothing is saved (unconfirmedRestart).
     */
    public const CONFIRMED = 'apply_confirmed';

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

    /** The kinds whose change starting over can make find something else: only they offer Stop and start over. */
    private const RESTART_KINDS = ['plan', 'reading', 'providers', 'columns', 'column', 'add'];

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

    /** Whether Stop and start over with it is offered for $kind. */
    public static function offersRestart(string $kind): bool
    {
        return in_array($kind, self::RESTART_KINDS, true);
    }

    /** Whether a change of $kind saved while a pass runs asks at all: only when it has more than From the next pass. */
    public static function asks(string $kind): bool
    {
        return self::offersExisting($kind) || self::offersRestart($kind);
    }

    /** What From the next pass means for $kind, in the dialog's words; also said when the change saves without asking. */
    public static function nextLine(string $kind): string
    {
        return self::NEXT_LINE[$kind] ?? self::NEXT_LINE['columns'];
    }

    /**
     * The dialog's options for $kind, in order, the first the default. $restartConfirm is the second question Stop and start
     * over asks once Apply is pressed (Start over's confirm, with the row count: SearchCopy::startOverConfirm).
     *
     * @return list<array{value: string, label: string, line: string, danger: bool, confirm: string}>
     */
    public static function options(string $kind, string $restartWarning, string $restartConfirm = ''): array
    {
        $out = [['value' => self::NEXT, 'label' => 'From the next run', 'line' => self::nextLine($kind), 'danger' => false, 'confirm' => '']];
        if (isset(self::EXISTING_OPTION[$kind])) {
            [$label, $line] = self::EXISTING_OPTION[$kind];
            $out[] = ['value' => self::EXISTING, 'label' => $label, 'line' => $line, 'danger' => false, 'confirm' => ''];
        }
        if (self::offersRestart($kind)) {
            $out[] = ['value' => self::RESTART, 'label' => 'Stop and start over with it', 'line' => $restartWarning, 'danger' => true, 'confirm' => $restartConfirm];
        }
        return $out;
    }

    /** The choice posted with a change ('' when none, or not one of the three). */
    public static function posted(array $post): string
    {
        $v = is_scalar($post['apply'] ?? null) ? (string) $post['apply'] : '';
        return in_array($v, [self::NEXT, self::EXISTING, self::RESTART], true) ? $v : '';
    }

    /**
     * The choice posted with a change of $kind, when $kind offers it ('' otherwise). A restart counts only when its second
     * question was answered (CONFIRMED) and $kind offers one: a restart posted for a kind that never offers it (a page open
     * from before, a hand-made post) is no restart, and nothing is wiped for it.
     */
    public static function chosen(array $post, string $kind): string
    {
        $v = self::posted($post);
        return match ($v) {
            self::RESTART => self::offersRestart($kind) && self::confirmed($post) ? $v : '',
            self::EXISTING => self::offersExisting($kind) ? $v : '',
            default => $v,
        };
    }

    /** Whether Start over's second question was answered with OK for this post (CONFIRMED=1). */
    public static function confirmed(array $post): bool
    {
        return is_scalar($post[self::CONFIRMED] ?? null) && (string) $post[self::CONFIRMED] === '1';
    }

    /** A restart posted without its second question's OK: a page whose script predates it. Nothing of it is saved. */
    public static function unconfirmedRestart(array $post): bool
    {
        return self::posted($post) === self::RESTART && !self::confirmed($post);
    }
}
