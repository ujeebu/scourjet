<?php

declare(strict_types=1);

namespace App\Lib\Engine\Memory;

use App\Lib\Clock;
use App\Lib\Engine\Run\Family;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Knowledge\KnowledgeScope;
use PDO;

/**
 * The source map in PostgreSQL (spec 6.8: "the source map, keyed by (kind, place, language, source type, host)"; table
 * source_map, Store\Schema): the same numbers as the file memory (SourceNumbers), one row per scope, kind of row, place,
 * language and family of sources, shared by every search of the scope across runs. The scope is the file memory's: a
 * hosted workspace's own (KnowledgeScope::dirName), the install's ('') self-hosted; no customer's sources reach another's.
 * A pass's numbers are added in one transaction, each family's row locked while it is read and written, so two passes
 * ending at once add both.
 */
final class PgSourceMap implements SourceMemory, MemorySnapshots
{
    /** The numbers a row holds, by the file memory's names (SourceNumbers) => its column. */
    private const COLUMNS = ['runs' => 'runs', 'steps' => 'steps', 'pages' => 'pages', 'settled' => 'settled', 'paid' => 'paid', 'rows' => 'rows_kept',
        'value' => 'value', 'cost' => 'cost', 'judged' => 'judged', 'judged_wrong' => 'judged_wrong', 'left' => 'left_count', 'left_at' => 'left_at', 'at' => 'seen_at'];

    /**
     * @param FileSourceMemory $file the file memory of the same storage: the kind and scope of a search are read as it reads
     *        them, and a snapshot is in its form (a replay writes it back as a file)
     */
    public function __construct(
        private readonly PDO $db,
        private readonly FileSourceMemory $file,
        private readonly ?bool $hosted = null,
    ) {}

    public function familyPriors(Dataset $d): array
    {
        $kind = $this->file->kind($d);
        return $kind === null ? [] : SourceNumbers::priors($this->load($d, $kind), FileSourceMemory::scope($d));
    }

    public function lines(Dataset $d, int $max = 12): array
    {
        $kind = $this->file->kind($d);
        return $kind === null ? [] : SourceNumbers::lines($this->load($d, $kind), FileSourceMemory::scope($d), $max);
    }

    public function record(Dataset $d, array $trace): void
    {
        $kind = $this->file->kind($d);
        $families = array_values(array_filter((array) ($trace['families'] ?? []), static fn($f): bool => is_array($f) && (string) ($f['family'] ?? '') !== '' && (int) ($f['steps'] ?? 0) > 0));
        if ($kind === null || $families === []) { return; }
        $samples = SourceNumbers::samplesOf($trace);
        [$place, $lang] = array_pad(explode('|', FileSourceMemory::scope($d), 2), 2, '');
        $scope = $this->scopeOf($d);
        $today = gmdate('Y-m-d', Clock::now());
        $read = $this->db->prepare('SELECT * FROM source_map WHERE scope = ? AND kind = ? AND place = ? AND lang = ? AND family = ? FOR UPDATE');
        $cols = ['scope', 'kind', 'place', 'lang', 'family', 'source_type', 'host', ...array_values(self::COLUMNS), 'updated_at'];
        $set = implode(', ', array_map(static fn(string $c): string => "$c = EXCLUDED.$c", [...array_values(self::COLUMNS), 'source_type', 'host', 'updated_at']));
        $write = $this->db->prepare('INSERT INTO source_map (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')
            ON CONFLICT (scope, kind, place, lang, family) DO UPDATE SET ' . $set);
        $this->db->beginTransaction();
        try {
            foreach ($families as $f) {
                $fam = mb_substr((string) $f['family'], 0, 300);
                $read->execute([$scope, $kind, $place, $lang, $fam]);
                $row = $read->fetch();
                $n = SourceNumbers::added(is_array($row) ? self::numbers($row) : [], $f, $today, $samples[$fam] ?? null);
                $values = [];
                foreach (self::COLUMNS as $key => $col) { $values[] = $n[$key] ?? ($col === 'left_at' || $col === 'value' ? null : 0); }
                $write->execute([$scope, $kind, $place, $lang, $fam, Family::typeOfKey($fam), self::hostOf($fam), ...$values, Clock::now()]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }

    /**
     * The search's kind as the map holds it, in the file memory's form (FileSourceMemory::restore writes it back under a
     * replay's storage, at the file the search's memory would be in): null when it holds nothing.
     *
     * @return ?array{file: string, data: array<string, mixed>}
     */
    public function snapshot(Dataset $d): ?array
    {
        $kind = $this->file->kind($d);
        $data = $kind === null ? [] : $this->load($d, $kind);
        return $data === [] ? null : ['file' => $this->file->relativeFile($d), 'data' => [$kind => $data]];
    }

    /** @return array<string, array<string, array<string, mixed>>> "place|language" => family => numbers, for the search's scope and kind */
    private function load(Dataset $d, string $kind): array
    {
        $st = $this->db->prepare('SELECT * FROM source_map WHERE scope = ? AND kind = ? ORDER BY place, lang, family');
        $st->execute([$this->scopeOf($d), $kind]);
        $out = [];
        foreach ($st->fetchAll() as $row) {
            $out[$row['place'] . '|' . $row['lang']][(string) $row['family']] = self::numbers($row);
        }
        return $out;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> its numbers by the file memory's names; a value never measured is absent */
    private static function numbers(array $row): array
    {
        $n = [];
        foreach (self::COLUMNS as $key => $col) {
            $v = $row[$col] ?? null;
            if ($v === null) { continue; }
            $n[$key] = match ($key) {
                'value', 'cost' => (float) $v,
                'left_at', 'at' => (string) $v,
                default => (int) $v,
            };
        }
        if (($n['left'] ?? 0) === 0) { unset($n['left']); }
        if (($n['judged'] ?? 0) === 0) { unset($n['judged'], $n['judged_wrong']); }
        return $n;
    }

    /** The scope of a search: its workspace's knowledge folder name hosted, the install's ('') self-hosted. */
    private function scopeOf(Dataset $d): string
    {
        return ($this->hosted ?? \App\Lib\Account\Edition::isHosted()) ? KnowledgeScope::dirName($d->workspaceId) : '';
    }

    /** The host a family is of (a host's pages, a site's own search), '' for a search type or an answer engine. */
    private static function hostOf(string $family): string
    {
        return str_starts_with($family, 'page:') || str_starts_with($family, 'site:') ? mb_substr(substr($family, 5), 0, 255) : '';
    }
}
