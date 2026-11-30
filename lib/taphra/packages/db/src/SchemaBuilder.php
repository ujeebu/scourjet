<?php
namespace Taphra;

/**
 * Lightweight DDL builder.
 *
 * Usage:
 *   $schema = new SchemaBuilder($connection);
 *
 *   // Create
 *   $schema->create('users', function (TableBlueprint $t) {
 *       $t->id();
 *       $t->string('name');
 *       $t->string('email')->unique();
 *       $t->integer('age')->nullable()->unsigned();
 *       $t->boolean('active')->default(true);
 *       $t->timestamps();
 *   });
 *
 *   // Add / modify / drop columns
 *   $schema->addColumn('users', fn($t) => $t->string('phone', 20)->nullable());
 *   $schema->modifyColumn('users', fn($t) => $t->string('name', 150));
 *   $schema->dropColumn('users', 'phone');
 *   $schema->renameColumn('users', 'name', 'full_name');
 *
 *   // Indexes
 *   $schema->addIndex('users', 'email');
 *   $schema->addIndex('users', ['last_name', 'first_name'], 'idx_users_name');
 *   $schema->addIndex('users', 'email', unique: true);
 *   $schema->addIndex('users', 'email', 'uq_live', true, where: 'deleted_at IS NULL');   // partial (PG/SQLite/MSSQL)
 *   $schema->createExtension('pg_trgm');                                                   // PG only, no-op elsewhere
 *   $schema->ginIndex('posts', 'search');                                                  // GIN on tsvector
 *   $schema->ginIndex('posts', 'title', opclass: 'gin_trgm_ops');                          // trigram GIN
 *   $schema->dropIndex('users', 'idx_users_email');
 *
 *   // Foreign keys
 *   $schema->addForeignKey('posts', 'user_id', 'users', 'id', 'CASCADE');
 *
 *   // Introspection
 *   $schema->hasTable('users');
 *   $schema->hasColumn('users', 'email');
 *
 *   // Drop
 *   $schema->drop('users');
 *   $schema->dropIfExists('users');
 */
class SchemaBuilder
{
    /** @var SqlDatabaseConnection */
    protected $connection;

    /** Run the DDL on this connection; its database type picks the SQL dialect. */
    public function __construct(SqlDatabaseConnection $connection)
    {
        $this->connection = $connection;
    }

    // ── Create / Drop ────────────────────────────────────────────────────────

    /**
     * Create a new table.
     * @param string   $table
     * @param callable $blueprint fn(TableBlueprint $t): void
     */
    public function create($table, callable $blueprint)
    {
        $bp     = new TableBlueprint($table);
        $blueprint($bp);
        $typeId = $this->connection->getTypeId();
        $this->connection->execute($bp->toCreateDDL($typeId));
        foreach ($bp->toCreateIndexDDL($typeId) as $indexDdl) {
            $this->connection->execute($indexDdl);
        }
    }

    /**
     * Drop a table.
     */
    public function drop($table)
    {
        $this->connection->execute("DROP TABLE " . $this->_quoteTable($table));
    }

    /**
     * Drop a table if it exists.
     */
    public function dropIfExists($table)
    {
        $this->connection->execute("DROP TABLE IF EXISTS " . $this->_quoteTable($table));
    }

    // ── Column operations ────────────────────────────────────────────────────

    /**
     * Add columns to an existing table.
     * @param string   $table
     * @param callable $blueprint fn(TableBlueprint $t): void
     */
    public function addColumn($table, callable $blueprint)
    {
        $bp = new TableBlueprint($table);
        $blueprint($bp);
        foreach ($bp->toAlterAddDDL($this->connection->getTypeId()) as $ddl) {
            $this->connection->execute($ddl);
        }
    }

    /**
     * Modify existing columns on a table (change type, nullability, default).
     *
     * Not supported on SQLite — throws TaphraException.
     * On PostgreSQL, each column emits three ALTER TABLE statements
     * (TYPE, NOT NULL/NULL, DEFAULT).
     *
     * @param string   $table
     * @param callable $blueprint fn(TableBlueprint $t): void
     */
    public function modifyColumn($table, callable $blueprint)
    {
        $bp = new TableBlueprint($table);
        $blueprint($bp);
        foreach ($bp->toAlterModifyDDL($this->connection->getTypeId()) as $ddl) {
            $this->connection->execute($ddl);
        }
    }

