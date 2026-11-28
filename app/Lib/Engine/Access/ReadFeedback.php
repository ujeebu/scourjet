<?php

declare(strict_types=1);

namespace App\Lib\Engine\Access;

use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Frontier\Cursor;

/**
 * The read facts in engine v2's action loop (the parked read_failure_feedback): each step's read is noted (it read a page of
 * its host's page type, or it failed and why), and each action that reads a host's page is weighed by what is known of that
 * page type there (ReadFacts::verdict): doubtful ranks lower, avoided is not run (said once in the Log), a retry runs.
 * The pass's notes are written to the install's facts at its end.
 */
final class ReadFeedback
{
    public const SWITCH = 'read_failure_feedback';

    /** @var list<string> */
    private array $notices = [];
    /** @var array<string, true> host and page type said avoided in the Log */
    private array $said = [];

    public function __construct(private readonly ReadFacts $facts) {}

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /** The install's, in its storage (null: the switch is off, or no storage). */
    public static function forStorage(?string $storage): ?self
    {
        return $storage !== null && $storage !== '' && self::on() ? new self(ReadFacts::inStorage($storage)) : null;
    }

    public function facts(): ReadFacts
    {
        return $this->facts;
    }

    /** What a cursor's read stood at before its step. @return array{0: int, 1: ?string, 2: int} */
    public static function before(Cursor $c): array
    {
        return [$c->pagesRead, $c->lastError, $c->failures];
    }

    /** A step ran: its read is noted, when it read a host's page (a search reads none). @param array{0: int, 1: ?string, 2: int} $before */
    public function after(Cursor $c, array $before): void
    {
        $type = PageType::of($c);
        $host = self::hostOf($c);
        if ($type === null || $host === '') { return; }
        if ($c->pagesRead > $before[0]) {
            $this->facts->worked($host, $type);
            return;
        }
        if ($c->lastError === null || ($c->lastError === $before[1] && $c->failures <= $before[2])) { return; }
        $e = ReadError::of($c->lastError);
        if ($e === null) { return; }
        $was = $this->facts->verdict($host, $type);
        $this->facts->failed($host, $type, $e);
        if ($was !== ReadFacts::AVOID && $this->facts->verdict($host, $type) === ReadFacts::AVOID) {
            $this->said[$host . '|' . $type] = true;
            $this->notices[] = 'Not reading ' . $host . "'s " . substr(PageType::label($type), 4) . ' for now: ' . ReadError::label($e->reason)
                . ' on its last reads (tried again later)';
        }
    }

    /**
     * What is known of reading the page a cursor would read: ok for a search, for a cursor that already read pages, and
     * where nothing failed; else doubt, avoid or retry (ReadFacts). An avoided one is said once in the Log.
     */
    public function verdict(Cursor $c): string
    {
        $type = PageType::of($c);
        $host = self::hostOf($c);
        if ($type === null || $host === '' || $c->pagesRead > 0) { return ReadFacts::OK; }
        $v = $this->facts->verdict($host, $type);
        if ($v === ReadFacts::AVOID && !isset($this->said[$host . '|' . $type])) {
            $this->said[$host . '|' . $type] = true;
            $this->notices[] = 'Left out ' . $host . "'s " . substr(PageType::label($type), 4) . ': their reads failed in earlier searches (tried again later)';
        }
        return $v;
    }

    /** What a doubtful page type's actions are worth in the order, as a share of their expected rows a credit. */
    public static function doubtFactor(): float
    {
        return max(0.0, min(1.0, (float) Thresholds::get('reads.doubt_factor')));
    }

    /** @return list<string> */
    public function drainNotices(): array
    {
        $n = $this->notices;
        $this->notices = [];
        return $n;
    }

    /** The pass's notes, written to the install's facts; never fails the pass. */
    public function save(): void
    {
        try {
            $this->facts->save();
        } catch (\Throwable $e) {
            error_log('SJ read facts: not saved (' . $e::class . ')');
        }
    }

    private static function hostOf(Cursor $c): string
    {
        $h = $c->host !== '' ? $c->host : Cursor::hostOf($c->value);
        $h = strtolower($h);
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
