<?php
namespace Taphra\Ai\Builder;

use Symfony\Component\Process\Process;

/**
 * Records everything an ai:build or ai:fix session creates or modifies so
 * it can be undone with ai:rollback (or the in-session /rollback command).
 *
 * Stored as JSON in app/tmp/ai_builds/{id}.json. Once autosave is on, the
 * receipt is written before the first change and again after every change,
 * so a build that crashes half way can still be rolled back. A session that
 * changes nothing leaves no receipt file.
 *
 * Each path is recorded once, with its state before the session first
 * touched it:
 *
 *   files_created      did not exist: rollback deletes it
 *   files_overwritten  existed and was replaced by create_file: rollback
 *                      restores the backup
 *   files_patched      existed and was changed by update_file: rollback
 *                      restores the original
 *
 * Rollback leaves a file alone (and says so) when its content changed
 * after the builder last wrote it, unless forced.
 *
 * Schema:
 * {
 *   "id":                "20260328143200",
 *   "timestamp":         "2026-03-28T14:32:00+00:00",
 *   "description":       "a blog with posts and tags",
 *   "command":           "ai:build",
 *   "status":            "in_progress|complete|failed|rolled_back",
 *   "files_created":     ["app/Controllers/PostController.class.php", ...],
 *   "files_overwritten": [{"path":"app/Views/home/index.tpl.php","backup":"...original..."}],
 *   "files_patched":     [{"path":"app/Config/routes.yml","original":"...before..."}],
 *   "written_hashes":    {"app/Config/routes.yml":"sha1 of what the builder wrote"},
 *   "migrations_before": ["1", "2"],
 *   "migrations_run":    ["3", ...]
 * }
 */
class BuildReceipt
{
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETE    = 'complete';
    public const STATUS_FAILED      = 'failed';
    public const STATUS_ROLLED_BACK = 'rolled_back';

    /** Receipts directory, relative to the project root. */
    public const DIR = 'app/tmp/ai_builds';

    public string $id;
    public string $timestamp;
    public string $description;

    /** Command that produced the receipt (ai:build, ai:fix). */
    public string $command = 'ai:build';

    /** One of the STATUS_* constants. Receipts from older versions load as complete. */
    public string $status = self::STATUS_COMPLETE;

    /** @var string[]  Paths of files created from scratch. */
    public array $filesCreated = [];

    /** @var array<array{path:string,backup:string}>  Overwritten files with original content. */
    public array $filesOverwritten = [];

    /** @var array<array{path:string,original:string}>  Patched files with pre-patch content. */
    public array $filesPatched = [];

    /** @var array<string,string>  path => sha1 of the content the builder last wrote. */
    public array $writtenHashes = [];

    /** @var string[]  Migration IDs (numeric strings) that ran during this build. */
    public array $migrationsRun = [];

    /** @var string[]|null  Migration IDs that had run before the build started. */
    public ?array $migrationsBefore = null;

    /**
     * True once create_file or update_file changed a file in the session.
     * Saved with the receipt, so --continue keeps it. After that, commands
     * may run model-written code, so run_command asks before every command.
     */
    public bool $modelWroteFiles = false;

    /** Project root the receipt saves itself to after every change (null: no autosave). */
    private ?string $autosaveRoot = null;

    // ── Factory ───────────────────────────────────────────────────────────────

    public static function begin(string $description, string $command = 'ai:build'): self
    {
        $r              = new self();
        $r->id          = date('YmdHis');
        $r->timestamp   = date(\DateTimeInterface::ATOM);
        $r->description = $description;
        $r->command     = $command;
        $r->status      = self::STATUS_IN_PROGRESS;
        return $r;
    }