    /**
     * Drop a column from a table.
     *
     * @param string $table
     * @param string $column
     */
    public function dropColumn($table, $column)
    {
        $this->connection->execute(
            'ALTER TABLE ' . $this->_quoteTable($table) . ' DROP COLUMN ' . $this->_quoteColumn($column)
        );
    }

    /**
     * Rename a column.
     *
     * MySQL 8+, PostgreSQL, and SQLite 3.25+ support ALTER TABLE RENAME COLUMN.
     * MSSQL uses sp_rename.
     *
     * @param string $table
     * @param string $from  Current column name
     * @param string $to    New column name
     */
    public function renameColumn($table, $from, $to)
    {
        $typeId = $this->connection->getTypeId();
        $qt     = $this->_quoteTable($table);

        if ($typeId === DatabaseConnection::CONNTYPE_MSSQL) {
            // sp_rename uses unquoted string parameters
            $safeTable = str_replace("'", "''", $table);
            $safeFrom  = str_replace("'", "''", $from);
            $safeTo    = str_replace("'", "''", $to);
            $this->connection->execute("EXEC sp_rename '{$safeTable}.{$safeFrom}', '{$safeTo}', 'COLUMN'");
        } else {
            // MySQL 8+, PostgreSQL, SQLite 3.25+
            $this->connection->execute(
                "ALTER TABLE {$qt} RENAME COLUMN " . $this->_quoteColumn($from) . ' TO ' . $this->_quoteColumn($to)
            );
        }
    }

    // ── Index operations ─────────────────────────────────────────────────────

    /**
     * Create a standalone index on one or more columns.
     *
     * @param string       $table
     * @param string|array $columns   Single column name or array for composite index
     * @param string|null  $name      Index name; auto-generated as idx_{table}_{col[s]} if null
     * @param bool         $unique    Whether to create a UNIQUE index
     * @param string|null  $where     Partial-index predicate (raw SQL, not quoted). PostgreSQL, SQLite
     *                                and MSSQL (filtered index); MySQL has no partial indexes → DbException.
     * @param string|null  $using     Access method, e.g. 'gin', 'gist', 'brin' (PostgreSQL only; ignored elsewhere)
     * @param string|null  $opclass   Operator class appended to each column, e.g. 'gin_trgm_ops' (PostgreSQL only)
     */
    public function addIndex($table, $columns, $name = null, $unique = false, ?string $where = null, ?string $using = null, ?string $opclass = null)
    {
        $typeId   = $this->connection->getTypeId();
        $pg       = $typeId === DatabaseConnection::CONNTYPE_POSTGRES;
        $qt       = $this->_quoteTable($table);
        $cols     = is_array($columns) ? $columns : [$columns];
        $idxName  = $name ?? 'idx_' . $table . '_' . implode('_', $cols);
        $uniqueKw = $unique ? 'UNIQUE ' : '';
        $colList  = implode(', ', array_map(function ($c) use ($pg, $opclass) {
            return $this->_quoteColumn($c) . (($pg && $opclass) ? ' ' . $opclass : '');
        }, $cols));

        if ($where !== null && $typeId === DatabaseConnection::CONNTYPE_MYSQL) {
            throw new \Taphra\Db\DbException('MySQL does not support partial indexes (WHERE on CREATE INDEX).');
        }
        $whereSql = $where !== null ? ' WHERE ' . $where : '';
        $usingSql = ($pg && $using) ? ' USING ' . strtolower(preg_replace('/[^a-z0-9_]/i', '', $using)) : '';

        if ($typeId === DatabaseConnection::CONNTYPE_MSSQL) {
            $qn = $this->_quoteColumn($idxName);
            $this->connection->execute("CREATE {$uniqueKw}INDEX {$qn} ON {$qt} ({$colList}){$whereSql}");
        } else {
            $qn = '"' . str_replace('"', '""', (string) $idxName) . '"';
            $this->connection->execute("CREATE {$uniqueKw}INDEX IF NOT EXISTS {$qn} ON {$qt}{$usingSql} ({$colList}){$whereSql}");
        }
    }

