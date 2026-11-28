<?php
namespace App\Lib\Harvester\Http;

final class HttpResponse
{
    /** @var array<string,string> */
    private array $headers;

    /** @param array<string,string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        array $headers = [],
    ) {
        $norm = [];
        foreach ($headers as $k => $v) {
            $norm[strtolower((string) $k)] = (string) $v;
        }
        $this->headers = $norm;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** @return array<mixed>|null */
    public function json(): ?array
    {
        $decoded = json_decode($this->body, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * The absolute address a redirect (301, 302, 303, 307, 308 with a Location) sends the request for
     * $from to, or null for any other answer. Any scheme is named: the caller decides what it follows.
     */
    public function redirectTo(string $from): ?string
    {
        $location = trim((string) $this->header('Location'));
        if ($location === '' || !in_array($this->status, [301, 302, 303, 307, 308], true)) {
            return null;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return $location;
        }
        $base = parse_url($from);
        if (!is_array($base) || !isset($base['scheme'], $base['host'])) {
            return null;
        }
        if (str_starts_with($location, '//')) {
            return $base['scheme'] . ':' . $location;
        }
        $origin = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
        $path = $base['path'] ?? '/';
        if (str_starts_with($location, '?')) {
            return $origin . $path . $location;
        }
        if (str_starts_with($location, '#')) {
            return $origin . $path . (isset($base['query']) ? '?' . $base['query'] : '');
        }
        $target = str_starts_with($location, '/') ? $location : substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
        return $origin . self::withoutDotSegments($target);
    }

    /** A path with its "." and ".." segments resolved (RFC 3986 5.2.4); its query, if any, kept as it is. */
    private static function withoutDotSegments(string $target): string
    {
        $cut = strcspn($target, '?#');
        $out = [];
        $segments = explode('/', substr($target, 0, $cut));
        foreach ($segments as $i => $seg) {
            if ($seg === '..') {
                if (count($out) > 1) { array_pop($out); }
            } elseif ($seg !== '.') {
                $out[] = $seg;
            }
            if (($seg === '.' || $seg === '..') && $i === count($segments) - 1) { $out[] = ''; }
        }
        $path = implode('/', $out);
        return ($path === '' || $path[0] !== '/' ? '/' . ltrim($path, '/') : $path) . substr($target, $cut);
    }
}
