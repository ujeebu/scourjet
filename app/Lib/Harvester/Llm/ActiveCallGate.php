<?php
namespace App\Lib\Harvester\Llm;

/**
 * A check every AI call passes before it is sent, while one is set (TaphraLlm): it is told the
 * call's worst cost in US dollars (Money\WorstCost::ai: its prompt counted over, its whole output
 * room at the output rate) and throws to refuse the call, which is then never made and costs
 * nothing. Service\AiActions sets it around an action a person takes outside a pass (a steering
 * note, the review, the feedback calls, the reading of keep and cut marks), so an action that the
 * account's balance or its key's budget cannot cover is refused before the AI is asked.
 */
final class ActiveCallGate
{
    /** @var ?\Closure(float): void */
    private static ?\Closure $gate = null;

    /** Sets $gate (null: none) and returns the one it replaces. @param ?\Closure(float): void $gate */
    public static function swap(?\Closure $gate): ?\Closure
    {
        $previous = self::$gate;
        self::$gate = $gate;
        return $previous;
    }

    /** @var ?\Closure(string, ?int, float): void where a call's spend guard ticket goes, held until the action's outcome is known */
    private static ?\Closure $tickets = null;

    /**
     * Sets (or with null clears) where the spend guard tickets of an action's calls go (AiActions), and returns the one it
     * replaces: a ticket is then settled only once the action is known charged (counted on the search's allowance) or not
     * (released: a call whose answer could not be used counts on nothing).
     * @param ?\Closure(string $ticket, ?int $credits, float $usd): void $tickets
     */
    public static function swapTickets(?\Closure $tickets): ?\Closure
    {
        $previous = self::$tickets;
        self::$tickets = $tickets;
        return $previous;
    }

    /** A call's guard ticket, held for its action (true), or none is held (false: the caller settles it now). $credits null: no rate. */
    public static function hold(string $ticket, ?int $credits, float $usd): bool
    {
        if (self::$tickets === null) { return false; }
        (self::$tickets)($ticket, $credits, $usd);
        return true;
    }

    /** The call about to be made, checked by the gate when one is set: it throws to refuse it. */
    public static function before(string $model, string $promptText, int $outputRoom): void
    {
        if (self::$gate === null) { return; }
        (self::$gate)(\App\Lib\Harvester\Money\WorstCost::installed()->ai($model, $promptText, $outputRoom));
    }
}