    /** True for IDs that are safe to use as a file name. */
    public static function isValidId(string $id): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id);
    }

    // ── Recording ─────────────────────────────────────────────────────────────

    /**
     * Save this receipt to the project after every change (and now, if it
     * already records something). Picks a fresh ID if another receipt
     * already uses it.
     */
    public function autosaveTo(string $projectRoot): void
    {
        $this->autosaveRoot = $projectRoot;
        if ($this->migrationsBefore === null) {
            // Continuing an older receipt: migrations it already ran still count as ours.
            $this->migrationsBefore = array_values(
                array_diff(self::readMigrationIds($projectRoot), $this->migrationsRun)
            );
        }

        $base = $this->id;
        $n    = 2;
        while (file_exists(self::pathFor($projectRoot, $this->id)) && !$this->isOwnFile($projectRoot)) {
            $this->id = $base . '-' . $n++;
        }

        $this->autosave();
    }

    /** True when the path is already recorded in this receipt. */
    public function isTracked(string $relativePath): bool
    {
        if (in_array($relativePath, $this->filesCreated, true)) {
            return true;
        }
        foreach ($this->filesOverwritten as $e) {
            if ($e['path'] === $relativePath) {
                return true;
            }
        }
        foreach ($this->filesPatched as $e) {
            if ($e['path'] === $relativePath) {
                return true;
            }
        }
        return false;
    }

    /**
     * Record the state of a file before the builder changes it. Only the
     * first change of a path in a session is recorded.
     *
     * @param string $via  'create_file' or 'update_file'
     */
    public function recordBeforeWrite(string $relativePath, string $absolutePath, string $via = 'create_file'): void
    {
        $this->modelWroteFiles = true;
        if ($this->isTracked($relativePath)) {
            return;
        }

        if (is_file($absolutePath)) {
            $original = (string) file_get_contents($absolutePath);
            if ($via === 'update_file') {
                $this->filesPatched[] = ['path' => $relativePath, 'original' => $original];
            } else {
                $this->filesOverwritten[] = ['path' => $relativePath, 'backup' => $original];
            }
        } else {
            $this->filesCreated[] = $relativePath;
        }

        $this->autosave();
    }

    /** Record what the builder wrote, so rollback can spot later edits. */
    public function recordWritten(string $relativePath, string $absolutePath): void
    {
        if (is_file($absolutePath)) {
            $this->writtenHashes[$relativePath] = sha1_file($absolutePath);
        }
        $this->autosave();
    }

    /** Record a file a command created (for example a make:* generator). */
    public function recordCreatedByCommand(string $relativePath, string $absolutePath): void
    {
        if (!$this->isTracked($relativePath)) {
            $this->filesCreated[] = $relativePath;
        }
        $this->recordWritten($relativePath, $absolutePath);
    }

    /** Recompute migrationsRun from the migrations that ran since the session began. */
    public function refreshMigrations(string $projectRoot): void
    {
        if ($this->migrationsBefore === null) {
            return;
        }
        $this->migrationsRun = array_values(
            array_diff(self::readMigrationIds($projectRoot), $this->migrationsBefore)
        );
        $this->autosave();
    }

    /**
     * Set the status (one of the STATUS_* constants) and save the receipt when autosave is on.
     */
    public function markStatus(string $status): void
    {
        $this->status = $status;
        $this->autosave();
    }

    /** True when there is nothing to undo. */
    public function isEmpty(): bool
    {
        return $this->filesCreated === [] && $this->filesOverwritten === []
            && $this->filesPatched === [] && $this->migrationsRun === [];
    }

    /**
     * Paths rollback will delete. Paths that also appear as overwritten or
     * patched are restored instead (receipts written before 1.0 could list
     * an overwritten file as created).
     *
     * @return string[]
     */
    public function pathsToDelete(): array
    {
        $restore = array_merge(
            array_column($this->filesOverwritten, 'path'),
            array_column($this->filesPatched, 'path')
        );
        return array_values(array_diff(array_unique($this->filesCreated), $restore));
    }

    // ── Persistence ───────────────────────────────────────────────────────────

    public function save(string $projectRoot): void
    {
        $dir = $projectRoot . '/' . self::DIR;
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $path = self::pathFor($projectRoot, $this->id);
        $tmp  = $path . '.tmp';
        file_put_contents(
            $tmp,
            json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
        );
        rename($tmp, $path);
    }

    /** Latest receipt that records changes and has not been rolled back yet. */
    public static function loadLatest(string $projectRoot): ?self
    {
        foreach (self::listAll($projectRoot) as $receipt) {
            if ($receipt->status !== self::STATUS_ROLLED_BACK && !$receipt->isEmpty()) {
                return $receipt;
            }
        }
        return null;
    }

    /**
     * The receipt with this id, or null when the id is malformed, no file has it, or the file is
     * not a receipt.
     */
    public static function loadById(string $projectRoot, string $id): ?self
    {
        if (!self::isValidId($id)) {
            return null;
        }
        $path = self::pathFor($projectRoot, $id);
        return file_exists($path) ? self::loadFile($path) : null;
    }

    /** @return self[] sorted newest-first */
    public static function listAll(string $projectRoot): array
    {
        $dir = $projectRoot . '/' . self::DIR;
        if (!is_dir($dir)) {
            return [];
        }

        $files = glob($dir . '/*.json') ?: [];
        rsort($files);  // newest ID first (timestamps sort lexically)

        return array_values(array_filter(array_map([self::class, 'loadFile'], $files)));
    }

    // ── Rollback ──────────────────────────────────────────────────────────────

    /**
     * Undo everything this receipt recorded.
     *
     * Every recorded path is checked again (a receipt is a file on disk and
     * could have been edited): only files under app/ inside the project are
     * touched.
     *
     * @param  string        $projectRoot
     * @param  callable|null $log    fn(string $message): void  progress callback
     * @param  bool          $force  Also restore or delete files changed after the build
     * @return array{ok:bool, actions:string[], errors:string[], skipped:string[]}
     */
    public function rollback(string $projectRoot, ?callable $log = null, bool $force = false): array
    {
        $log     ??= fn() => null;
        $actions   = [];
        $errors    = [];
        $skipped   = [];
        $sandbox   = new ProjectSandbox($projectRoot);

        $resolve = function (string $rel) use ($sandbox, &$errors): ?string {
            try {
                return $sandbox->resolveForWrite($rel)[1];
            } catch (SandboxViolation $e) {
                $errors[] = "Skipped {$rel}: " . $e->getMessage();
                return null;
            }
        };

        $changedSinceBuild = function (string $rel, string $full) use ($force): bool {
            if ($force || !isset($this->writtenHashes[$rel]) || !is_file($full)) {
                return false;
            }
            return sha1_file($full) !== $this->writtenHashes[$rel];
        };

        // 1. Restore files that existed before (overwritten or patched).
        $restore = [];
        foreach ($this->filesPatched as $entry) {
            $restore[$entry['path']] ??= $entry['original'];
        }
        foreach ($this->filesOverwritten as $entry) {
            $restore[$entry['path']] ??= $entry['backup'];
        }

        foreach ($restore as $rel => $content) {
            $full = $resolve($rel);
            if ($full === null) {
                continue;
            }
            if ($changedSinceBuild($rel, $full)) {
                $skipped[] = "Left as is (changed after the build): {$rel}";
                $log("Left as is (changed after the build) {$rel}");
                continue;
            }
            if (!is_dir(dirname($full))) {
                mkdir(dirname($full), 0755, true);
            }
            file_put_contents($full, $content);
            $actions[] = "Restored:  {$rel}";
            $log("Restored  {$rel}");
        }

        // 2. Delete files the session created.
        foreach (array_reverse($this->pathsToDelete()) as $rel) {
            $full = $resolve($rel);
            if ($full === null || !is_file($full)) {
                continue;
            }
            if ($changedSinceBuild($rel, $full)) {
                $skipped[] = "Left as is (changed after the build): {$rel}";
                $log("Left as is (changed after the build) {$rel}");
                continue;
            }
            unlink($full);
            $actions[] = "Deleted:   {$rel}";
            $log("Deleted   {$rel}");
        }

        // 3. Roll back migrations.
        if ($this->migrationsRun === [] && $this->migrationsBefore !== null) {
            $this->migrationsRun = array_values(
                array_diff(self::readMigrationIds($projectRoot), $this->migrationsBefore)
            );
        }
        if ($this->migrationsRun !== []) {
            $migrateResult = $this->rollbackMigrations($projectRoot, $log);
            if ($migrateResult['ok']) {
                $actions[] = 'Migrations rolled back';
            } else {
                $errors[] = 'Migration rollback: ' . $migrateResult['output'];
            }
        }

        // Fully undone: never offer it again. With skipped files it stays
        // available, so it can be run again with force.
        if ($errors === [] && $skipped === []) {
            $this->status = self::STATUS_ROLLED_BACK;
            if (is_dir($projectRoot . '/' . self::DIR)) {
                $this->save($projectRoot);
            }
        }

        return ['ok' => $errors === [], 'actions' => $actions, 'errors' => $errors, 'skipped' => $skipped];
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

        $data = json_decode((string) file_get_contents($stateFile), true);
        if (!is_array($data) || !isset($data['ran']) || !is_array($data['ran'])) {
            return [];
        }

        return array_map('strval', array_keys($data['ran']));
    }

    // ── Serialisation ─────────────────────────────────────────────────────────

    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'timestamp'         => $this->timestamp,
            'description'       => $this->description,
            'command'           => $this->command,
            'status'            => $this->status,
            'files_created'     => $this->filesCreated,
            'files_overwritten' => $this->filesOverwritten,
            'files_patched'     => $this->filesPatched,
            'written_hashes'    => (object) $this->writtenHashes,
            'model_wrote_files' => $this->modelWroteFiles,
            'migrations_before' => $this->migrationsBefore,
            'migrations_run'    => $this->migrationsRun,
        ];
    }

    /**
     * The receipt file path for $id. Callers check the id with isValidId() first, since it
     * becomes part of the path.
     */
    private static function pathFor(string $projectRoot, string $id): string
    {
        return $projectRoot . '/' . self::DIR . '/' . $id . '.json';
    }

    /** True when the receipt file on disk for this ID belongs to this session. */
    private function isOwnFile(string $projectRoot): bool
    {
        $data = json_decode((string) @file_get_contents(self::pathFor($projectRoot, $this->id)), true);
        return is_array($data) && ($data['timestamp'] ?? null) === $this->timestamp
            && ($data['description'] ?? null) === $this->description;
    }

    /** Save when autosave is on and there is something worth keeping. */
    private function autosave(): void
    {
        if ($this->autosaveRoot === null) {
            return;
        }
        if (!$this->isEmpty() || file_exists(self::pathFor($this->autosaveRoot, $this->id))) {
            $this->save($this->autosaveRoot);
        }
    }

    /**
     * A receipt read from a JSON file, or null when the file does not hold a JSON object. Every
     * field is type-checked, so bad entries in a damaged or edited file are dropped, and a field
     * missing from an older receipt gets its default.
     */
    private static function loadFile(string $path): ?self
    {
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data)) {
            return null;
        }

        $strings = static fn($v): array => is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
        $entries = static function ($v, string $key): array {
            if (!is_array($v)) {
                return [];
            }
            return array_values(array_filter($v, static fn($e) => is_array($e)
                && is_string($e['path'] ?? null) && is_string($e[$key] ?? null)));
        };

        $r                   = new self();
        $r->id               = is_string($data['id'] ?? null) && self::isValidId($data['id']) ? $data['id'] : basename($path, '.json');
        $r->timestamp        = (string) ($data['timestamp']   ?? '');
        $r->description      = (string) ($data['description'] ?? '');
        $r->command          = (string) ($data['command']     ?? 'ai:build');
        $r->status           = (string) ($data['status']      ?? self::STATUS_COMPLETE);
        $r->filesCreated     = $strings($data['files_created'] ?? []);
        $r->filesOverwritten = $entries($data['files_overwritten'] ?? [], 'backup');
        $r->filesPatched     = $entries($data['files_patched'] ?? [], 'original');
        $r->writtenHashes    = is_array($data['written_hashes'] ?? null)
            ? array_filter($data['written_hashes'], 'is_string')
            : [];
        $r->migrationsBefore = isset($data['migrations_before']) && is_array($data['migrations_before'])
            ? array_map('strval', $data['migrations_before'])
            : null;
        $r->migrationsRun    = array_map('strval', is_array($data['migrations_run'] ?? null) ? $data['migrations_run'] : []);
        // Receipts from before the flag was saved: any recorded file change counts.
        $r->modelWroteFiles  = is_bool($data['model_wrote_files'] ?? null)
            ? $data['model_wrote_files']
            : ($r->filesCreated !== [] || $r->filesOverwritten !== [] || $r->filesPatched !== []);
        return $r;
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    private function rollbackMigrations(string $projectRoot, callable $log): array
    {
        // Roll back to the highest ID that had run before the build.
        $before = $this->migrationsBefore ?? array_diff(
            self::readMigrationIds($projectRoot),
            $this->migrationsRun
        );
        $target = $before === [] ? 'reset' : (string) max(array_map('intval', $before));

        $cli = ProjectCli::command($projectRoot, ['migration', 'down', $target]);
        if ($cli === null) {
            return ['ok' => false, 'output' => 'Project CLI script not found (looked for ' . implode(' and ', ProjectCli::CANDIDATES) . ').'];
        }

        $log('Running php taphra migration down ' . $target);

        $p = new Process($cli['argv'], $cli['cwd'], null, null, 120);
        $p->run();

        return [
            'ok'     => $p->getExitCode() === 0,
            'output' => trim($p->getOutput() . "\n" . $p->getErrorOutput()),
        ];
    }
}