    /**
     * GIN index on a tsvector / jsonb / array column (PostgreSQL). Pass an operator
     * class such as 'gin_trgm_ops' for trigram indexes (requires the pg_trgm
     * extension — see createExtension()). Other drivers get a plain index.
     *
     * @param string      $table
     * @param string      $column
     * @param string|null $name     Index name; default idx_{table}_{column}_gin
     * @param string|null $opclass  e.g. 'gin_trgm_ops', 'jsonb_path_ops'
     */
    public function ginIndex($table, $column, $name = null, ?string $opclass = null)
    {
        $this->addIndex($table, $column, $name ?? 'idx_' . $table . '_' . $column . '_gin', false, null, 'gin', $opclass);
    }

    /**
     * CREATE EXTENSION IF NOT EXISTS (PostgreSQL). No-op on other drivers so
     * migrations stay portable. Requires a role allowed to create extensions.
     */
    public function createExtension(string $name): void
    {
        if ($this->connection->getTypeId() !== DatabaseConnection::CONNTYPE_POSTGRES) {
            return;
        }
        $this->connection->execute('CREATE EXTENSION IF NOT EXISTS "' . str_replace('"', '', $name) . '"');
    }

    /**
     * Drop an index by name.
     *
     * MySQL requires the table name; PostgreSQL and SQLite drop by index name globally.
     * MSSQL uses DROP INDEX name ON table.
     *
     * @param string $table
     * @param string $name  Index name (as given to addIndex() or auto-generated)
     */
    public function dropIndex($table, $name)
    {
        $typeId = $this->connection->getTypeId();
        $qt     = $this->_quoteTable($table);

        if ($typeId === DatabaseConnection::CONNTYPE_MYSQL) {
            $this->connection->execute('ALTER TABLE ' . $qt . ' DROP INDEX ' . $this->_quoteColumn($name));
        } elseif ($typeId === DatabaseConnection::CONNTYPE_MSSQL) {
            $qn = '[' . str_replace(']', ']]', $name) . ']';
            $this->connection->execute("DROP INDEX {$qn} ON {$qt}");
        } else {
            // PostgreSQL, SQLite
            $qn = '"' . str_replace('"', '""', (string) $name) . '"';
            $this->connection->execute("DROP INDEX IF EXISTS {$qn}");
        }
    }

    // ── Foreign keys ─────────────────────────────────────────────────────────

    /**
     * Add a foreign key constraint to an existing table.
     *
     * SQLite does not support ALTER TABLE ADD CONSTRAINT — throws TaphraException.
     * Define foreign keys inside create() for SQLite or recreate the table manually.
     *
     * @param string      $table          Table that holds the FK column
     * @param string      $column         Foreign key column
     * @param string      $refTable       Referenced table
     * @param string      $refColumn      Referenced column (typically 'id')
     * @param string      $onDelete       CASCADE | RESTRICT | SET NULL | NO ACTION (default RESTRICT)
     * @param string      $onUpdate       CASCADE | RESTRICT | SET NULL | NO ACTION (default RESTRICT)
     * @param string|null $name           Constraint name; auto-generated as fk_{table}_{column} if null
     */
    public function addForeignKey($table, $column, $refTable, $refColumn = 'id', $onDelete = 'RESTRICT', $onUpdate = 'RESTRICT', $name = null)
    {
        $typeId = $this->connection->getTypeId();

        if ($typeId === DatabaseConnection::CONNTYPE_SQLITE) {
            throw new \InvalidArgumentException(
                'SQLite does not support adding foreign keys via ALTER TABLE. ' .
                'Define the FOREIGN KEY inside create() or recreate the table.'
            );
        }

        $qt  = $this->_quoteTable($table);
        $qc  = $this->_quoteColumn($column);
        $qrt = $this->_quoteTable($refTable);
        $qrc = $this->_quoteColumn($refColumn);
        $qn  = $this->_quoteColumn($name ?? 'fk_' . $table . '_' . $column);

        $onDelete = strtoupper($onDelete);
        $onUpdate = strtoupper($onUpdate);

        $this->connection->execute(
            "ALTER TABLE {$qt} ADD CONSTRAINT {$qn} "
            . "FOREIGN KEY ({$qc}) REFERENCES {$qrt} ({$qrc}) "
            . "ON DELETE {$onDelete} ON UPDATE {$onUpdate}"
        );
    }

