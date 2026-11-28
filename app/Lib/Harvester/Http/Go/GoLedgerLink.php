<?php
namespace App\Lib\Harvester\Http\Go;

/**
 * Tells the Go transport's ledger what PHP booked for a reservation it carried: the spend guard's closing of a ticket
 * (Money\ActiveSpendGuard::after, afterUnknown, release) is passed on for the tickets the Go transport submitted in this
 * process (watch), once, then forgotten. A lost acknowledgement costs nothing: the reconciler closes the reservation by
 * the same rule once its pass's process is gone (bin/go-ledger.php).
 */
final class GoLedgerLink
{
    /** @var array<string, GoSocket> ticket => the socket its call went through */
    private static array $watched = [];

    /** The ticket's call went through $socket: its closing is told there. */
    public static function watch(string $ticket, GoSocket $socket): void
    {
        self::$watched[$ticket] = $socket;
        if (count(self::$watched) > 10000) { self::$watched = array_slice(self::$watched, -5000, null, true); }
    }

    /** PHP booked $charged credits for the ticket's call. */
    public static function settled(?string $ticket, int $charged): void
    {
        $socket = self::take($ticket);
        $socket?->json('POST', '/v1/ledger/settle', ['reservation_id' => $ticket, 'charged' => max(0, $charged)], 3.0);
    }

    /** PHP gave the ticket back (its call was never sent). */
    public static function released(?string $ticket): void
    {
        $socket = self::take($ticket);
        $socket?->json('POST', '/v1/ledger/release', ['reservation_id' => $ticket], 3.0);
    }

    private static function take(?string $ticket): ?GoSocket
    {
        if ($ticket === null || !isset(self::$watched[$ticket])) { return null; }
        $s = self::$watched[$ticket];
        unset(self::$watched[$ticket]);
        return $s;
    }

    /** Nothing watched (a test's start). */
    public static function reset(): void
    {
        self::$watched = [];
    }
}
