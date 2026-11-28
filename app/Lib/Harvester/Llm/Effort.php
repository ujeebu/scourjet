<?php
namespace App\Lib\Harvester\Llm;

use App\Lib\Harvester\HarvesterConfig;

/**
 * How much an AI call thinks, by the kind of call it is (its purpose: TaphraLlm's role, a recording's
 * key): harvester.yml's ai.effort (HarvesterConfig::aiEffort), its purpose's level, else its default.
 * SCOURJET_AI_EFFORT in the environment wins over the file, for one process and its children (a live
 * check trying another level): one level for every call ("medium"), or purpose=level pairs
 * ("extract=low,judge=medium"); a level that is none is left out. Only a model that takes an effort
 * is sent it (ModelRequest): an older model is asked as before.
 */
final class Effort
{
    /** The environment variable that sets the effort over harvester.yml. */
    public const ENV = 'SCOURJET_AI_EFFORT';

    /** The key of the level a purpose the config does not name thinks at. */
    public const DEFAULT = 'default';

    /** @var array<string, string>|null the levels by purpose (DEFAULT: the others'), as read */
    private static ?array $levels = null;

    /** @var array<string, string>|null the config's levels, when a caller gave them (use()) */
    private static ?array $config = null;

    /** The effort a call of $purpose names: low, medium, high, xhigh or max. */
    public static function of(string $purpose): string
    {
        $levels = self::levels();
        return $levels[$purpose] ?? $levels[self::DEFAULT] ?? 'medium';
    }

    /** The levels by purpose: the config's, the environment's over them. @return array<string, string> */
    public static function levels(): array
    {
        if (self::$levels === null) {
            $levels = self::$config ?? self::fromFile();
            $env = self::parse((string) getenv(self::ENV));
            if (isset($env['*'])) { $levels = [self::DEFAULT => $env['*']]; unset($env['*']); }
            self::$levels = array_replace($levels, $env);
        }
        return self::$levels;
    }

    /** The levels of $config (a test's, a process that loaded its own), or null: harvester.yml's again. The environment still wins. */
    public static function use(?HarvesterConfig $config): void
    {
        self::$config = $config?->aiEffort();
        self::$levels = null;
    }

    /**
     * The levels an environment value names: "medium" for every call ('*'), "extract=low,judge=medium" for those purposes;
     * a level that is none is left out. @return array<string, string>
     */
    public static function parse(string $value): array
    {
        $value = trim($value);
        if ($value === '') { return []; }
        if (!str_contains($value, '=')) {
            $level = ModelRequest::level(strtolower($value));
            return $level !== null ? ['*' => $level] : [];
        }
        $out = [];
        foreach (explode(',', $value) as $pair) {
            [$purpose, $level] = array_map('trim', explode('=', $pair, 2) + [1 => '']);
            $level = ModelRequest::level(strtolower($level));
            if ($purpose !== '' && $level !== null) { $out[$purpose] = $level; }
        }
        return $out;
    }

    /** @return array<string, string> harvester.yml's levels (its defaults when the file cannot be read) */
    private static function fromFile(): array
    {
        try {
            return HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml')->aiEffort();
        } catch (\Throwable) {
            return HarvesterConfig::defaults()->aiEffort();
        }
    }
}
