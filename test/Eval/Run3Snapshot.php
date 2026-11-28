<?php
namespace App\Test\Eval;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FileRowRepository};

/**
 * Run 3 (the Morocco dentists search, dataset 1f4cea5d9bf73617) frozen for the regression suite:
 * a copy of what the run left in the storage, taken once into the git-ignored benchmarks folder
 * (storage/benchmarks/scourjet-run3/snapshot), so the suite measures against the same run every
 * time even when the live storage moves on. Taking it only reads storage/scourjet.
 *
 * Every check works on a fresh /tmp copy of the snapshot (copyTo()), never on the snapshot itself.
 *
 * What it holds: the dataset, its rows, its plan, its frontier, its saved pages, its passes and
 * their events, their LLM recordings when they have one (run 3 has none), and the synced site
 * knowledge (knowledge/ujeebu).
 */
final class Run3Snapshot
{
    public const DATASET = '1f4cea5d9bf73617';
    public const RUNS = ['cee533914a84b429', '75d0e32302047abc', '794067c580ac650d'];

    public function __construct(private readonly string $dir) {}

    /** The snapshot under $benchDir (storage/benchmarks/scourjet-run3), taken from $liveStorage first if missing. */
    public static function ensure(string $benchDir, string $liveStorage): self
    {
        $dir = rtrim($benchDir, '/') . '/snapshot';
        if (is_file("$dir/scourjet/datasets/" . self::DATASET . '.json')) {
            return new self($dir);
        }
        if (!is_file("$liveStorage/datasets/" . self::DATASET . '.json')) {
            throw new \RuntimeException("no run-3 snapshot in $dir, and $liveStorage has no dataset " . self::DATASET . ' to take one from');
        }
        $tmp = "$dir.tmp-" . getmypid();
        PublicSets::removeTree($tmp);
        $id = self::DATASET;
        $paths = ["datasets/$id.json", "rows/$id", "plans/$id", "frontier/$id.json", "cache/$id", 'knowledge/ujeebu'];
        foreach (self::RUNS as $run) { array_push($paths, "runs/$run.json", "events/$run.events.jsonl", "llm-log/$id/$run.jsonl.gz"); }
        foreach ($paths as $p) {
            if (!file_exists("$liveStorage/$p")) { continue; }
            @mkdir(dirname("$tmp/scourjet/$p"), 0777, true);
            self::copy("$liveStorage/$p", "$tmp/scourjet/$p");
        }
        file_put_contents("$tmp/TAKEN", gmdate('Y-m-d\TH:i:s\Z') . " from $liveStorage\n");
        rename($tmp, $dir);
        return new self($dir);
    }

    /** A fresh copy under $tmp; its storage folder (…/scourjet). */
    public function copyTo(string $tmp): string
    {
        PublicSets::removeTree($tmp);
        @mkdir($tmp, 0777, true);
        self::copy("{$this->dir}/scourjet", "$tmp/scourjet");
        return "$tmp/scourjet";
    }

    public function taken(): string
    {
        return trim((string) @file_get_contents("{$this->dir}/TAKEN"));
    }

    public static function dataset(string $storage): Dataset
    {
        $ds = (new FileDatasetRepository("$storage/datasets"))->find(self::DATASET);
        if ($ds === null) { throw new \RuntimeException("no dataset " . self::DATASET . " in $storage"); }
        return $ds;
    }

    /** @return list<DatasetRow> every stored row, cut ones included */
    public static function rows(string $storage): array
    {
        return (new FileRowRepository("$storage/rows"))->forDataset(self::DATASET);
    }

    private static function copy(string $from, string $to): void
    {
        exec('cp -a ' . escapeshellarg($from) . ' ' . escapeshellarg($to), $out, $code);
        if ($code !== 0) { throw new \RuntimeException("could not copy $from to $to"); }
    }
}
