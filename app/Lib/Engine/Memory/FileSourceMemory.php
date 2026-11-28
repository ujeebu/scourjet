<?php

declare(strict_types=1);

namespace App\Lib\Engine\Memory;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Knowledge\KnowledgeScope;
use App\Lib\Harvester\Knowledge\ToolCatalog;

/**
 * The source memory in a JSON file beside the workspace's other knowledge (the launch store of source-selection 8; the
 * PostgreSQL source map, PgSourceMap, takes over where a database is configured and the parked source_map_db is on:
 * SourceMap): kind => "place|language" => family => numbers. A family's numbers are summed over runs (SourceNumbers):
 * steps, cost (credits, AI at the person's price included), kept rows, their value (each row by the share of the
 * request's wanted columns it fills: Engine\Run\RowValue), pages, settled and paid actions, how often and when it was
 * left, and its judged sample rows (source_samples). Kept rows are the rows v1's page pipeline kept (its validators, the
 * on-page checks and the kind check); precision per source comes from judged samples and the person's marks. An entry
 * written before values were kept counts each of its rows action.default_fill.
 */
final class FileSourceMemory implements SourceMemory, MemorySnapshots
{
    public const FILE = 'source-memory.json';

    /** @param ?\Closure(Dataset): ?string $kindOf the kind key of a search (ToolCatalog::kindOf when null) */
    public function __construct(
        private readonly string $storageDir,
        private readonly ?bool $hosted = null,
        private readonly ?\Closure $kindOf = null,
    ) {}

    public function familyPriors(Dataset $d): array
    {
        $kind = $this->kind($d);
        if ($kind === null) { return []; }
        return SourceNumbers::priors((array) ($this->load($d)[$kind] ?? []), self::scope($d));
    }

    public function lines(Dataset $d, int $max = 12): array
    {
        $kind = $this->kind($d);
        if ($kind === null) { return []; }
        return SourceNumbers::lines((array) ($this->load($d)[$kind] ?? []), self::scope($d), $max);
    }

    public function record(Dataset $d, array $trace): void
    {
        $kind = $this->kind($d);
        $families = array_values(array_filter((array) ($trace['families'] ?? []), 'is_array'));
        if ($kind === null || $families === []) { return; }
        $samples = SourceNumbers::samplesOf($trace);
        $file = $this->file($d);
        @mkdir(dirname($file), 0775, true);
        $h = fopen($file, 'c+');
        if ($h === false) { throw new \RuntimeException("cannot open $file"); }
        try {
            flock($h, LOCK_EX);
            $data = json_decode((string) stream_get_contents($h), true);
            $data = is_array($data) ? $data : [];
            $scope = self::scope($d);
            $today = gmdate('Y-m-d', Clock::now());
            foreach ($families as $f) {
                $fam = (string) ($f['family'] ?? '');
                if ($fam === '' || (int) ($f['steps'] ?? 0) === 0) { continue; }
                $data[$kind][$scope][$fam] = SourceNumbers::added((array) ($data[$kind][$scope][$fam] ?? []), $f, $today, $samples[$fam] ?? null);
            }
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            fflush($h);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** The file of the search's workspace (hosted), else the install's. */
    public function file(Dataset $d): string
    {
        $base = rtrim($this->storageDir, '/') . '/knowledge';
        return ($this->hosted ?? \App\Lib\Account\Edition::isHosted())
            ? $base . '/workspaces/' . KnowledgeScope::dirName($d->workspaceId) . '/' . self::FILE
            : $base . '/' . self::FILE;
    }

    /**
     * What a replay needs to read the memory as this pass read it: the file's place under the storage and its content (null:
     * no memory yet). A replay writes it back with restore().
     *
     * @return ?array{file: string, data: array<string, mixed>}
     */
    public function snapshot(Dataset $d): ?array
    {
        $data = $this->load($d);
        if ($data === []) { return null; }
        return ['file' => $this->relativeFile($d), 'data' => $data];
    }

    /** The file's place under the storage (knowledge/...): where a snapshot of the search's memory is written back. */
    public function relativeFile(Dataset $d): string
    {
        return substr($this->file($d), strlen(rtrim($this->storageDir, '/')) + 1);
    }

    /** A snapshot written back under $storageDir (a replay's storage). @param array{file: string, data: array<string, mixed>} $snapshot */
    public static function restore(string $storageDir, array $snapshot): void
    {
        $rel = (string) $snapshot['file'];
        if (str_contains($rel, '..') || !str_starts_with($rel, 'knowledge/') || !str_ends_with($rel, '/' . self::FILE)) { return; }
        $file = rtrim($storageDir, '/') . '/' . $rel;
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, (string) json_encode($snapshot['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** @return array<string, mixed> the file's content, read under a shared lock (a pass end may be writing it) */
    private function load(Dataset $d): array
    {
        $file = $this->file($d);
        if (!is_file($file)) { return []; }
        $h = fopen($file, 'r');
        if ($h === false) { return []; }
        try {
            flock($h, LOCK_SH);
            $data = json_decode((string) stream_get_contents($h), true);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        return is_array($data) ? $data : [];
    }

    /** The kind key of a search (its own rule, else the catalog's), null when it has none. */
    public function kind(Dataset $d): ?string
    {
        if ($this->kindOf !== null) { return ($this->kindOf)($d); }
        return ToolCatalog::installed()->kindOf($d->sources, $d->schema);
    }

    /** "place|language" of a search: its first search place and its search language, lower case. */
    public static function scope(Dataset $d): string
    {
        $s = $d->sources;
        $place = $s['serp_location'] ?? $s['location'] ?? '';
        $place = is_array($place) ? (string) (reset($place) ?: '') : (string) (is_scalar($place) ? $place : '');
        $lang = $s['serp_lang'] ?? $s['request_language'] ?? '';
        $lang = is_array($lang) ? (string) (reset($lang) ?: '') : (string) (is_scalar($lang) ? $lang : '');
        return mb_strtolower(trim($place)) . '|' . strtolower(trim($lang));
    }
}
