<?php

declare(strict_types=1);

namespace App\Lib\Engine\Evidence;

/**
 * The texts a row's values are checked against, by source: a page's saved reads (every copy the search's page cache holds of
 * it, in any read mode: PageText), or a provider's record a row's values came from (ProviderRecord: keyed record:<url>, its
 * place or posting link). Nothing is fetched: a page the search did not keep has no text, and its values are not checked.
 * Each text is prepared for the value checks (ValueMatch::page) once, the last KEEP kept; a page whose saved copies changed
 * since (a copy the pass saved after the gate first read the page: a fill's full copy of it) is prepared again on refresh().
 */
final class EvidencePages
{
    /** The prefix of a provider record's key. */
    public const RECORD = 'record:';

    /** Prepared texts kept (a pass reads a page's rows one after another). */
    private const KEEP = 32;

    /** @var callable(string $url): list<string> */
    private $copies;

    /** @var array<string, string> record key => its text */
    private array $records = [];
    /** @var array<string, string> record key => its kind (ProviderRecord::MAPS, JOBS, SERP) */
    private array $kinds = [];

    /** @var array<string, ?array<string, mixed>> key => its prepared page (null: no text), oldest first */
    private array $prepared = [];

    /** @var array<string, string> a page's key => the hash of the saved copies its prepared text was made of */
    private array $made = [];

    /** @param callable(string $url): list<string> $copies every saved copy's body of a page (nothing fetched); [] when none */
    public function __construct(callable $copies)
    {
        $this->copies = $copies;
    }

    /** Pages of a page cache (Read\PageCache::copiesOf: any read mode, whatever this search's freshness), or none. */
    public static function ofCache(?\App\Lib\Harvester\Read\PageCache $cache): self
    {
        return new self(static fn(string $url): array => $cache === null ? [] : array_values(array_filter(array_map(
            static fn(array $c): string => is_string($c['body'] ?? null) ? $c['body'] : '', $cache->copiesOf($url)), static fn(string $b): bool => $b !== '')));
    }

    public static function recordKey(string $url): string
    {
        return self::RECORD . $url;
    }

    public static function isRecord(string $key): bool
    {
        return str_starts_with($key, self::RECORD);
    }

    /** The URL a key names (a page's, or a record's place or posting link). */
    public static function urlOf(string $key): string
    {
        return self::isRecord($key) ? substr($key, strlen(self::RECORD)) : $key;
    }

    /** A provider record a row's values came from, by its link. */
    public function record(string $url, string $text, string $kind = ''): void
    {
        if (trim($url) === '' || trim($text) === '') { return; }
        $key = self::recordKey($url);
        if ($kind !== '') { $this->kinds[$key] = $kind; }
        if (($this->records[$key] ?? null) !== $text) {
            $this->records[$key] = $text;
            unset($this->prepared[$key]);
        }
    }

    /** The kind of the provider record a key names ('record' when not known, '' for a page). */
    public function kindOf(string $key): string
    {
        return self::isRecord($key) ? ($this->kinds[$key] ?? 'record') : '';
    }

    /** Whether the key has a text to check against (a record known, or a page saved). */
    public function has(string $key): bool
    {
        return $this->page($key) !== null;
    }

    /** @return ?array<string, mixed> the key's text prepared (ValueMatch::page), null when there is none */
    public function page(string $key): ?array
    {
        if ($key === '') { return null; }
        if (array_key_exists($key, $this->prepared)) {
            $p = $this->prepared[$key];
            unset($this->prepared[$key]);
            return $this->prepared[$key] = $p;   // the most recent last
        }
        return $this->prepare($key, self::isRecord($key) ? [] : ($this->copies)(self::urlOf($key)));
    }

    /**
     * The pages among $keys whose saved copies changed since they were prepared, prepared again: a copy saved since (the full
     * copy a fill fetched after the row's first check, which keeps the dateline the filtered copy drops), or a page saved since
     * it had none. A record's text is told (record()), never looked up again.
     *
     * @param list<string> $keys
     * @return bool whether any of them changed
     */
    public function refresh(array $keys): bool
    {
        $changed = false;
        foreach (array_unique($keys) as $key) {
            if ($key === '' || self::isRecord($key) || !array_key_exists($key, $this->prepared)) { continue; }   // not prepared: read as it is when asked
            $bodies = ($this->copies)(self::urlOf($key));
            if (self::hashOf($bodies) === ($this->made[$key] ?? self::hashOf([]))) { continue; }
            unset($this->prepared[$key]);
            $this->prepare($key, $bodies);
            $changed = true;
        }
        return $changed;
    }

    /** @param list<string> $bodies the page's saved copies (none for a record) @return ?array<string, mixed> */
    private function prepare(string $key, array $bodies): ?array
    {
        $url = self::urlOf($key);
        if (self::isRecord($key)) {
            $text = $this->records[$key] ?? '';
        } else {
            $parts = [];
            foreach ($bodies as $body) {
                $t = PageText::of($body, $url);
                if ($t !== '') { $parts[] = $t; }
            }
            $text = implode("\n\n", array_unique($parts));
            $this->made[$key] = self::hashOf($bodies);
        }
        $page = trim($text) === '' ? null : ValueMatch::page($text, self::isRecord($key) ? '' : $url);
        $this->prepared[$key] = $page;
        if (count($this->prepared) > self::KEEP) { unset($this->made[(string) array_key_first($this->prepared)]); array_shift($this->prepared); }
        return $page;
    }

    /** @param list<string> $bodies */
    private static function hashOf(array $bodies): string
    {
        return hash('xxh128', count($bodies) . "\0" . implode("\0", $bodies));
    }
}
