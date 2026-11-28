<?php
namespace App\Lib\Account;

/**
 * Hosted, in one process (a pass worker, a planner, a web request): the AI provider refused
 * ScourJet's key. trip() logs one ALERT line naming the provider's answer (never the key) and
 * remembers it; from then on TaphraLlm makes no further AI call in this process and the pass's
 * halt probe stops the engine before its next page, so the pass ends with `aiRefused` and the
 * search stops saying "Searches are not available right now. We have been told." Nothing is
 * charged for the calls the provider refused (they used no tokens).
 */
final class AiRefusal
{
    private static ?AiRefused $tripped = null;

    /** Notes $e when it is a refusal (any other failure is not). */
    public static function note(\Throwable $e): void
    {
        if ($e instanceof AiRefused && self::$tripped === null) {
            self::$tripped = $e;
            error_log('SJ ALERT: the AI provider refuses ScourJet\'s key (' . $e->status . '): ' . $e->providerMessage
                . '. Hosted searches stop until the key is fixed (deploy step: hosted-deploy-step.sh).');
        }
    }

    public static function tripped(): ?AiRefused
    {
        return self::$tripped;
    }

    /** Tests only. */
    public static function reset(): void
    {
        self::$tripped = null;
    }
}
