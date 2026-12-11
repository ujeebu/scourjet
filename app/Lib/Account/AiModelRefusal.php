<?php
namespace App\Lib\Account;

use App\Lib\Clock;

/**
 * Hosted production: the AI provider refused calls to one model while ScourJet's key works (the key check answered:
 * AiRefusal::confirm), e.g. a 403 permission_error for a model the account may not use. Every pass that uses the model is
 * refused, while the key check stays answered and health would stay quiet: kept in <storage>/hosted/ai-model-refusal.json
 * (the model, the provider's answer, when; mode 600, never the key), health reports it as a problem (the outside uptime
 * check mails it) for a day after its last refusal, and the next answered call to that model in any process clears it
 * (served(): Llm\TaphraLlm).
 */
final class AiModelRefusal
{
    /** How long after its last refusal a refused model is reported. */
    public const MAX_AGE = 86400;

    /** @var ?array{model:string, status:int, message:string, at:int} this process's view of the record (read once: served()) */
    private static ?array $known = null;
    private static bool $read = false;

    /** The provider refused calls to $model (its status and words) while the key works: kept for health. */
    public static function note(string $storageDir, string $model, int $status, string $message, ?int $now = null): void
    {
        $r = ['model' => $model, 'status' => $status, 'message' => \App\Lib\Edition\Extensions::keys()->aiKeyScrubbed($message), 'at' => $now ?? Clock::now()];
        $file = self::file($storageDir);
        if (!is_dir(dirname($file))) { @mkdir(dirname($file), 0700, true); }
        $old = umask(0077);
        try {
            \App\Lib\Harvester\Repository\File\AtomicFile::write($file, (string) json_encode($r));
            @chmod($file, 0600);
        } catch (\RuntimeException) {
            // Not kept: the ALERT line in the log still says it.
        } finally {
            umask($old);
        }
        self::$known = $r;
        self::$read = true;
    }

    /** The refused model health reports (null: none, or its last refusal is over MAX_AGE old). @return ?array{model:string, status:int, message:string, at:int} */
    public static function known(string $storageDir, ?int $now = null): ?array
    {
        $file = self::file($storageDir);
        $r = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (!is_array($r) || !is_string($r['model'] ?? null) || ($now ?? Clock::now()) - (int) ($r['at'] ?? 0) >= self::MAX_AGE) { return null; }
        return ['model' => $r['model'], 'status' => (int) ($r['status'] ?? 0), 'message' => (string) ($r['message'] ?? ''), 'at' => (int) ($r['at'] ?? 0)];
    }

    /** The health line for a refused model, without its closing full stop. @param array{model:string, status:int, message:string, at:int} $r */
    public static function line(array $r): string
    {
        return 'the AI provider refuses calls to ' . ($r['model'] !== '' ? 'the model ' . $r['model'] : 'a model') . ' (' . $r['status'] . '): '
            . rtrim(trim($r['message']), '.') . '; the key itself works, passes that use it stop (last refused ' . gmdate('Y-m-d H:i', $r['at']) . ' UTC)';
    }

    /**
     * Hosted: the provider answered a call to $model (Llm\TaphraLlm): a refusal kept for that model is over. The record is read
     * once a process, so an answered call costs nothing when none is kept.
     */
    public static function served(string $model): void
    {
        if ($model === '' || !Edition::isHosted()) { return; }
        $dir = dirname(Edition::storageDir());
        if (!self::$read) {
            self::$read = true;
            self::$known = self::known($dir);
        }
        if (self::$known === null || self::$known['model'] !== $model) { return; }
        self::$known = null;
        @unlink(self::file($dir));
    }

    /** Tests only. */
    public static function reset(): void
    {
        self::$known = null;
        self::$read = false;
    }

    private static function file(string $storageDir): string
    {
        return rtrim($storageDir, '/') . '/hosted/ai-model-refusal.json';
    }
}
