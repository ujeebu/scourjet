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
    // Configuration: declare these on the DataStore (a trait cannot declare
    // them too, PHP rejects a class that redeclares a trait property with a
    // different default):
    //   protected $embeddableColumns = ['title', 'body'];  // text to embed
    //   protected $embeddingColumn   = 'embedding_json';   // default shown
    //   protected $embeddingProvider = null;               // null = config default

    /** The columns whose text is embedded: $embeddableColumns. */
    private function aiEmbeddableColumns(): array { return (array) ($this->embeddableColumns ?? []); }
    /** The column holding the embedding: $embeddingColumn, default embedding_json. */
    private function aiEmbeddingColumn(): string { return (string) ($this->embeddingColumn ?? 'embedding_json'); }
    /** The provider used for embeddings: $embeddingProvider, or null for the default provider. */
    private function aiEmbeddingProvider(): ?string { return $this->embeddingProvider ?? null; }

    /**
     * Generate and store an embedding for the current active record after save.
     *
     * On PostgreSQL the value is stored as a pgvector literal '[x,y,…]'.
     * On all other databases it is stored as a JSON-encoded array string.
     */
    public function afterSave(mixed $data, mixed $result): void
    {
        if (empty($this->aiEmbeddableColumns()) || empty($this->activeRecord)) {
            return;
        }

        $pkColumn = $this->aiSearchPrimaryKeyColumn();
        $pk       = $this->activeRecord[$pkColumn] ?? null;
        if ($pk === null || $pk === '') {
            return;
        }

        // Errors (provider down, missing column) propagate: a failed
        // embedding must not pass silently.
        $text   = $this->buildEmbeddableText();
        $vector = AI::provider($this->aiEmbeddingProvider())->embed($text);

        // pgvector expects '[x,y,z,…]'; other DBs store as JSON
        if ($this->isPostgresConnection()) {
            $encoded = '[' . implode(',', array_map('floatval', $vector)) . ']';
        } else {
            $encoded = json_encode($vector);
        }

        // Written by the framework, not mass-assigned: straight to the
        // connection (bound key), so $fillable / $guarded do not drop it.
        $this->connectionManager->update(
            new \Taphra\Criteria($pkColumn, '=', $pk),
            [$this->aiEmbeddingColumn() => $encoded],
            $this->objectName,
            []
        );
        $this->activeRecord[$this->aiEmbeddingColumn()] = $encoded;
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
     * When the query cannot be embedded the provider's exception is thrown:
     * records that were not ranked are never returned as results.
     *
     * @param  string $query  Natural-language query string
     * @param  int    $limit  Maximum number of results to return
     * @return array  Records sorted by similarity (most similar first)
     * @throws \Taphra\Ai\AiException When the provider cannot embed the query
     */
    public function semanticSearch(string $query, int $limit = 10): array
    {
        $queryVector = AI::provider($this->aiEmbeddingProvider())->embed($query);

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
        $col    = $this->aiEmbeddingColumn();
        $vecLit = '[' . implode(',', array_map('floatval', $queryVector)) . ']';

        try {
            $conn = $this->connectionManager->getConnection();
            $qt   = $conn->quoteIdentifier(\Taphra\DatabaseConnection::assertIdentifier($table, 'table'));
            $qc   = $conn->quoteIdentifier(\Taphra\DatabaseConnection::assertIdentifier($col));
            return $conn->query(
                "SELECT * FROM {$qt} WHERE {$qc} IS NOT NULL ORDER BY {$qc} <=> CAST(? AS vector) LIMIT ?",
                true,
                false,
                [$vecLit, max(1, $limit)]
            ) ?: [];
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
        $records = $this->find([$this->aiEmbeddingColumn() . " !=" => ''])->toArray();
        if (empty($records)) {
            return [];
        }

        $scored = [];
        foreach ($records as $record) {
            $raw = $record[$this->aiEmbeddingColumn()] ?? '';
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

    /**
     * The text to embed: the non-empty $embeddableColumns values of the active record, joined
     * with spaces.
     */
    private function buildEmbeddableText(): string
    {
        $parts = [];
        foreach ($this->aiEmbeddableColumns() as $col) {
            $val = $this->activeRecord[$col] ?? '';
            if ($val !== '' && $val !== null) {
                $parts[] = $val;
            }
        }
        return implode(' ', $parts);
    }

    /**
     * First primary-key column. (A private getPrimaryKey() here used to clash
     * with DataStore::getPrimaryKey(), and it returned the key definition
     * array, which then became an array key.)
     */
    private function aiSearchPrimaryKeyColumn(): string
    {
        $pk = $this->getPrimaryKey();
        return is_array($pk) && $pk !== [] ? (string) array_key_first($pk) : 'id';
    }

    /** True when the DataStore is connected to a PostgreSQL database. */
    private function isPostgresConnection(): bool
    {
        return method_exists($this, 'getType')
            && $this->getType() === \Taphra\DatabaseConnection::CONNTYPE_POSTGRES;
    }

    /**
     * Cosine similarity of two vectors, from -1 to 1. Only the components both vectors have are
     * compared, and a zero vector gives 0.
     */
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
