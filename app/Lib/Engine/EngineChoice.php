<?php

declare(strict_types=1);

namespace App\Lib\Engine;

/**
 * Which engine runs a search (spec section 6.16): v1, the default, or v2. Each search records its own choice in its
 * sources (`engine`); a search that records none runs the install's default (harvester.yml `engine.default`), and a
 * harness may force one for every search it runs (the SCOURJET_ENGINE environment variable: the v1 wins run on v2).
 */
final class EngineChoice
{
    public const V1 = 'v1';
    public const V2 = 'v2';

    /**
     * The environment variable a harness forces an engine with: v1, v2, or PASS_ONLY (v2's pass on the plan each search's own
     * planner drafts: the tool-choice set's recorded v1 drafts run through v2's action loop).
     */
    public const ENV = 'SCOURJET_ENGINE';
    public const PASS_ONLY = 'v2-pass';

    /** @var ?string the install's default, as read (null: not read yet) */
    private static ?string $default = null;

    /** The engine that runs a search's passes, from its sources. @param array<string, mixed> $sources */
    public static function of(array $sources): string
    {
        $env = getenv(self::ENV);
        if (is_string($env) && strtolower(trim($env)) === self::PASS_ONLY) {
            return self::V2;
        }
        return self::valid($env) ?? self::valid($sources['engine'] ?? null) ?? self::installDefault();
    }

    /** The engine whose planner drafts a search's plan: its engine's, but the search's own under PASS_ONLY. @param array<string, mixed> $sources */
    public static function plannerOf(array $sources): string
    {
        $env = getenv(self::ENV);
        if (is_string($env) && strtolower(trim($env)) === self::PASS_ONLY) {
            return self::valid($sources['engine'] ?? null) ?? self::installDefault();
        }
        return self::of($sources);
    }

    public static function isV2(array $sources): bool
    {
        return self::of($sources) === self::V2;
    }

    /** The engine named by $v, or null when it names none. */
    public static function valid(mixed $v): ?string
    {
        $v = is_string($v) ? strtolower(trim($v)) : '';
        return in_array($v, [self::V1, self::V2], true) ? $v : null;
    }

    /** The install's default engine: harvester.yml engine.default, v1 when it says none. */
    public static function installDefault(): string
    {
        if (self::$default === null) {
            $file = dirname(__DIR__, 2) . '/Config/harvester.yml';
            $yml = is_file($file) ? (array) (\Symfony\Component\Yaml\Yaml::parseFile($file) ?? []) : [];
            self::$default = self::valid($yml['engine']['default'] ?? null) ?? self::V1;
        }
        return self::$default;
    }

    /** @var ?string the engine a new search records, as read (null: not read yet) */
    private static ?string $forNew = null;

    /**
     * The engine a new search records in its sources when it is made (harvester.yml engine.new_searches; the install's
     * default when it says none). A search keeps it for its whole life, so switching this never moves a search that ran.
     */
    public static function forNewSearch(): string
    {
        if (self::$forNew === null) {
            $file = dirname(__DIR__, 2) . '/Config/harvester.yml';
            $yml = is_file($file) ? (array) (\Symfony\Component\Yaml\Yaml::parseFile($file) ?? []) : [];
            self::$forNew = self::newSearchesOf($yml);
        }
        return self::$forNew;
    }

    /** The engine new searches record by a harvester.yml's settings (engine.new_searches, else the install's default). @param array<string, mixed> $yml */
    public static function newSearchesOf(array $yml): string
    {
        return self::valid($yml['engine']['new_searches'] ?? null) ?? self::installDefault();
    }

    /** Tests: the engine new searches record, as harvester.yml's engine.new_searches would say it (null: the file's again). */
    public static function useForNewSearches(?string $engine): void
    {
        self::$forNew = $engine !== null ? self::newSearchesOf(['engine' => ['new_searches' => $engine]]) : null;
    }

    /** Tests: forget the default read, so the next call reads the file again. */
    public static function reset(): void
    {
        self::$default = null;
        self::$forNew = null;
    }
}
