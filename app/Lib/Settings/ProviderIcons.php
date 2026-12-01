<?php
namespace App\Lib\Settings;

/**
 * A provider's icon, for the places that list or offer providers (Settings, Providers and Routing; setup; a search's Setup
 * tab; Usage): an inline SVG of the adapter's mark (app/Static/img/providers/, sources and licences in SOURCES.md), or of
 * an endpoint preset's brand (provider_adapters.json: an OpenAI-compatible connection at a preset's address shows that
 * preset's), or the generic endpoint's for anything else. Drawn in currentColor at 16 to 20 px, hidden from assistive
 * technology: the provider's name is always written beside it, never replaced by it.
 */
final class ProviderIcons
{
    public const SIZE = 16;
    private const MIN = 16;
    private const MAX = 20;

    /** Each adapter's and each endpoint preset's icon file (a preset by its name in lower case, letters and digits only). */
    public const FILES = [
        'ujeebu' => 'ujeebu', 'serper' => 'search', 'serpapi' => 'listsearch', 'scrapingbee' => 'hexagon', 'zenrows' => 'rows', 'zyte' => 'braces',
        'scraperapi' => 'code', 'firecrawl' => 'flame', 'brightdata' => 'sun', 'builtin' => 'globe', 'anthropic' => 'anthropic', 'openai' => 'openai', 'compatible' => 'plug',
        'ollama' => 'ollama', 'lmstudio' => 'lmstudio', 'vllm' => 'vllm', 'openrouter' => 'openrouter', 'groq' => 'groq', 'mistral' => 'mistral',
        'together' => 'together', 'gemini' => 'gemini',
    ];
    /** The generic endpoint's icon: an OpenAI-compatible endpoint of no known brand, and any provider without an icon. */
    private const FALLBACK = 'plug';
    /** The root attributes an icon file keeps (how it is drawn); the rest are set here. */
    private const KEEP = ['viewBox', 'fill', 'fill-rule', 'clip-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin'];
    /** What an icon never holds: script, styles, event handlers, links, external or embedded resources. */
    private const UNSAFE = '~<\s*(script|style|image|foreignObject|use|a|iframe|object|embed)\b|\bon[a-z]+\s*=|href|xlink|url\s*\(|javascript:|data:|<!ENTITY|<!DOCTYPE~i';
    /** One machine, however it is named. */
    private const LOCAL = ['localhost', '127.0.0.1', '::1', '0.0.0.0'];

    /** @var array<string, array{attrs: string, body: string}|null> the files read, by name (null: unusable) */
    private static array $read = [];

    /** The icon of a connection's provider: its adapter's, or for an OpenAI-compatible endpoint the brand of the preset at its address. */
    public static function svg(string $adapter, string $baseUrl = '', int $size = self::SIZE): string
    {
        $key = $adapter;
        if ($adapter === 'compatible' && $baseUrl !== '') {
            $preset = self::presetAt($baseUrl);
            if ($preset !== '') { $key = self::presetKey($preset); }
        }
        return self::render(self::FILES[$key] ?? self::FALLBACK, $size);
    }

    /** The icon of an endpoint preset (provider_adapters.json, compatible.presets), by its name. */
    public static function preset(string $name, int $size = self::SIZE): string
    {
        return self::render(self::FILES[self::presetKey($name)] ?? self::FALLBACK, $size);
    }

    /** The preset whose address $baseUrl is (the same host and port; localhost and 127.0.0.1 alike), '' for none. */
    public static function presetAt(string $baseUrl): string
    {
        $at = self::hostPort($baseUrl);
        if ($at === '') { return ''; }
        foreach ((array) (Adapters::of('compatible')['presets'] ?? []) as $name => $url) {
            if (self::hostPort((string) $url) === $at) { return (string) $name; }
        }
        return '';
    }

    private static function presetKey(string $name): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $name));
    }

    /** "host:port" of an address ('' when it is not one), the port the scheme's when none is written. */
    private static function hostPort(string $url): string
    {
        $p = parse_url(trim($url));
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[]'));
        if (!is_array($p) || $host === '' || !in_array($p['scheme'] ?? '', ['http', 'https'], true)) { return ''; }
        $port = (int) ($p['port'] ?? ($p['scheme'] === 'https' ? 443 : 80));
        return (in_array($host, self::LOCAL, true) ? 'localhost' : $host) . ':' . $port;
    }

    private static function render(string $file, int $size): string
    {
        $icon = self::read($file) ?? ($file !== self::FALLBACK ? self::read(self::FALLBACK) : null);
        if ($icon === null) { return ''; }
        $px = max(self::MIN, min(self::MAX, $size));
        return '<svg class="pico" width="' . $px . '" height="' . $px . '"' . $icon['attrs'] . ' aria-hidden="true" focusable="false">' . $icon['body'] . '</svg>';
    }

    /** @return array{attrs: string, body: string}|null an icon file's drawing attributes and body; null when missing or unsafe */
    private static function read(string $file): ?array
    {
        if (array_key_exists($file, self::$read)) { return self::$read[$file]; }
        $raw = preg_match('/^[a-z0-9]+$/', $file) === 1 ? (string) @file_get_contents(dirname(__DIR__, 2) . '/Static/img/providers/' . $file . '.svg') : '';
        $icon = null;
        if ($raw !== '' && preg_match(self::UNSAFE, $raw) !== 1 && preg_match('~^\s*<svg\b([^>]*)>(.*)</svg>\s*$~s', $raw, $m) === 1 && !str_contains($m[2], '<svg')) {
            preg_match_all('~\s([a-zA-Z-]+)="([^"]*)"~', $m[1], $a, PREG_SET_ORDER);
            $attrs = '';
            $fill = false;
            foreach ($a as [, $name, $value]) {
                if (in_array($name, self::KEEP, true)) { $attrs .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"'; $fill = $fill || $name === 'fill'; }
            }
            $body = trim((string) preg_replace('~<title\b[^>]*>.*?</title>~s', '', $m[2]));
            if (str_contains($attrs, 'viewBox=') && $body !== '') {
                $icon = ['attrs' => $attrs . ($fill ? '' : ' fill="currentColor"'), 'body' => $body];
            }
        }
        return self::$read[$file] = $icon;
    }
}
