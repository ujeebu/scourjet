<?php
namespace Taphra\Ai\Traits;

use Taphra\Ai\AI;
use Taphra\Cache\Cache;

/**
 * AiSearchable DataStore trait — semantic search via embeddings.
 *
 * Adds embed-on-save and semanticSearch() to any DataStore.
 *
 * ## PostgreSQL + pgvector (recommended)
 *
 * Declare a `vector` column in your migration and call vectorIndex():
 *
 *   $t->vector('embedding', 1536);          // in your migration
 *   $schema->vectorIndex('articles', 'embedding');
 *
 * Then set $embeddingColumn to match:
 *
 *   class ArticleDataStore extends AppDataStore {
 *     use \Taphra\Ai\Traits\AiSearchable;
 *
 *     protected $embeddableColumns = ['title', 'body'];
 *     protected $embeddingColumn   = 'embedding';   // native vector column
 *   }
 *
 * On Postgres the search runs a single indexed SQL query (O(log n)).
 *
 * ## Other databases (MySQL, SQLite, …)
 *
 * Use a TEXT column and store the embedding as JSON.  The trait automatically
 * falls back to an in-process cosine similarity loop (O(n) — fine for small
 * datasets, breaks at scale).
 *
 *   protected $embeddingColumn = 'embedding_json';  // TEXT column
 *
 * ## Usage
 *
 *   $ds = new ArticleDataStore();
 *   $results = $ds->semanticSearch('machine learning', 5);
 */
trait AiSearchable
{
    /** Columns whose text is concatenated for embedding generation. */
    protected $embeddableColumns = [];

    /** DB column that stores the embedding (native vector on PG, JSON TEXT elsewhere). */
    protected $embeddingColumn = 'embedding_json';

    /** AI provider name to use for embeddings (null = config default). */
    protected $embeddingProvider = null;

    /**
     * Generate and store an embedding for the current active record after save.
     *
     * On PostgreSQL the value is stored as a pgvector literal '[x,y,…]'.
     * On all other databases it is stored as a JSON-encoded array string.
     */
    public function afterSave(mixed $data, mixed $result): void
    {
        if (empty($this->embeddableColumns) || empty($this->activeRecord)) {
            return;
        }

        try {
            $text   = $this->buildEmbeddableText();
            $vector = AI::provider($this->embeddingProvider)->embed($text);

            $pk = $this->activeRecord[$this->getPrimaryKey()] ?? null;
            if ($pk === null) {
                return;
            }

            // pgvector expects '[x,y,z,…]'; other DBs store as JSON
            if ($this->isPostgresConnection()) {
                $encoded = '[' . implode(',', array_map('floatval', $vector)) . ']';
            } else {
                $encoded = json_encode($vector);
            }

            $this->update(
                [$this->getPrimaryKey() => $pk],
                [$this->embeddingColumn => $encoded]
            );
        } catch (\Throwable $e) {
            // silently skip — embedding is best-effort
        }
    }

    /**
     * Semantic search: find the N most similar records to $query.
     *
     * On PostgreSQL with the pgvector extension the search is delegated to a
     * single indexed SQL query using the <=> cosine distance operator —
     * O(log n) with an HNSW/IVFFlat index.
     *
     * On all other databases (or if pgvector is not installed) the trait falls
     * back to loading all records into PHP and scoring them with cosine
     * similarity — accurate but O(n).
     *
     * @param  string $query  Natural-language query string
     * @param  int    $limit  Maximum number of results to return
     * @return array  Records sorted by similarity (most similar first)
     */
    public function semanticSearch(string $query, int $limit = 10): array
    {
        try {
            $queryVector = AI::provider($this->embeddingProvider)->embed($query);
        } catch (\Throwable $e) {
            return $this->find([], $limit)->toArray();
        }

        if ($this->isPostgresConnection()) {
            return $this->semanticSearchPgvector($queryVector, $limit);
        }

        return $this->semanticSearchPhp($queryVector, $limit);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Use pgvector's native <=> cosine distance operator.
     * Falls back to PHP loop if the extension is not installed.
     *
     * @param  float[] $queryVector
     * @param  int     $limit
     * @return array
     */
    private function semanticSearchPgvector(array $queryVector, int $limit): array
    {
        $table  = $this->objectName;
        $col    = $this->embeddingColumn;
        $vecLit = '[' . implode(',', array_map('floatval', $queryVector)) . ']';

        try {
            $pdo  = $this->connectionManager->getConnection();
            $stmt = $pdo->prepare(
                'SELECT * FROM "' . addslashes($table) . '"' .
                ' WHERE "' . addslashes($col) . '" IS NOT NULL' .
                ' ORDER BY "' . addslashes($col) . '" <=> :vec::vector' .
                ' LIMIT :lim'
            );
            $stmt->bindValue(':vec', $vecLit, \PDO::PARAM_STR);
            $stmt->bindValue(':lim', $limit,  \PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            // pgvector extension not installed, or column is still TEXT —
            // fall through to the PHP cosine loop
            return $this->semanticSearchPhp($queryVector, $limit);
        }
    }

    /**
     * O(n) cosine similarity loop — used on non-Postgres databases and as a
     * fallback when pgvector is not available.
     *
     * @param  float[] $queryVector
     * @param  int     $limit
     * @return array
     */
    private function semanticSearchPhp(array $queryVector, int $limit): array
    {
        $records = $this->find(["$this->embeddingColumn !=" => ''])->toArray();
        if (empty($records)) {
            return [];
        }

        $scored = [];
        foreach ($records as $record) {
            $raw = $record[$this->embeddingColumn] ?? '';
            // Accepts both pgvector '[x,y]' literals and JSON-encoded arrays
            $stored = json_decode($raw, true);
            if (!is_array($stored) || empty($stored)) {
                continue;
            }
            $scored[] = [
                'record'     => $record,
                'similarity' => $this->cosineSimilarity($queryVector, $stored),
            ];
        }

        usort($scored, function ($a, $b) {
            return $b['similarity'] <=> $a['similarity'];
        });

        return array_column(array_slice($scored, 0, $limit), 'record');
    }

    private function buildEmbeddableText(): string
    {
        $parts = [];
        foreach ($this->embeddableColumns as $col) {
            $val = $this->activeRecord[$col] ?? '';
            if ($val !== '' && $val !== null) {
                $parts[] = $val;
            }
        }
        return implode(' ', $parts);
    }

    private function getPrimaryKey(): string
    {
        return $this->primaryKey ?? 'id';
    }

    /** True when the DataStore is connected to a PostgreSQL database. */
    private function isPostgresConnection(): bool
    {
        return method_exists($this, 'getType')
            && $this->getType() === \Taphra\DatabaseConnection::CONNTYPE_POSTGRES;
    }

    private function cosineSimilarity(array $a, array $b): float
    {
        $dot  = 0.0;
        $magA = 0.0;
        $magB = 0.0;
        $len  = min(count($a), count($b));

        for ($i = 0; $i < $len; $i++) {
            $dot  += $a[$i] * $b[$i];
            $magA += $a[$i] * $a[$i];
            $magB += $b[$i] * $b[$i];
        }

        $denom = sqrt($magA) * sqrt($magB);
        return $denom > 0.0 ? $dot / $denom : 0.0;
    }
}
