<?php
namespace App\Lib\Harvester;

/**
 * Web search engines. They are searched through the SERP provider and are never a site of their
 * own: never planned as a site search. The list is data: app/Config/search_engine_hosts.json. An
 * entry matches its host and that host with "www." only — other subdomains are other sites (an
 * app store, say, with a site search of its own); an entry "name.*" matches the name under any
 * top-level domain.
 */
final class SearchEngineHosts
{
    /** @var list<string>|null */
    private static ?array $hosts = null;

    /** @return list<string> lowercase entries; [] when the file is missing or unreadable */
    public static function all(): array
    {
        if (self::$hosts === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/Config/search_engine_hosts.json'), true);
            $list = is_array($json['hosts'] ?? null) ? $json['hosts'] : [];
            if ($list === []) {
                error_log('SJ: app/Config/search_engine_hosts.json missing or empty; search engines are not recognised');
            }
            self::$hosts = array_values(array_unique(array_map(static fn($h) => ltrim(strtolower(trim((string) $h)), '.'), $list)));
        }
        return self::$hosts;
    }

    /** True when the host (or URL) is a listed search engine. */
    public static function contains(string $hostOrUrl): bool
    {
        $host = strtolower(trim($hostOrUrl));
        if (str_contains($host, '/')) {
            $host = strtolower((string) (parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $host) ? $host : 'https://' . $host, PHP_URL_HOST) ?: ''));
        }
        $host = (string) preg_replace('/^www\./', '', rtrim($host, '.'));
        if ($host === '') {
            return false;
        }
        foreach (self::all() as $d) {
            if (str_ends_with($d, '.*')) {
                // name.* : the name followed by a top-level domain of one or two labels.
                $name = preg_quote(substr($d, 0, -2), '/');
                if (preg_match('/^' . $name . '\.[a-z]{2,}(\.[a-z]{2})?$/', $host) === 1) {
                    return true;
                }
            } elseif ($host === $d) {
                return true;
            }
        }
        return false;
    }
}
