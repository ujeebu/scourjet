<?php

declare(strict_types=1);

namespace App\Lib\Engine\Log;

use App\Lib\Account\Edition;

/**
 * Whether the planning log is written: harvester.yml engine.planning_log, `hosted` (the default: on in the hosted edition,
 * off on a self-hosted install), `on` or `off`. The SCOURJET_PLANNING_LOG environment variable overrides it (a test, a
 * harness). Wherever it is on, it writes only into the storage of the work it records (a test's or a replay's own).
 */
final class LogSwitch
{
    public const ENV = 'SCOURJET_PLANNING_LOG';
    public const ON = 'on';
    public const OFF = 'off';
    public const HOSTED = 'hosted';

    /** @var ?string the setting as read (null: not read yet) */
    private static ?string $setting = null;

    public static function on(): bool
    {
        $mode = self::mode();
        return $mode === self::ON || ($mode === self::HOSTED && Edition::isHosted());
    }

    /** The mode in force: the environment's, else harvester.yml's, else hosted. */
    public static function mode(): string
    {
        $env = getenv(self::ENV);
        return (is_string($env) ? self::valid($env) : null) ?? (self::$setting ??= self::fromFile());
    }

    public static function valid(mixed $v): ?string
    {
        $v = is_string($v) ? strtolower(trim($v)) : (is_bool($v) ? ($v ? self::ON : self::OFF) : '');
        return in_array($v, [self::ON, self::OFF, self::HOSTED], true) ? $v : null;
    }

    private static function fromFile(): string
    {
        try {
            $file = dirname(__DIR__, 3) . '/Config/harvester.yml';
            $yml = is_file($file) ? (array) (\Symfony\Component\Yaml\Yaml::parseFile($file) ?? []) : [];
            return self::valid($yml['engine']['planning_log'] ?? null) ?? self::HOSTED;
        } catch (\Throwable) {
            return self::HOSTED;
        }
    }

    /** Tests: the file is read again. */
    public static function reset(): void
    {
        self::$setting = null;
    }
}
