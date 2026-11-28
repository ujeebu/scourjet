<?php
namespace App\Lib\Settings;

use App\Lib\Net\OutboundUrl;

/**
 * One named connection of the install to a provider (Settings' Providers tab, the setup's key step): its adapter
 * (Adapters: ujeebu, serper, builtin, anthropic, openai, compatible), its base address, one credential (a key saved in
 * Settings, or the name of the environment variable that holds it) and its options. Several connections of one provider
 * may exist (two OpenAI-compatible endpoints, two Ujeebu accounts), each with its own credential; the roles name
 * connections (Routing), never copy their keys.
 *
 * Options: for an OpenAI-compatible endpoint, `rates` (US dollars per million input and output tokens: the only way its
 * calls are priced; none, its dollars stay unknown) and `json` (`schema`, the default: the answer's JSON schema sent as
 * response_format; `object`: JSON mode, the schema in the instructions, for a server that takes no schema).
 */
final class Connection
{
    /** @param array<string, mixed> $options */
    public function __construct(
        public readonly string $id,
        public readonly string $adapter,
        public readonly string $label,
        public readonly string $baseUrl,
        public readonly string $key,
        public readonly string $keyEnv,
        public readonly array $options = [],
    ) {}

    /** A connection id: lower-case letters, digits and dashes, 1 to 32. */
    public static function validId(string $id): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', $id) === 1;
    }

    /**
     * The name of an environment variable a connection may read its key from: capital letters, digits and underscores,
     * ending in _KEY or _TOKEN (so a connection never sends another of the install's variables, a database password, to
     * its address).
     */
    public static function validKeyEnv(string $name): bool
    {
        return preg_match('/^[A-Z][A-Z0-9_]{0,62}_(KEY|TOKEN)$/', $name) === 1;
    }

    /**
     * A connection as Settings keep it, its key read from the environment when it names a variable ($env). Null for one
     * ScourJet cannot drive (an adapter it does not ship, an id it does not take).
     * @param array<string, mixed> $c @param array<string, string> $env
     */
    public static function fromArray(string $id, array $c, array $env): ?self
    {
        $adapter = strtolower(trim((string) ($c['adapter'] ?? '')));
        if (!self::validId($id) || !Adapters::exists($adapter)) { return null; }
        $keyEnv = trim((string) ($c['key_env'] ?? ''));
        if (!self::validKeyEnv($keyEnv)) { $keyEnv = ''; }
        $key = trim((string) ($c['key'] ?? ''));
        if ($key === '' && $keyEnv !== '') { $key = trim((string) ($env[$keyEnv] ?? '')); }
        $base = rtrim(trim((string) ($c['base_url'] ?? '')), '/');
        return new self($id, $adapter, trim((string) ($c['label'] ?? '')) ?: Adapters::label($adapter), $base, $key, $keyEnv,
            is_array($c['options'] ?? null) ? $c['options'] : []);
    }

    /** @return array<string, mixed> as Settings keep it (the key only when saved there) */
    public function toArray(): array
    {
        return array_filter(['adapter' => $this->adapter, 'label' => $this->label, 'base_url' => $this->baseUrl,
            'key' => $this->keyEnv === '' ? $this->key : '', 'key_env' => $this->keyEnv, 'options' => $this->options], static fn($v): bool => $v !== '' && $v !== []);
    }

    /** Whether it can be used: a key when its adapter needs one, an address when it has none of its own. */
    public function usable(): bool
    {
        if (Adapters::key($this->adapter) === 'required' && $this->key === '') { return false; }
        return $this->address() !== '';
    }

    /** What it lacks to be used, in a sentence, or null. */
    public function problem(): ?string
    {
        if (Adapters::key($this->adapter) === 'required' && $this->key === '') {
            return $this->keyEnv !== '' ? $this->label . ': ' . $this->keyEnv . ' is not set.' : $this->label . ': add its key.';
        }
        if ($this->address() === '') { return $this->label . ': add its address.'; }
        return null;
    }

    /** The API address it calls: its own, else the adapter's ('' for the built-in fetcher, which reads the sites). */
    public function address(): string
    {
        if ($this->adapter === 'builtin') { return 'builtin'; }
        return $this->baseUrl !== '' ? $this->baseUrl : rtrim((string) (Adapters::of($this->adapter)['base_url'] ?? ''), '/');
    }

    /** The variable a process of the install finds its key in (the one it names, else one made for it: SelfHostedBoot exports it). */
    public function envName(): string
    {
        return $this->keyEnv !== '' ? $this->keyEnv : 'SJ_CONN_' . strtoupper(str_replace('-', '_', $this->id)) . '_KEY';
    }

    /**
     * Whether it runs on the person's own machine or network: the built-in fetcher, and an AI endpoint at a private or
     * loopback address. A local AI's calls never fall back to a cloud connection (Routing).
     */
    public function isLocal(): bool
    {
        if ($this->adapter === 'builtin') { return true; }
        if ($this->adapter !== 'compatible') { return false; }
        $host = strtolower(trim((string) parse_url($this->address(), PHP_URL_HOST), '[]'));
        if ($host === '' ) { return false; }
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.lan') || !str_contains($host, '.')) { return true; }
        return filter_var($host, FILTER_VALIDATE_IP) !== false && !OutboundUrl::isPublic($host);
    }

    /** Its rates, US dollars per million [input, output] tokens, when set (an OpenAI-compatible endpoint's), else null. @return array{0: float, 1: float}|null */
    public function rates(): ?array
    {
        $r = $this->options['rates'] ?? null;
        if (!is_array($r) || !is_numeric($r['input'] ?? null) || !is_numeric($r['output'] ?? null)) { return null; }
        return [max(0.0, (float) $r['input']), max(0.0, (float) $r['output'])];
    }

    /** How a structured answer is asked of an OpenAI-compatible endpoint: 'schema' (response_format json_schema) or 'object'. */
    public function jsonMode(): string
    {
        return ($this->options['json'] ?? 'schema') === 'object' ? 'object' : 'schema';
    }

    /** A short preview of its key (first and last characters), '' for none. */
    public function keyPreview(): string
    {
        $k = $this->key;
        if ($k === '') { return ''; }
        if ($this->keyEnv !== '') { return '$' . $this->keyEnv; }
        return strlen($k) <= 8 ? substr($k, 0, 2) . str_repeat('•', max(3, strlen($k) - 2)) : substr($k, 0, 4) . '…' . substr($k, -4);
    }
}
