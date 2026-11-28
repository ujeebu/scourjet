<?php

declare(strict_types=1);

namespace App\Lib\Engine\Integrity;

use RuntimeException;

/**
 * R8: hosts many unrelated entities share (social networks, link and map hosts, placeholders,
 * site builders, non-source hosts). They never identify an entity. Read from v1's config.
 */
final class SharedHosts
{
    private const OWN_WEBSITE = __DIR__ . '/../../../Config/own_website.json';
    private const NON_SOURCE = __DIR__ . '/../../../Config/non_source_hosts.json';

    /** @var list<string>|null hosts matched as themselves or any parent of the checked host */
    private static ?array $exact = null;
    /** @var list<string>|null entries ending with a dot: that name under any TLD */
    private static ?array $anyTld = null;

    public static function is(string $host): bool
    {
        self::load();
        $h = rtrim(strtolower(trim($host)), '.');
        if ($h === '') {
            return false;
        }
        foreach (self::$exact as $e) {
            if ($h === $e || str_ends_with($h, '.' . $e)) {
                return true;
            }
        }
        foreach (self::$anyTld as $e) {
            if (str_starts_with($h, $e) || str_contains($h, '.' . $e)) {
                return true;
            }
        }
        return false;
    }

    private static function load(): void
    {
        if (self::$exact !== null) {
            return;
        }
        $own = self::read(self::OWN_WEBSITE);
        $non = self::read(self::NON_SOURCE);
        $entries = [];
        foreach (['social_hosts', 'link_hosts', 'placeholder_hosts', 'site_builder_hosts'] as $k) {
            array_push($entries, ...self::strings($own[$k] ?? []));
        }
        array_push($entries, ...self::strings($non['hosts'] ?? []));
        $exact = [];
        $anyTld = [];
        foreach ($entries as $e) {
            $e = strtolower(trim($e));
            if ($e === '') {
                continue;
            }
            if (str_ends_with($e, '.')) {
                $anyTld[$e] = $e;
            } else {
                $exact[$e] = $e;
            }
        }
        self::$anyTld = array_values($anyTld);
        self::$exact = array_values($exact);
    }

    /** @return array<string, mixed> */
    private static function read(string $path): array
    {
        $raw = is_readable($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new RuntimeException("Shared hosts file missing or unreadable: $path");
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException("Shared hosts file is not valid JSON: $path");
        }
        return $data;
    }

    /** @return list<string> */
    private static function strings(mixed $v): array
    {
        return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    }
}
