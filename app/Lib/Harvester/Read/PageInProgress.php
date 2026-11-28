<?php
namespace App\Lib\Harvester\Read;

/**
 * The page this process is working on now (the innermost one: a detail page read while a listing
 * page is processed), so a worker that dies on a page can say which one (the run worker's
 * shutdown handler), and the pages that already ran a worker out of memory in this search
 * (the frontier's `crashed`, set per pass): such a page is read in a light mode the first time
 * (its text cut to LIGHT_TEXT_BYTES, its scripts left out), and skipped once it did it twice. A
 * host that did it on HOST_LIGHT_AFTER pages or more is read light everywhere.
 */
final class PageInProgress
{
    /** A page that ran a worker out of memory this many times is not read again. */
    public const SKIP_AFTER = 2;
    /** A host whose pages ran a worker out of memory this many times is read light on every page. */
    public const HOST_LIGHT_AFTER = 2;
    /** The text a page read in the light mode is cut to. */
    public const LIGHT_TEXT_BYTES = 256_000;

    /** The page step under way (a listing page read and its rows handed over), null between steps. */
    private static ?string $step = null;
    /** @var list<string> the pages being worked on inside it (a read, a detail page), outermost first */
    private static array $stack = [];
    /** @var array<string, int> page => times it ran a worker out of memory */
    private static array $pages = [];
    /** @var array<string, int> bare host => times its pages ran a worker out of memory */
    private static array $hosts = [];

    /** @param array<string, int> $crashed page => times it ran a worker out of memory (Frontier::crashedPages) */
    public static function useCrashed(array $crashed): void
    {
        self::$pages = [];
        self::$hosts = [];
        foreach ($crashed as $url => $n) {
            $url = (string) $url;
            $n = (int) $n;
            if ($url === '' || $n <= 0) { continue; }
            self::$pages[self::key($url)] = $n;
            $host = self::host($url);
            if ($host !== '') { self::$hosts[$host] = (self::$hosts[$host] ?? 0) + $n; }
        }
    }

    /**
     * A new page step starts on $url (null: the walk is over): what was worked out for the
     * previous step's pages is let go (Traceability's and PageLayout's memos).
     */
    public static function step(?string $url): void
    {
        self::$step = $url;
        Traceability::forget();
        \App\Lib\Harvester\Attribution\PageLayout::forget();
    }

    public static function enter(string $url): void
    {
        self::$stack[] = $url;
    }

    public static function leave(): void
    {
        array_pop(self::$stack);
    }

    /** The innermost page being worked on (null: none). */
    public static function current(): ?string
    {
        $top = end(self::$stack);
        if ($top !== false && $top !== '') { return $top; }
        return self::$step === '' ? null : self::$step;
    }

    /** True for a page not to read again: it ran a worker out of memory SKIP_AFTER times. */
    public static function skip(string $url): bool
    {
        return (self::$pages[self::key($url)] ?? 0) >= self::SKIP_AFTER;
    }

    /** True while the page being worked on is read in the light mode. */
    public static function light(): bool
    {
        $url = self::current();
        if ($url === null) { return false; }
        return isset(self::$pages[self::key($url)]) || (self::$hosts[self::host($url)] ?? 0) >= self::HOST_LIGHT_AFTER;
    }

    /** The text a page may be read to: $normal, or LIGHT_TEXT_BYTES in the light mode. */
    public static function textCap(int $normal): int
    {
        return self::light() ? min($normal, self::LIGHT_TEXT_BYTES) : $normal;
    }

    /** Forget the pages and the stack (tests, a new pass in the same process). */
    public static function reset(): void
    {
        self::$stack = [];
        self::$step = null;
        self::$pages = [];
        self::$hosts = [];
    }

    public static function host(string $url): string
    {
        $h = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    /** A page's address as it is compared: no fragment, no trailing slash. */
    private static function key(string $url): string
    {
        $url = trim($url);
        $hash = strpos($url, '#');
        if ($hash !== false) { $url = substr($url, 0, $hash); }
        return rtrim($url, '/');
    }
}
