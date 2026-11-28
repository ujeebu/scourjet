<?php
namespace App\Lib\Harvester\Discovery;

/**
 * A list of hosts (host => why, such as the knowledge backend's hosts a pass does not read) and the URLs on them: a URL
 * is on a listed host when its host, or a parent domain of it, is listed.
 */
final class ListedHosts
{
    /** The listed host a URL is on (the host itself or a parent domain of it), or null. @param array<string, string> $hosts */
    public static function match(array $hosts, string $url): ?string
    {
        if ($hosts === []) { return null; }
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        while ($host !== '' && str_contains($host, '.')) {
            if (isset($hosts[$host])) { return $host; }
            $host = substr($host, (int) strpos($host, '.') + 1);
        }
        return null;
    }
}