    // ── Introspection ────────────────────────────────────────────────────────

    /**
     * Check if a table exists.
     * @return bool
     */
    public function hasTable($table)
    {
        try {
            $schema = $this->connection->getSchema($table);
            return !empty($schema);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Check if a column exists on a table.
     *
     * Uses the same getSchema() call as hasTable(); handles the most common
     * return formats (keyed by column name, or rows with 'Field'/'column_name'/'name' keys).
     *
     * @param string $table
     * @param string $column
     * @return bool
     */
    public function hasColumn($table, $column)
    {
        try {
            $schema = $this->connection->getSchema($table);
            if (empty($schema)) {
                return false;
            }
            // Check if schema is keyed by column name (some drivers use this)
            if (isset($schema[$column])) {
                return true;
            }
            // Check rows with various column-name key formats
            foreach ($schema as $col) {
                if (!is_array($col)) {
                    continue;
                }
                $found = $col['Field'] ?? $col['column_name'] ?? $col['COLUMN_NAME'] ?? $col['name'] ?? null;
                if ($found === $column) {
                    return true;
                }
            }
            return false;
        } catch (\Exception $e) {
            return false;
        }
    }

    // ── Vector index ─────────────────────────────────────────────────────────

    /**
     * Create an HNSW or IVFFlat index on a pgvector column.
     *
     * This is a no-op on non-Postgres connections so it is safe to call
     * unconditionally in migrations that target multiple database types.
     *
     * HNSW indexes are faster at query time and don't require a training step;
     * IVFFlat indexes build faster but need `lists` to be tuned to the dataset
     * size.  HNSW is the right default for most applications.
     *
     * @param string $table
     * @param string $column
     * @param string $indexType  'hnsw' (default) or 'ivfflat'
     * @param string $operator   'vector_cosine_ops' (default), 'vector_l2_ops', 'vector_ip_ops'
     */
    public function vectorIndex($table, $column, $indexType = 'hnsw', $operator = 'vector_cosine_ops')
    {
        if ($this->connection->getTypeId() !== DatabaseConnection::CONNTYPE_POSTGRES) {
            return; // pgvector only available on PostgreSQL
        }

        $qt   = '"' . str_replace('"', '""', (string) $table) . '"';
        $qc   = '"' . str_replace('"', '""', (string) $column) . '"';
        $name = '"' . str_replace('"', '""', (string) $table . '_' . $column . '_' . $indexType . '_idx') . '"';
        $type = strtolower($indexType) === 'ivfflat' ? 'ivfflat' : 'hnsw';

        $this->connection->execute(
            "CREATE INDEX IF NOT EXISTS {$name} ON {$qt} USING {$type} ({$qc} {$operator})"
        );
    }

    // ── Private helpers ──────────────────────────────────────────────────────

    private function _quoteTable($table)
    {
        $typeId = $this->connection->getTypeId();
        if ($typeId === DatabaseConnection::CONNTYPE_POSTGRES || $typeId === DatabaseConnection::CONNTYPE_SQLITE) {
            return '"' . str_replace('"', '""', (string) $table) . '"';
        }
        if ($typeId === DatabaseConnection::CONNTYPE_MSSQL) {
            return '[' . str_replace(']', ']]', $table) . ']';
        }
        return '`' . str_replace('`', '``', (string) $table) . '`';
    }

    /**
     * Quote a column name for the connection's driver, doubling any quote
     * character in it. A dotted name is quoted as a single identifier.
     */
    private function _quoteColumn($column)
    {
        $typeId = $this->connection->getTypeId();
        if ($typeId === DatabaseConnection::CONNTYPE_POSTGRES || $typeId === DatabaseConnection::CONNTYPE_SQLITE) {
            return '"' . str_replace('"', '""', (string) $column) . '"';
        }
        if ($typeId === DatabaseConnection::CONNTYPE_MSSQL) {
            return '[' . str_replace(']', ']]', $column) . ']';
        }
        return '`' . str_replace('`', '``', (string) $column) . '`';
    }
}
