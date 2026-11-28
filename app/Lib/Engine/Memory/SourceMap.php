<?php

declare(strict_types=1);

namespace App\Lib\Engine\Memory;

use App\Lib\Engine\Store\Db;
use App\Lib\Engine\Store\Schema;
use App\Lib\Harvester\Domain\Dataset;
use PDO;

/**
 * Where v2's source memory is kept, chosen at each use: the PostgreSQL source map (PgSourceMap) when the parked
 * source_map_db is on and a database is configured (Db::configured: the environment's or the settings file's connection;
 * production has none today), else today's file memory (FileSourceMemory). The file memory too in a replay (it starts
 * from the memory its run read, written back as a file: CompositeSourceMemory::restore), and for the rest of the process
 * once the database failed to open or to answer (said once in the PHP log): a search never stops for its memory.
 */
final class SourceMap implements SourceMemory, MemorySnapshots
{
    /** The parked switch (app/Config/parked.json). */
    public const SWITCH = 'source_map_db';

    private ?PgSourceMap $pg = null;
    private bool $failed = false;

    /**
     * @param \Closure(): ?PDO $connect the database, migrated (null: none is configured); it may throw
     * @param ?\Closure(): bool $replaying whether a replay runs (ActiveLlmTape holds an LlmReplay when null)
     */
    public function __construct(
        private readonly FileSourceMemory $file,
        private readonly \Closure $connect,
        private readonly ?bool $hosted = null,
        private readonly ?\Closure $replaying = null,
    ) {}

    /**
     * The install's: the file memory of $storageDir, and the engine's database when one is configured.
     *
     * @param array<string, mixed>|null $env the environment whose connection settings say whether one is (null: the process's
     *        and the settings file)
     */
    public static function inStorage(string $storageDir, ?bool $hosted = null, ?array $env = null): self
    {
        return new self(new FileSourceMemory($storageDir, $hosted), static function () use ($env): ?PDO {
            if (!Db::configured($env)) { return null; }
            $db = Db::ensure(Db::databaseName());
            Schema::migrate($db);
            return $db;
        }, $hosted);
    }

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /** The store a use reads and writes now: the map, or the file memory (see the class). */
    public function store(): SourceMemory&MemorySnapshots
    {
        if (!self::on() || $this->failed || $this->replaying()) { return $this->file; }
        if ($this->pg === null) {
            try {
                $db = ($this->connect)();
            } catch (\Throwable $e) {
                return $this->fail($e);
            }
            if ($db === null) { return $this->file; }
            $this->pg = new PgSourceMap($db, $this->file, $this->hosted);
        }
        return $this->pg;
    }

    public function familyPriors(Dataset $d): array
    {
        return $this->guarded(fn(SourceMemory&MemorySnapshots $m): array => $m->familyPriors($d));
    }

    public function lines(Dataset $d, int $max = 12): array
    {
        return $this->guarded(fn(SourceMemory&MemorySnapshots $m): array => $m->lines($d, $max));
    }

    public function record(Dataset $d, array $trace): void
    {
        $this->guarded(function (SourceMemory&MemorySnapshots $m) use ($d, $trace): array {
            $m->record($d, $trace);
            return [];
        });
    }

    public function snapshot(Dataset $d): ?array
    {
        $out = $this->guarded(fn(SourceMemory&MemorySnapshots $m): array => ['s' => $m->snapshot($d)]);
        return $out['s'] ?? null;
    }

    /**
     * $use on the store of now; a database that fails answers no more in this process: $use runs again on the file memory.
     *
     * @param \Closure(SourceMemory&MemorySnapshots): array<mixed> $use
     * @return array<mixed>
     */
    private function guarded(\Closure $use): array
    {
        $store = $this->store();
        try {
            return $use($store);
        } catch (\PDOException $e) {
            if ($store === $this->file) { throw $e; }
            return $use($this->fail($e));
        }
    }

    private function fail(\Throwable $e): FileSourceMemory
    {
        if (!$this->failed) {
            $why = $e instanceof \PDOException ? 'the database did not answer' : 'the database could not be opened';
            error_log('SJ source map: ' . $why . ' (' . $e::class . '); the file memory is used for the rest of this process');
        }
        $this->failed = true;
        $this->pg = null;
        return $this->file;
    }

    private function replaying(): bool
    {
        if ($this->replaying !== null) { return ($this->replaying)(); }
        return \App\Lib\Harvester\Llm\ActiveLlmTape::get() instanceof \App\Lib\Harvester\Llm\ReplayTape;
    }
}
