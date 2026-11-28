<?php
namespace App\Lib\Settings;

/**
 * Changes to the install's routing as Settings and the setup save them (SettingsStore: `connections`, `roles`). The first
 * change of an install that never saved connections writes the ones its earlier fields and environment give (Routing's
 * legacy reading) first, so nothing it ran with is lost; from then on the saved connections are the routing's. A key is
 * kept only where it was given (typed: in the settings file, mode 600; an environment variable's name: only the name).
 */
final class RoutingStore
{
    public function __construct(private readonly SettingsStore $store, private readonly string $workspace = 'default') {}

    public static function app(): self
    {
        return new self(new SettingsStore());
    }

    /** The routing as saved now (the environment as the fallback). */
    public function routing(): Routing
    {
        return Routing::fromSettings($this->store->stored($this->workspace), getenv() ?: []);
    }

    /** @return array<string, array<string, mixed>> the saved connections, those the earlier fields give for an install that has none */
    public function connections(): array
    {
        $stored = $this->store->stored($this->workspace);
        if (is_array($stored['connections'] ?? null)) { return $stored['connections']; }
        $out = [];
        foreach (Routing::fromSettings($stored, getenv() ?: [])->connections() as $c) { $out[$c->id] = $c->toArray(); }
        return $out;
    }

    /**
     * Adds or replaces connection $id. A blank key keeps the one saved; a key typed replaces an environment variable named
     * before, and the other way round. Returns why it cannot be saved, or null.
     * @param array<string, mixed> $c adapter, label, key, key_env, base_url, options
     */
    public function put(string $id, array $c): ?string
    {
        if (!Connection::validId($id)) { return 'Give the connection a name of lower-case letters, digits and dashes.'; }
        $adapter = (string) ($c['adapter'] ?? '');
        if (!Adapters::exists($adapter)) { return 'Choose a provider ScourJet supports.'; }
        $all = $this->connections();
        $was = (array) ($all[$id] ?? []);
        if ($was !== [] && ($was['adapter'] ?? '') !== $adapter) { return 'A connection named ' . $id . ' exists already, for another provider.'; }
        $row = ['adapter' => $adapter] + array_filter(['label' => trim((string) ($c['label'] ?? ($was['label'] ?? ''))),
            'base_url' => rtrim(trim((string) ($c['base_url'] ?? ($was['base_url'] ?? ''))), '/')], static fn(string $v): bool => $v !== '');
        $key = trim((string) ($c['key'] ?? ''));
        $keyEnv = trim((string) ($c['key_env'] ?? ''));
        if ($key !== '') { $row['key'] = $key; }
        elseif ($keyEnv !== '') { $row['key_env'] = $keyEnv; }
        else { $row += array_intersect_key($was, ['key' => 1, 'key_env' => 1]); }
        $options = is_array($c['options'] ?? null) ? array_filter($c['options'], static fn($v): bool => $v !== '' && $v !== null && $v !== []) : (array) ($was['options'] ?? []);
        if ($options !== []) { $row['options'] = $options; }
        $conn = Connection::fromArray($id, $row, getenv() ?: []);
        if ($conn === null) { return 'That connection cannot be used.'; }
        if (($p = $conn->problem()) !== null && !($key === '' && $keyEnv !== '')) { return $p; }
        $all[$id] = $row;
        $this->saveConnections($all);
        return null;
    }

    /** Removes connection $id, and it from every role. */
    public function remove(string $id): void
    {
        $all = $this->connections();
        unset($all[$id]);
        $roles = $this->savedRoles();
        foreach ($roles as $role => $list) {
            $roles[$role] = array_values(array_filter((array) $list, static fn($e): bool => (is_array($e) ? ($e['connection'] ?? '') : $e) !== $id));
        }
        $this->store->save($this->workspace, ['connections' => null, 'roles' => null]);
        $this->store->save($this->workspace, ['connections' => $all] + ($roles !== [] ? ['roles' => $roles] : []));
    }

    /**
     * Saves the roles' ordered lists: data roles as connection ids, AI roles as {connection, model}. An entry its connection
     * cannot hold, or a connection that does not exist, is left out. A role left empty stays empty (the person removed it).
     * @param array<string, mixed> $roles role => list
     */
    public function saveRoles(array $roles): void
    {
        $all = $this->connections();
        $out = [];
        foreach (Adapters::ROLES as $role) {
            $list = [];
            foreach ((array) ($roles[$role] ?? []) as $e) {
                $id = is_array($e) ? trim((string) ($e['connection'] ?? '')) : trim((string) $e);
                if ($id === '' || !isset($all[$id]) || !Adapters::serves((string) $all[$id]['adapter'], $role)) { continue; }
                $entry = in_array($role, Adapters::AI_ROLES, true) ? ['connection' => $id, 'model' => is_array($e) ? trim((string) ($e['model'] ?? '')) : ''] : $id;
                if (!in_array($entry, $list, true)) { $list[] = $entry; }
            }
            $out[$role] = $list;
        }
        $this->store->save($this->workspace, ['roles' => null]);
        $this->store->save($this->workspace, ['connections' => $all, 'roles' => $out]);
    }

    /** @return array<string, mixed> the roles Settings saved ([] for none: the defaults) */
    public function savedRoles(): array
    {
        $r = $this->store->stored($this->workspace)['roles'] ?? null;
        return is_array($r) ? $r : [];
    }

    /** @param array<string, array<string, mixed>> $all */
    private function saveConnections(array $all): void
    {
        $this->store->save($this->workspace, ['connections' => null]);
        $this->store->save($this->workspace, ['connections' => $all]);
    }
}
