<?php
namespace App\Lib\Harvester;

/**
 * The strictness rules as named switches (app/Config/strictness.json): the rules that remove rows
 * or values (leads, the range, location, item and subject cuts, the entity kind, the own-website
 * and attribution rules, the field rules' breaker). Each is on in production. A replay turns one
 * off with SJ_STRICTNESS_OFF=name,name (bin/replay-run.php --off, bin/effect.php), to see what that
 * rule removed: a lost row or value that comes back with a rule off was removed by that rule.
 *
 * Beside them, the engine features (feature()): a change to a prompt or the plan that stays off in
 * the committed config until its own live canary passes; SJ_FEATURES_ON=name turns one on in a
 * process and its children, SJ_FEATURES_OFF=name turns one off (it wins: understand_first, on as
 * committed, is turned off this way by an install that plans without asking first).
 */
final class Strictness
{
    /** The environment variable that turns rules off: a comma list of names. */
    public const ENV = 'SJ_STRICTNESS_OFF';

    /** @var array<string, array{on: bool, what: string}>|null */
    private static ?array $rules = null;

    /** True unless the rule is switched off (the environment, then the config). An unknown name is a mistake. */
    public static function on(string $rule): bool
    {
        $rules = self::rules();
        if (!isset($rules[$rule])) { throw new \InvalidArgumentException("no strictness rule $rule (app/Config/strictness.json)"); }
        if (in_array($rule, self::offInEnv(), true)) { return false; }
        return $rules[$rule]['on'];
    }

    /** @return array<string, array{on: bool, what: string}> every rule, by name */
    public static function rules(): array
    {
        if (self::$rules === null) {
            $data = json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/Config/strictness.json'), true);
            $out = [];
            foreach ((array) ($data['rules'] ?? []) as $name => $r) {
                $out[(string) $name] = ['on' => ($r['on'] ?? true) !== false, 'what' => (string) ($r['what'] ?? '')];
            }
            self::$rules = $out;
        }
        return self::$rules;
    }

    /** The environment variable that turns parked features on: a comma list of names. */
    public const FEATURES_ENV = 'SJ_FEATURES_ON';

    /** The environment variable that turns features off (one on in the config, or in SJ_FEATURES_ON): a comma list of names; it wins. */
    public const FEATURES_OFF_ENV = 'SJ_FEATURES_OFF';

    /** @var array<string, array{on: bool, what: string}>|null */
    private static ?array $features = null;

    /**
     * True when the engine feature is on (the environment, then the config): a feature that
     * changes a prompt or the plan, parked off until its own live canary passes. SJ_FEATURES_OFF
     * turns one off and wins over SJ_FEATURES_ON and the config. An unknown name is a mistake.
     */
    public static function feature(string $name): bool
    {
        $features = self::features();
        if (!isset($features[$name])) { throw new \InvalidArgumentException("no feature $name (app/Config/strictness.json)"); }
        if (in_array($name, self::featuresInEnv(self::FEATURES_OFF_ENV), true)) { return false; }
        if (in_array($name, self::featuresInEnv(self::FEATURES_ENV), true)) { return true; }
        return $features[$name]['on'];
    }

    /** The features an environment variable (FEATURES_ENV, FEATURES_OFF_ENV) names. An unknown name is a mistake. @return list<string> */
    private static function featuresInEnv(string $var): array
    {
        $env = getenv($var);
        if (!is_string($env) || trim($env) === '') { return []; }
        $names = array_values(array_filter(array_map('trim', explode(',', $env))));
        $unknown = array_diff($names, array_keys(self::features()));
        if ($unknown !== []) { throw new \InvalidArgumentException('no feature ' . implode(', ', $unknown) . " ($var, app/Config/strictness.json)"); }
        return $names;
    }

    /** @return array<string, array{on: bool, what: string}> every feature, by name (off unless the config says on) */
    public static function features(): array
    {
        if (self::$features === null) {
            $data = json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/Config/strictness.json'), true);
            $out = [];
            foreach ((array) ($data['features'] ?? []) as $name => $f) {
                $out[(string) $name] = ['on' => ($f['on'] ?? false) === true, 'what' => (string) ($f['what'] ?? '')];
            }
            self::$features = $out;
        }
        return self::$features;
    }

    /** The rules the environment turns off. @return list<string> */
    public static function offInEnv(): array
    {
        $env = getenv(self::ENV);
        if (!is_string($env) || trim($env) === '') { return []; }
        $names = array_values(array_filter(array_map('trim', explode(',', $env))));
        $unknown = array_diff($names, array_keys(self::rules()));
        if ($unknown !== []) { throw new \InvalidArgumentException('no strictness rule ' . implode(', ', $unknown) . ' (app/Config/strictness.json)'); }
        return $names;
    }
}
