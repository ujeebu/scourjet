<?php
namespace App\Lib\Harvester;

/**
 * Hosts that are never a source of structured rows (social networks, messaging, map apps, link
 * shorteners). The list is data: app/Config/non_source_hosts.json.
 */
final class NonSourceHosts
{
    /** @var list<string>|null */
    private static ?array $hosts = null;

    /** @return list<string> bare domains, lowercase; [] when the file is missing or unreadable */
    public static function all(): array
    {
        if (self::$hosts === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/Config/non_source_hosts.json'), true);
            $list = is_array($json['hosts'] ?? null) ? $json['hosts'] : [];
            if ($list === []) {
                error_log('SJ: app/Config/non_source_hosts.json missing or empty; no built-in host exclusions');
            }
            self::$hosts = array_values(array_unique(array_map(static fn($h) => ltrim(strtolower(trim((string) $h)), '.'), $list)));
        }
        return self::$hosts;
    }

    /** True when the host is one of the listed domains or a subdomain of one. */
    public static function contains(string $host): bool
    {
        $host = strtolower($host);
        foreach (self::all() as $d) {
            if ($host === $d || str_ends_with($host, '.' . $d)) {
                return true;
            }
        }
        return false;
    }
}
