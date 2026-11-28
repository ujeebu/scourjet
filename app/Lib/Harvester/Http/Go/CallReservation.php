<?php
namespace App\Lib\Harvester\Http\Go;

/**
 * The credit reservation of the provider call being sent, for the transport under it: the provider reserves a call's
 * worst (Provider\UjeebuProvider::reserve, PHP's credit rules) and sends it within during(); the Go transport hands that
 * reservation to the ledger with the call (its spend guard ticket and file, its worst). Scoped: nothing outlives the
 * call it was made for, so a call answered from a recording (a replay never sends) leaves nothing behind.
 */
final class CallReservation
{
    /** @var list<array{ticket: ?string, worst: int, guard_file: ?string}> */
    private static array $stack = [];

    /**
     * Runs $send with the reservation $ticket (null: none, the call is under no spend guard) of $worst credits current.
     *
     * @template T
     * @param callable(): T $send
     * @return T
     */
    public static function during(?string $ticket, int $worst, ?string $guardFile, callable $send): mixed
    {
        self::$stack[] = ['ticket' => $ticket, 'worst' => max(0, $worst), 'guard_file' => $ticket !== null ? $guardFile : null];
        try {
            return $send();
        } finally {
            array_pop(self::$stack);
        }
    }

    /** The reservation of the call being sent (null: none was made for it). @return ?array{ticket: ?string, worst: int, guard_file: ?string} */
    public static function current(): ?array
    {
        return self::$stack === [] ? null : self::$stack[count(self::$stack) - 1];
    }
}
