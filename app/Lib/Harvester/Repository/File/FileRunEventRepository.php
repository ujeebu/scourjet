<?php
namespace App\Lib\Harvester\Repository\File;

use App\Lib\Harvester\Domain\RunEvent;
use App\Lib\Harvester\Repository\RunEventRepository;

final class FileRunEventRepository implements RunEventRepository
{
    public function __construct(private readonly string $baseDir)
    {
        if (!is_dir($this->baseDir)) { mkdir($this->baseDir, 0777, true); }
    }

    public function append(RunEvent $e): void
    {
        $f = $this->baseDir . '/' . $e->runId . '.events.jsonl';
        // One whole line per locked append; forRun skips a torn (undecodable) line.
        file_put_contents($f, json_encode($e->toArray()) . "\n", FILE_APPEND | LOCK_EX);
    }

    public function forRun(string $runId, int $sinceSeq = 0): array
    {
        $f = $this->baseDir . '/' . $runId . '.events.jsonl';
        if (!is_file($f)) { return []; }

        $out = [];
        $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) { return []; }

        foreach ($lines as $line) {
            $data = json_decode($line, true);
            if (is_array($data) && isset($data['seq']) && $data['seq'] >= $sinceSeq) {
                $out[] = RunEvent::fromArray($data);
            }
        }
        return $out;
    }

    public function nextSeq(string $runId): int
    {
        $f = $this->baseDir . '/' . $runId . '.events.jsonl';
        if (!is_file($f)) { return 0; }

        $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        return $lines === false ? 0 : count($lines);
    }

    public function deleteForRun(string $runId): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $runId)) { return; }
        $f = $this->baseDir . '/' . $runId . '.events.jsonl';
        if (is_file($f)) { @unlink($f); }
    }
}
