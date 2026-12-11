<?php
namespace App\Lib\Harvester\Campaign;

/**
 * What the pass is doing now (2026-12-10: its Activity looked frozen for up to a minute while a page was read, a line being
 * written only once a step was done): a slow step says it started, in plain words, as an event of the type TYPE, before its
 * result line. The pass says: a web search ("Searching for "<query>""), a listing page's read ("Reading page N of <host>",
 * its result "Page N of <host>: 2 new"), the AI reading its entries ("Reading the entries on page N of <host>"), the rows'
 * own pages on a host ("Reading detail pages on <host>", said again only when the host changes), a crawl ("Starting a crawl
 * of <host>", "Reading the crawl of <host>"), a data API ("Asking <API> for page N of its records"), engine v2's
 * reconsideration ("Rethinking where to look next"); its end: the row-kind net ("Checking that each row is what the search
 * looks for"), the self-check ("Reviewing the first run"), the duplicate check ("Checking for duplicates
 * among N rows", its result "Checked N rows for duplicates: ..."). The pages show the newest one of a run still going as
 * one live line with its time going, and no history row of a step that has its result (history()). Where they go is set
 * by the pass while it runs (CampaignOrchestrator::run) and by its end (RunCoordinator::passEndAi); with none, nothing is said.
 */
final class StepStarted
{
    /** The type of a started step's event. */
    public const TYPE = 'started';

    private static ?\Closure $say = null;

    /** Where the steps are said from now (null: nowhere); the one before, to put back. */
    public static function use(?\Closure $say): ?\Closure
    {
        $before = self::$say;
        self::$say = $say;
        return $before;
    }

    /** A step starts: said, never failing the step. */
    public static function say(string $words): void
    {
        if (self::$say === null || trim($words) === '') { return; }
        try {
            (self::$say)($words);
        } catch (\Throwable $e) {
            error_log('SJ step started: ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /** The page whose read was said last, and its words ("page N of <host>"). @var array{0: string, 1: string} */
    private static array $page = ['', ''];

    /** A listing page's read starts: "Reading page N of <host>" (the words of its result line, "Page N of <host>: 2 new"). */
    public static function page(string $url, int $n): void
    {
        $host = self::host($url);
        self::$page = [$url, 'page ' . $n . ($host !== '' ? ' of ' . $host : '')];
        self::say('Reading ' . self::$page[1]);
    }

    /** The AI starts reading a listing page's entries: "Reading the entries on page N of <host>" (the page said last), or on its host. */
    public static function entries(string $url): void
    {
        $host = self::host($url);
        self::say('Reading the entries' . (self::$page[0] === $url ? ' on ' . self::$page[1] : ($host !== '' ? ' on ' . $host : '')));
    }

    /** A web search is asked: "Searching for "<query>"". */
    public static function search(string $query): void
    {
        $q = trim($query);
        if ($q !== '') { self::say('Searching for "' . mb_strimwidth($q, 0, 80, '…') . '"'); }
    }

    /**
     * A run's lines as the pages list them: a started step that has its result (any line after it of the same run) is no
     * line of its own; the newest, still going, stays (the live line), unless its run is not in $going (the runs still going:
     * a step a finished run said last, its pass end's duplicate check, is over).
     * @template T of array|\App\Lib\Harvester\Domain\RunEvent
     * @param list<T> $events oldest first
     * @param ?list<string> $going the runs still going (null: every run)
     * @return list<T>
     */
    public static function history(array $events, ?array $going = null): array
    {
        $last = [];   // run => the index of its newest line
        foreach (array_values($events) as $i => $e) { $last[self::runOf($e)] = $i; }
        $out = [];
        foreach (array_values($events) as $i => $e) {
            if (self::isStarted($e) && ($i < $last[self::runOf($e)] || ($going !== null && !in_array(self::runOf($e), $going, true)))) { continue; }
            $out[] = $e;
        }
        return $out;
    }

    /**
     * The runs still going of a search ($search: its state as stored): those queued or running, and the one in its pass end
     * (it ended, its search runs, and it is not folded yet: its cuts, its self-check, its duplicate check are on their way).
     * @param iterable<\App\Lib\Harvester\Domain\Run> $runs @return list<string> their ids
     */
    public static function goingRuns(array $search, iterable $runs): array
    {
        $out = [];
        foreach ($runs as $r) {
            if (in_array($r->status->value, ['running', 'queued'], true) || self::ending($search, $r)) { $out[] = $r->id; }
        }
        return $out;
    }

    /** Whether $run ended and its search, running, has not folded it yet: its pass end is on its way. */
    public static function ending(array $search, \App\Lib\Harvester\Domain\Run $run): bool
    {
        return !in_array($run->status->value, ['running', 'queued'], true) && ($search['status'] ?? '') === 'running'
            && ($run->summary['search_id'] ?? null) === ($search['id'] ?? '') && !isset(((array) ($search['passLog'] ?? []))[$run->id]);
    }

    /** Whether an event (as an array or a RunEvent) is a started step's. */
    public static function isStarted(array|\App\Lib\Harvester\Domain\RunEvent $e): bool
    {
        return (is_array($e) ? (string) ($e['type'] ?? '') : $e->type) === self::TYPE;
    }

    private static function runOf(array|\App\Lib\Harvester\Domain\RunEvent $e): string
    {
        return is_array($e) ? (string) ($e['runId'] ?? '') : $e->runId;
    }

    /** A page's host as a person reads it: without its leading www; '' when it has none. */
    public static function host(string $url): string
    {
        return (string) preg_replace('/^www\./i', '', (string) (parse_url($url, PHP_URL_HOST) ?: ''));
    }
}
