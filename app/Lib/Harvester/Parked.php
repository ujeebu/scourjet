<?php
namespace App\Lib\Harvester;

/**
 * Parked behaviour changes as named switches (app/Config/parked.json): changes built and checked
 * offline that change what a live search does (which searches its pass runs, what its prompts
 * are given). Each is off until a live canary of the use cases it touches passes with it on; the
 * canary runs with SJ_PARKED_ON=name,name, which turns them on for that process and its children.
 * Once one is on, SJ_PARKED_OFF=name,name turns it off again for one process and its children, to
 * see what it gives (a test, a replay, a diagnosis), never in production. An unknown name is a mistake.
 */
final class Parked
{
    /** The environment variable that turns parked changes on: a comma list of names. */
    public const ENV = 'SJ_PARKED_ON';

    /** The environment variable that turns changes off again (one on in the config): a comma list of names; it wins. */
    public const OFF_ENV = 'SJ_PARKED_OFF';

    /** @var array<string, array{on: bool, what: string, canary: string, records: list<string>}>|null */
    private static ?array $switches = null;

    /** True when the change is on (the environment, then the config); SJ_PARKED_OFF turns it off. */
    public static function on(string $name): bool
    {
        $all = self::switches();
        if (!isset($all[$name])) { throw new \InvalidArgumentException("no parked change $name (app/Config/parked.json)"); }
        if (in_array($name, self::offInEnv(), true)) { return false; }
        return in_array($name, self::onInEnv(), true) || $all[$name]['on'];
    }

    /** @return array<string, array{on: bool, what: string, canary: string}> every parked change, by name */
    public static function switches(): array
    {
        if (self::$switches === null) {
            $data = json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/Config/parked.json'), true);
            $out = [];
            foreach ((array) ($data['switches'] ?? []) as $name => $s) {
                $out[(string) $name] = ['on' => ($s['on'] ?? false) === true, 'what' => (string) ($s['what'] ?? ''), 'canary' => (string) ($s['canary'] ?? ''),
                    'records' => array_values(array_filter(array_map('strval', (array) ($s['records'] ?? [])), 'strlen'))];
            }
            self::$switches = $out;
        }
        return self::$switches;
    }

    /**
     * The changes that are on (the environment, then the config) and make calls of their own that a
     * run's recording keeps under their purposes (`records` in parked.json), of which the recording
     * holds none: the run was made with them off. A replay of it runs with them off too, as its run
     * did (Test\Eval\Replay\RunReplay); else every frozen search recorded before a change was built
     * misses that change's calls once it is turned on (the kind net's kind_check: phase 5 lost five
     * gate wins on llm_misses this way).
     *
     * @param list<string> $purposes the purposes the recording's LLM calls were made under
     * @return list<string>
     */
    public static function unrecorded(array $purposes): array
    {
        $out = [];
        foreach (self::switches() as $name => $s) {
            if ($s['records'] === [] || !self::on($name)) { continue; }
            if (array_intersect($s['records'], $purposes) === []) { $out[] = $name; }
        }
        return $out;
    }

    /** The changes the environment turns on. @return list<string> */
    public static function onInEnv(): array
    {
        return self::named(self::ENV);
    }

    /** The changes the environment turns off again. @return list<string> */
    public static function offInEnv(): array
    {
        return self::named(self::OFF_ENV);
    }

    /** @return list<string> the names an environment variable lists, each a parked change */
    private static function named(string $var): array
    {
        $env = getenv($var);
        if (!is_string($env) || trim($env) === '') { return []; }
        $names = array_values(array_filter(array_map('trim', explode(',', $env))));
        $unknown = array_diff($names, array_keys(self::switches()));
        if ($unknown !== []) { throw new \InvalidArgumentException('no parked change ' . implode(', ', $unknown) . ' (app/Config/parked.json)'); }
        return $names;
    }
}
