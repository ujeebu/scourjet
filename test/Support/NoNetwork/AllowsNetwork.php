<?php
namespace App\Test\Support\NoNetwork;

/**
 * A test's opt-in to reach hosts other than this machine, by name and with its reason, on the
 * test method or its class: #[AllowsNetwork(hosts: ['api.example.com'], reason: 'why')]. While
 * the test runs, the network guard (App\Lib\Net\NoNetwork) lets those hosts through, in its
 * process and the ones it starts; every other host stays refused. No test of the suite uses it
 * today: a test is answered by a fake transport, model or local server.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class AllowsNetwork
{
    /** @param list<string> $hosts */
    public function __construct(public readonly array $hosts, public readonly string $reason)
    {
        if ($hosts === [] || in_array('', array_map('trim', $hosts), true) || trim($reason) === '') {
            throw new \InvalidArgumentException('#[AllowsNetwork] names each host it reaches and says why');
        }
    }

    /** The hosts $class (and its $method) opted into. @return list<string> */
    public static function hostsFor(string $class, ?string $method): array
    {
        if (!class_exists($class)) { return []; }
        $attrs = (new \ReflectionClass($class))->getAttributes(self::class);
        if ($method !== null && method_exists($class, $method)) {
            $attrs = array_merge($attrs, (new \ReflectionMethod($class, $method))->getAttributes(self::class));
        }
        $hosts = [];
        foreach ($attrs as $a) {
            foreach ($a->newInstance()->hosts as $h) { $hosts[] = strtolower(trim($h)); }
        }
        return array_values(array_unique($hosts));
    }
}
