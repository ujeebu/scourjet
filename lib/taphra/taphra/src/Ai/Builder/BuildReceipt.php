<?php
namespace Taphra\Ai\Builder;

use Symfony\Component\Process\Process;

/**
 * Records everything an ai:build session creates or modifies so it can be
 * undone with ai:rollback (or the in-session /rollback command).
 *
 * Stored as JSON in app/tmp/ai_builds/{id}.json.
 *
 * Schema:
 * {
 *   "id":               "20260328143200",
 *   "timestamp":        "2026-03-28T14:32:00+00:00",
 *   "description":      "a blog with posts and tags",
 *   "files_created":    ["app/Controllers/PostController.class.php", ...],
 *   "files_overwritten":[{"path":"app/Config/routes.yml","backup":"...original..."}],
 *   "files_patched":    [{"path":"app/Config/routes.yml","original":"...before..."}],
 *   "migrations_run":   ["20260328143200", ...]
 * }
 */
class BuildReceipt
{
    public string $id;
    public string $timestamp;
    public string $description;

    /** @var string[]  Paths of files created from scratch. */
    public array $filesCreated = [];

    /** @var array<array{path:string,backup:string}>  Overwritten files with original content. */
    public array $filesOverwritten = [];

    /** @var array<array{path:string,original:string}>  Patched files with pre-patch content. */
    public array $filesPatched = [];

    /** @var string[]  Migration IDs (numeric strings) that ran during this build. */
    public array $migrationsRun = [];

    // ── Factory ───────────────────────────────────────────────────────────────

    public static function begin(string $description): self
    {
        $r              = new self();
        $r->id          = date('YmdHis');
        $r->timestamp   = date(\DateTimeInterface::ATOM);
        $r->description = $description;
        return $r;
    }

    // ── Persistence ───────────────────────────────────────────────────────────

    public function save(string $projectRoot): void
    {
        $dir = $projectRoot . '/app/tmp/ai_builds';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        file_put_contents(
            $dir . '/' . $this->id . '.json',
            json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );
    }

    public static function loadLatest(string $projectRoot): ?self
    {
        $dir = $projectRoot . '/app/tmp/ai_builds';
        if (!is_dir($dir)) {
            return null;
        }

        $files = glob($dir . '/*.json');
        if (empty($files)) {
            return null;
        }

        rsort($files);  // newest ID first (timestamps sort lexically)
        return self::loadFile($files[0]);
    }

    public static function loadById(string $projectRoot, string $id): ?self
    {
        $path = $projectRoot . '/app/tmp/ai_builds/' . $id . '.json';
        return file_exists($path) ? self::loadFile($path) : null;
    }

    /** @return self[] sorted newest-first */
    public static function listAll(string $projectRoot): array
    {
        $dir = $projectRoot . '/app/tmp/ai_builds';
        if (!is_dir($dir)) {
            return [];
        }

        $files = glob($dir . '/*.json') ?: [];
        rsort($files);

        return array_filter(array_map([self::class, 'loadFile'], $files));
    }

    // ── Rollback ──────────────────────────────────────────────────────────────

    /**
     * Undo everything this receipt recorded.
     *
     * @param  string        $projectRoot
     * @param  callable|null $log  fn(string $message): void — progress callback
     * @return array{ok:bool, actions:string[], errors:string[]}
     */
    public function rollback(string $projectRoot, ?callable $log = null): array
    {
        $log     ??= fn() => null;
        $actions   = [];
        $errors    = [];

        // 1. Restore patched files (undo update_file)
        foreach (array_reverse($this->filesPatched) as $entry) {
            $full = $projectRoot . '/' . $entry['path'];
            if (file_exists($full)) {
                file_put_contents($full, $entry['original']);
                $actions[] = "Restored:  {$entry['path']}";
                $log("Restored  {$entry['path']}");
            }
        }

        // 2. Restore overwritten files (undo create_file on existing file)
        foreach (array_reverse($this->filesOverwritten) as $entry) {
            $full = $projectRoot . '/' . $entry['path'];
            file_put_contents($full, $entry['backup']);
            $actions[] = "Restored:  {$entry['path']}";
            $log("Restored  {$entry['path']}");
        }

        // 3. Delete created files (undo create_file on new files)
        foreach (array_reverse($this->filesCreated) as $rel) {
            $full = $projectRoot . '/' . $rel;
            if (file_exists($full)) {
                unlink($full);
                $actions[] = "Deleted:   $rel";
                $log("Deleted   $rel");
            }
        }

        // 4. Roll back migrations
        if (!empty($this->migrationsRun)) {
            $migrateResult = $this->rollbackMigrations($projectRoot, $log);
            if ($migrateResult['ok']) {
                $actions[] = 'Migrations rolled back';
            } else {
                $errors[] = 'Migration rollback: ' . $migrateResult['output'];
            }
        }

        return ['ok' => empty($errors), 'actions' => $actions, 'errors' => $errors];
    }

    // ── Migration state helpers ───────────────────────────────────────────────

    /**
     * Read the list of currently-ran migration IDs from the state file.
     * Returns an empty array if the state file doesn't exist or can't be parsed.
     */
    public static function readMigrationIds(string $projectRoot): array
    {
        $stateFile = $projectRoot . '/app/Migrations/migration_state.json';
        if (!file_exists($stateFile)) {
            return [];
        }

        $data = json_decode(file_get_contents($stateFile), true);
        if (!is_array($data) || !isset($data['ran']) || !is_array($data['ran'])) {
            return [];
        }

        return array_keys($data['ran']);
    }

    // ── Serialisation ─────────────────────────────────────────────────────────

    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'timestamp'         => $this->timestamp,
            'description'       => $this->description,
            'files_created'     => $this->filesCreated,
            'files_overwritten' => $this->filesOverwritten,
            'files_patched'     => $this->filesPatched,
            'migrations_run'    => $this->migrationsRun,
        ];
    }

    private static function loadFile(string $path): ?self
    {
        $data = json_decode(file_get_contents($path), true);
        if (!is_array($data)) {
            return null;
        }

        $r                  = new self();
        $r->id              = $data['id']                ?? basename($path, '.json');
        $r->timestamp       = $data['timestamp']         ?? '';
        $r->description     = $data['description']       ?? '';
        $r->filesCreated    = $data['files_created']     ?? [];
        $r->filesOverwritten= $data['files_overwritten'] ?? [];
        $r->filesPatched    = $data['files_patched']     ?? [];
        $r->migrationsRun   = $data['migrations_run']    ?? [];
        return $r;
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private function rollbackMigrations(string $projectRoot, callable $log): array
    {
        $taphra = $projectRoot . '/taphra';
        if (!file_exists($taphra)) {
            return ['ok' => false, 'output' => 'taphra CLI not found'];
        }

        // Determine target: roll back to the ID just before the earliest migration we ran
        $before = array_diff(
            self::readMigrationIds($projectRoot),
            $this->migrationsRun
        );

        if (empty($before)) {
            // All ran migrations are ours — roll back everything
            $args = [PHP_BINARY, $taphra, 'migrate:down', 'reset'];
        } else {
            // Roll back to the highest ID that existed before our build
            $targetId = (string) max(array_map('intval', $before));
            $args = [PHP_BINARY, $taphra, 'migrate:down', $targetId];
        }

        $log('Running ' . implode(' ', array_slice($args, 2)));

        $p = new Process($args, $projectRoot, null, null, 60);
        $p->run();

        return [
            'ok'     => $p->getExitCode() === 0,
            'output' => trim($p->getOutput() . "\n" . $p->getErrorOutput()),
        ];
    }
}
