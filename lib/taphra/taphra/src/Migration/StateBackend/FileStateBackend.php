<?php
namespace Taphra\Migration\StateBackend;

/**
 * File-based migration state backend.
 *
 * State is stored as a JSON file in the migrations directory (default:
 * `app/Migrations/migration_state.json`).  An explicit path can be
 * supplied via the `migrations.yml` config key `state.file.path`.
 *
 * Backward-compatibility
 * ──────────────────────
 * The legacy engine stored a single plain integer in `last.migration`.
 * On first read this backend detects that format and auto-migrates it:
 * all sequential migration IDs from 1 up to that integer are treated as
 * already run (batch 1), and the new JSON file is written immediately.
 *
 * JSON state format
 * ─────────────────
 * {
 *   "batch": 3,
 *   "ran": {
 *     "20240301120000": { "description": "CreateUsersTable", "batch": 1, "ran_at": "2024-03-01 12:00:00" },
 *     ...
 *   }
 * }
 */
class FileStateBackend implements MigrationStateBackendInterface
{
    /** @var string Absolute path to the JSON state file. */
    private $statePath;

    /** @var string Absolute path to the legacy `last.migration` file (for BC import). */
    private $legacyPath;

    /** @var array|null Loaded state cache. */
    private $state = null;

    /**
     * @param string $statePath   Absolute path to the JSON state file.
     * @param string $legacyPath  Absolute path to the old `last.migration` file (optional).
     */
    public function __construct(string $statePath, string $legacyPath = '')
    {
        $this->statePath  = $statePath;
        $this->legacyPath = $legacyPath;
    }

    /**
     * {@inheritdoc}
     */
    public function getRanIds(): array
    {
        $state = $this->load();
        $ids   = array_map('intval', array_keys($state['ran']));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * {@inheritdoc}
     */
    public function hasRun(int $id): bool
    {
        $state = $this->load();
        return isset($state['ran'][(string) $id]);
    }

    /**
     * {@inheritdoc}
     */
    public function markRan(int $id, string $description = '', int $batch = 1): void
    {
        $state = $this->load();
        $state['ran'][(string) $id] = [
            'description' => $description,
            'batch'       => $batch,
            'ran_at'      => date('Y-m-d H:i:s'),
        ];
        if ($batch > $state['batch']) {
            $state['batch'] = $batch;
        }
        $this->save($state);
    }

    /**
     * {@inheritdoc}
     */
    public function markRolledBack(int $id): void
    {
        $state = $this->load();
        unset($state['ran'][(string) $id]);

        // Recalculate current batch from remaining ran entries.
        $batches     = array_column(array_values($state['ran']), 'batch');
        $state['batch'] = $batches ? max($batches) : 0;

        $this->save($state);
    }

    /**
     * {@inheritdoc}
     */
    public function getLatestId(): int
    {
        $ids = $this->getRanIds();
        return $ids ? max($ids) : 0;
    }

    /**
     * {@inheritdoc}
     */
    public function getCurrentBatch(): int
    {
        $state = $this->load();
        return (int) ($state['batch'] ?? 0);
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    /**
     * Load and cache the state from disk.
     *
     * If the JSON state file does not exist yet, the backend checks for a
     * legacy `last.migration` file and auto-imports it.
     *
     * @return array
     */
    private function load(): array
    {
        if ($this->state !== null) {
            return $this->state;
        }

        if (file_exists($this->statePath)) {
            $raw = file_get_contents($this->statePath);
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && isset($decoded['ran'])) {
                $this->state = $decoded;
                return $this->state;
            }
        }

        // Try to import legacy single-integer state file.
        $this->state = $this->importLegacy();
        return $this->state;
    }

    /**
     * Read the legacy `last.migration` file and convert it to the new
     * state structure, writing the JSON file immediately so the old file
     * is no longer consulted on subsequent runs.
     *
     * @return array New-format state array.
     */
    private function importLegacy(): array
    {
        $state = ['batch' => 0, 'ran' => []];

        if ($this->legacyPath && file_exists($this->legacyPath)) {
            $raw = trim((string) file_get_contents($this->legacyPath));
            if (is_numeric($raw) && (int) $raw > 0) {
                $lastId = (int) $raw;
                // Assume IDs 1..lastId have all been run (legacy sequential model).
                for ($i = 1; $i <= $lastId; $i++) {
                    $state['ran'][(string) $i] = [
                        'description' => '(imported from legacy state)',
                        'batch'       => 1,
                        'ran_at'      => date('Y-m-d H:i:s'),
                    ];
                }
                $state['batch'] = 1;
                // Persist the converted state so this runs only once.
                $this->state = $state;
                $this->save($state);
            }
        }

        return $state;
    }

    /**
     * Persist the state array to disk atomically (write-then-rename).
     *
     * @param array $state
     */
    private function save(array $state): void
    {
        $dir = dirname($this->statePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $tmp = $this->statePath . '.tmp.' . getmypid();
        file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        rename($tmp, $this->statePath);

        $this->state = $state;
    }
}
