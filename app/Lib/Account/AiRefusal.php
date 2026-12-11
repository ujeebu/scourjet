<?php
namespace App\Lib\Account;

/**
 * Hosted, in one process (a pass worker, a planner, a web request): the AI provider refused
 * ScourJet's key, or cannot bill the account behind it (AiRefused). note() logs one ALERT line naming
 * the provider's answer (never the key), the second kind as an account that cannot be billed, and
 * remembers it. In production it then asks the edition's key check once, now (confirm():
 * KeyResolver::aiKeyVerdictNow): only a refusal of the key check itself is kept for the hour (the
 * health check and new searches see it at once); a refusal of one model or feature that the key
 * check does not meet is not kept for the hour: it is said as the refusal of that model, and kept
 * apart for health until a call to that model is answered again (AiModelRefusal). From then on
 * TaphraLlm makes no further AI call in this process and the pass's
 * halt probe stops the engine before its next page, so the pass ends with `aiRefused` and the
 * search stops saying "Searches are not available right now. We have been told." Nothing is
 * charged for the calls the provider refused (they used no tokens).
 */
final class AiRefusal
{
    private static ?AiRefused $tripped = null;
    /** True once this process asked the key check about a refusal (confirm()). */
    private static bool $confirmed = false;
    /** @var ?callable(string $storageDir): ?array tests: the key check confirm() asks (null: the edition's, KeyResolver::aiKeyVerdictNow) */
    private static $check = null;

    /** Notes $e when it is a refusal (any other failure is not). */
    public static function note(\Throwable $e): void
    {
        if ($e instanceof AiRefused && self::$tripped === null) {
            self::$tripped = $e;
            $said = rtrim(\App\Lib\Edition\Extensions::keys()->aiKeyScrubbed($e->providerMessage), '.');   // never a key the provider echoed back
            if (self::confirm() === 'ok') {
                // The key check is answered: the provider refused a model or a request, not the key. Kept for health, which
                // reports it until a call to that model is answered again (AiModelRefusal), so the uptime check mails it.
                error_log('SJ ALERT: the AI provider refuses calls to ' . ($e->model !== '' ? 'the model ' . $e->model : 'a model or request')
                    . ' (' . $e->status . '): ' . $said . '. The key itself works (the key check is answered): hosted passes that use this model stop until it is served again.');
                try {
                    AiModelRefusal::note(dirname(Edition::storageDir()), $e->model, $e->status, $e->providerMessage);
                } catch (\Throwable $x) {
                    error_log('SJ AI refusal of a model not kept: ' . $x::class);
                }
                return;
            }
            error_log($e->cannotBill
                ? 'SJ ALERT: the AI provider says the account behind ScourJet\'s key cannot be billed (' . $e->status . '): ' . $said
                    . '. Hosted searches stop until the account has credit again (then the key check: hosted-deploy-step.sh).'
                : 'SJ ALERT: the AI provider refuses ScourJet\'s key (' . $e->status . '): ' . $said
                    . '. Hosted searches stop until the key is fixed (deploy step: hosted-deploy-step.sh).');
        }
    }

    /**
     * Hosted production, once a process: the edition's key check asked now (one message call: KeyResolver::aiKeyVerdictNow),
     * unless it already holds a refusal of this key (KeyResolver::aiKeyRefusalKept). Its own answer is kept as every key
     * check's is: a refusal (the key, the account's billing or spend limit) is kept for the hour, so the next health check
     * reports it and new searches and passes stop on it at once; an answer of ok keeps nothing refused (a refusal of one model
     * or feature only: note() keeps that one apart, AiModelRefusal), and no answer keeps nothing. Its verdict: refused (also
     * when a refusal was already kept), ok, unknown; null when it was not asked (another edition or mode, or asked already in
     * this process).
     */
    private static function confirm(): ?string
    {
        if (self::$confirmed || !Edition::isHosted() || (self::$check === null && !\App\Lib\Production\AppMode::isProduction())) { return null; }
        self::$confirmed = true;
        try {
            $dir = dirname(Edition::storageDir());
            $keys = \App\Lib\Edition\Extensions::keys();
            if ($keys->aiKeyRefusalKept($dir) !== null) { return 'refused'; }
            $r = (self::$check ?? static fn(string $d): ?array => $keys->aiKeyVerdictNow($d))($dir);
            $verdict = (string) ($r['verdict'] ?? 'unknown');
            if ($verdict !== 'refused') {
                error_log('SJ AI refusal: the key check answers ' . $verdict . ' now, so it is not kept for the hour');
            }
            return $verdict;
        } catch (\Throwable $x) {
            error_log('SJ AI refusal: the key check could not be asked: ' . $x::class);
            return 'unknown';
        }
    }

    /** Tests only: the key check confirm() asks (null: the real one). @param ?callable(string $storageDir): array $check */
    public static function checkWith(?callable $check): void
    {
        self::$check = $check;
    }

    public static function tripped(): ?AiRefused
    {
        return self::$tripped;
    }

    /** Tests only. */
    public static function reset(): void
    {
        self::$tripped = null;
        self::$confirmed = false;
        self::$check = null;
    }
}
