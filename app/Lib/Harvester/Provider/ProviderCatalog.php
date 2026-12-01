<?php
namespace App\Lib\Harvester\Provider;

use Symfony\Component\Yaml\Yaml;

/** The install-time catalog: named instances + which are available per endpoint. */
final class ProviderCatalog
{
    /** @param array<string,ProviderInstance> $instances @param array<string,list<string>> $endpoints */
    private function __construct(private readonly array $instances, private readonly array $endpoints) {}

    /**
     * The catalog this process's passes build their chains from: self-hosted with a routing in force (Settings\Routing: the
     * install's connections and roles), the routing's; else providers.yml (hosted, a test, a script that boots none).
     */
    public static function installed(): self
    {
        $r = \App\Lib\Settings\Routing::current();
        return $r !== null ? $r->catalog() : self::fromFile(dirname(__DIR__, 3) . '/Config/providers.yml');
    }

    public static function fromFile(string $path): self
    {
        return self::fromArray(self::configOf($path));
    }

    /**
     * The catalog file as read, with its dev overlay when one sits beside it (providers.yml: providers.dev.yml): the
     * instances of the development setup (Ujeebu's QA gateway) that the public tree does not ship. The overlay's
     * instances join or replace the file's, each endpoint it lists replaces the file's chain, and its
     * capability_sources join the file's.
     *
     * @return array<string, mixed>
     */
    public static function configOf(string $path): array
    {
        $a = is_readable($path) ? (Yaml::parseFile($path) ?? []) : [];
        $dev = preg_replace('/\.yml$/', '.dev.yml', $path);
        if ($dev === null || $dev === $path || !is_readable($dev)) {
            return $a;
        }
        $o = Yaml::parseFile($dev) ?? [];
        foreach (['instances', 'endpoints', 'capability_sources'] as $k) {
            if (is_array($o[$k] ?? null)) {
                $a[$k] = array_replace(is_array($a[$k] ?? null) ? $a[$k] : [], $o[$k]);
            }
        }
        return $a;
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        $instances = [];
        foreach (($a['instances'] ?? []) as $name => $cfg) {
            $basis = isset($cfg['usd_per_1000_credits']) ? 'usd_per_1000_credits' : 'usd_per_1000_calls';
            $instances[$name] = new ProviderInstance(
                name: (string) $name,
                type: (string) ($cfg['type'] ?? ''),
                keyEnv: (string) ($cfg['key_env'] ?? ''),
                baseUri: isset($cfg['base_uri']) ? (string) $cfg['base_uri'] : null,
                costBasis: $basis,
                costRate: (float) ($cfg[$basis] ?? 0.0),
                optInEnv: isset($cfg['opt_in_env']) ? (string) $cfg['opt_in_env'] : null,
                label: isset($cfg['label']) ? trim((string) $cfg['label']) : '',
                defaultExitCountry: is_string($cfg['default_exit_country'] ?? null) && preg_match('/^[A-Za-z]{2}$/', trim($cfg['default_exit_country'])) === 1
                    ? strtoupper(trim($cfg['default_exit_country'])) : null,
                jsCostRate: is_numeric($cfg['usd_per_1000_js_calls'] ?? null) ? max(0.0, (float) $cfg['usd_per_1000_js_calls']) : null,
                options: array_map('strval', array_filter(is_array($cfg['options'] ?? null) ? $cfg['options'] : [], 'is_scalar')),
            );
        }
        $endpoints = [];
        foreach (($a['endpoints'] ?? []) as $ep => $list) {
            $endpoints[(string) $ep] = array_values(array_map('strval', (array) $list));
        }
        return new self($instances, $endpoints);
    }

    /** @return list<string> instance names available for the endpoint, in catalog order */
    public function availableFor(string $endpoint): array
    {
        return $this->endpoints[$endpoint] ?? [];
    }

    /** True when the catalog has an instance of that name (for any endpoint). */
    public function has(string $name): bool
    {
        return isset($this->instances[$name]);
    }

    public function instance(string $name): ProviderInstance
    {
        if (!isset($this->instances[$name])) {
            throw new \InvalidArgumentException("Unknown provider instance: {$name}");
        }
        return $this->instances[$name];
    }

    /**
     * The instance that leads $endpoint's chain for $selection (endpoint => instances, in order; none listed: the catalog's), as
     * ProviderResolver builds the chain: the first whose key ($env, by its key_env) is set, an opt-in instance only when its
     * opt_in_env is '1' and after the others; when no instance of the chain has its key here, its first. Null for an empty chain.
     *
     * @param array<string, list<string>> $selection
     * @param array<string, string> $env
     */
    public function lead(string $endpoint, array $selection, array $env): ?ProviderInstance
    {
        $regular = [];
        $optIn = [];
        foreach ((array) ($selection[$endpoint] ?? $this->availableFor($endpoint)) as $name) {
            $i = $this->instances[(string) $name] ?? null;
            if ($i === null) { continue; }
            if ($i->optInEnv === null) { $regular[] = $i; } elseif ((string) ($env[$i->optInEnv] ?? '') === '1') { $optIn[] = $i; }
        }
        $chain = [...$regular, ...$optIn];
        foreach ($chain as $i) {
            if ($i->keyEnv !== '' && (string) ($env[$i->keyEnv] ?? '') !== '') { return $i; }
            if ($i->keyEnv === '' && $i->optInEnv !== null) { return $i; }   // keyless and opted in (the built-in fetcher)
        }
        return $chain[0] ?? null;
    }

    /** @return list<ProviderInstance> All configured provider instances in catalog order. */
    public function instances(): array
    {
        return array_values($this->instances);
    }
}
