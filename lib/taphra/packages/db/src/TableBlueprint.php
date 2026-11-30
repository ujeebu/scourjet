<?php
namespace Taphra;

/**
 * Fluent column definition builder for SchemaBuilder.
 *
 * Each column method returns a ColumnDefinition so you can chain
 * ->nullable(), ->default($val), ->unique(), ->index(), ->unsigned(), ->comment().
 *
 * DDL generation methods:
 *   toCreateDDL($typeId)           — CREATE TABLE statement
 *   toCreateIndexDDL($typeId)      — standalone CREATE INDEX statements (non-MySQL)
 *   toAlterAddDDL($typeId)         — ALTER TABLE … ADD COLUMN statements
 *   toAlterModifyDDL($typeId)      — ALTER TABLE … MODIFY/ALTER COLUMN statements
 */
class TableBlueprint
{
    /** @var string */
    protected $table;

    /** @var ColumnDefinition[] */
    protected $columns = [];

    /** @var array<string, mixed> extra table options */
    protected $options = [];

    /** Start the column list for $table. */
    public function __construct($table)
    {
        $this->table = $table;
    }

    // ── Column type methods ──────────────────────────────────────────────────

    /** Auto-increment primary key named 'id' */
    public function id($name = 'id')
    {
        return $this->addColumn($name, 'AUTOINCREMENT_PK');
    }

    /** VARCHAR column of up to $length characters (MSSQL: NVARCHAR). */
    public function string($name, $length = 255)
    {
        return $this->addColumn($name, 'VARCHAR', ['length' => $length]);
    }

    /** Fixed-length CHAR column. */
    public function char($name, $length = 1)
    {
        return $this->addColumn($name, 'CHAR', ['length' => $length]);
    }

    /** TEXT column (MSSQL: NVARCHAR(MAX)). */
    public function text($name)
    {
        return $this->addColumn($name, 'TEXT');
    }

    /** Medium-length text (MySQL: MEDIUMTEXT; others: TEXT). */
    public function mediumText($name)
    {
        return $this->addColumn($name, 'MEDIUMTEXT');
    }

    /** Long text (MySQL: LONGTEXT; MSSQL: NVARCHAR(MAX); others: TEXT). */
    public function longText($name)
    {
        return $this->addColumn($name, 'LONGTEXT');
    }

    /** INT column (PostgreSQL: INTEGER). */
    public function integer($name)
    {
        return $this->addColumn($name, 'INTEGER');
    }

    /** BIGINT column. */
    public function bigInteger($name)
    {
        return $this->addColumn($name, 'BIGINT');
    }

    /** Small integer (MySQL/MSSQL: TINYINT; PostgreSQL: SMALLINT; SQLite: INTEGER). */
    public function tinyInteger($name)
    {
        return $this->addColumn($name, 'TINYINT');
    }

    /** Boolean column (MySQL: TINYINT(1); PostgreSQL: BOOLEAN; SQLite: INTEGER; MSSQL: BIT). */
    public function boolean($name)
    {
        return $this->addColumn($name, 'BOOLEAN');
    }

    /** FLOAT column. */
    public function float($name)
    {
        return $this->addColumn($name, 'FLOAT');
    }

    /** Double precision float (PostgreSQL: DOUBLE PRECISION; SQLite: REAL; others: DOUBLE). */
    public function double($name)
    {
        return $this->addColumn($name, 'DOUBLE');
    }

    /** DECIMAL column of $precision digits in all, $scale of them after the point. */
    public function decimal($name, $precision = 10, $scale = 2)
    {
        return $this->addColumn($name, 'DECIMAL', ['precision' => $precision, 'scale' => $scale]);
    }

    /** DATETIME column, without time zone (PostgreSQL: TIMESTAMP). */
    public function dateTime($name)
    {
        return $this->addColumn($name, 'DATETIME');
    }

    /**
     * TIMESTAMP column (MySQL: TIMESTAMP; PostgreSQL: TIMESTAMPTZ; MSSQL: DATETIME2; SQLite: TEXT).
     * MySQL TIMESTAMP auto-initialises/updates for the first column if not explicitly set.
     * Use dateTime() when you want MySQL DATETIME semantics.
     */
    public function timestamp($name)
    {
        return $this->addColumn($name, 'TIMESTAMP');
    }

    /** DATE column. */
    public function date($name)
    {
        return $this->addColumn($name, 'DATE');
    }

    /** TIME column (SQLite stores as TEXT). */
    public function time($name)
    {
        return $this->addColumn($name, 'TIME');
    }

    /** JSON column (SQLite: TEXT; MSSQL: NVARCHAR(MAX)). */
    public function json($name)
    {
        return $this->addColumn($name, 'JSON');
    }

    /**
     * Binary JSON column (PostgreSQL: JSONB; others fall back to JSON/TEXT/NVARCHAR(MAX)).
     * Only PostgreSQL supports the JSONB type natively; other drivers silently degrade.
     */
    public function jsonb($name)
    {
        return $this->addColumn($name, 'JSONB');
    }

    /**
     * Full-text search vector column (PostgreSQL: TSVECTOR; others degrade to TEXT).
     * Usually combined with ->generatedAs("to_tsvector('english', ...)") and
     * SchemaBuilder::ginIndex().
     */
    public function tsvector($name)
    {
        return $this->addColumn($name, 'TSVECTOR');
    }

    /**
     * UUID / GUID column (PostgreSQL: UUID; MSSQL: UNIQUEIDENTIFIER; MySQL: CHAR(36); SQLite: TEXT).
     */
    public function uuid($name)
    {
        return $this->addColumn($name, 'UUID');
    }

    /**
     * ENUM column (MySQL: native ENUM; others: TEXT/NVARCHAR without constraint).
     * Add a CHECK constraint manually on PG/MSSQL/SQLite when value enforcement is needed.
     *
     * @param string   $name
     * @param string[] $values  Allowed values
     */
    public function enum($name, array $values)
    {
        return $this->addColumn($name, 'ENUM', ['values' => $values]);
    }

    /** Binary column (BLOB; PostgreSQL: BYTEA; MSSQL: VARBINARY(MAX)). */
    public function binary($name)
    {
        return $this->addColumn($name, 'BLOB');
    }

    /**
     * pgvector vector column (PostgreSQL only).
     *
     * Stores a fixed-dimension floating-point vector in a native pgvector
     * column.  Falls back to TEXT on non-Postgres databases so migrations
     * don't break on SQLite/MySQL (embeddings stored as JSON text).
     *
     * Requires the pgvector extension in Postgres:
     *   CREATE EXTENSION IF NOT EXISTS vector;
     *
     * @param string $name
     * @param int    $dimensions  Vector dimensionality (default 1536)
     */
    public function vector($name, $dimensions = 1536)
    {
        return $this->addColumn($name, 'VECTOR', ['dimensions' => $dimensions]);
    }

    /**
     * Adds created_at and updated_at DATETIME columns, both nullable.
     */
    public function timestamps()
    {
        $this->dateTime('created_at')->nullable();
        $this->dateTime('updated_at')->nullable();
        return $this;
    }

    /**
     * Adds deleted_at DATETIME nullable (soft deletes).
     */
    public function softDeletes()
    {
        $this->dateTime('deleted_at')->nullable();
        return $this;
    }

    /**
     * Append a column with an internal type token (see ColumnDefinition) and
     * return it for chaining. An unknown token is used as the SQL type as is.
     */
    protected function addColumn($name, $type, array $attrs = [])
    {
        $col = new ColumnDefinition($name, $type, $attrs);
        $this->columns[] = $col;
        return $col;
    }

    /** @return ColumnDefinition[] */
    public function getColumns()
    {
        return $this->columns;
    }

    /** The table name. */
    public function getTable()
    {
        return $this->table;
    }

    // ── DDL generators ───────────────────────────────────────────────────────

    /**
     * Generate CREATE TABLE DDL for a given connection type.
     * @param int $typeId DatabaseConnection::CONNTYPE_*
     * @return string
     */
    public function toCreateDDL($typeId)
    {
        $cols  = [];
        $extra = [];

        foreach ($this->columns as $col) {
            $cols[] = $col->toSQL($typeId);
            if ($col->isUnique()) {
                $extra[] = "UNIQUE (" . $this->_q($col->getName(), $typeId) . ")";
            }
            // MySQL supports inline INDEX inside CREATE TABLE; other drivers need separate statements.
            if ($col->isIndexed() && $typeId === DatabaseConnection::CONNTYPE_MYSQL) {
                $extra[] = "INDEX " . $this->_q('idx_' . $col->getName(), $typeId) . " (" . $this->_q($col->getName(), $typeId) . ")";
            }
        }

        $allDefs = array_merge($cols, $extra);
        $qt = $this->_quoteTable($typeId);

        return "CREATE TABLE {$qt} (\n  " . implode(",\n  ", $allDefs) . "\n)";
    }

    /**
     * Generate standalone CREATE INDEX statements for columns marked ->index()
     * on drivers that do not support inline INDEX inside CREATE TABLE (i.e. every
     * driver except MySQL).  Returns an empty array for MySQL since the indexes
     * are already emitted inline by toCreateDDL().
     *
     * @param int $typeId DatabaseConnection::CONNTYPE_*
     * @return string[]
     */
    public function toCreateIndexDDL($typeId)
    {
        if ($typeId === DatabaseConnection::CONNTYPE_MYSQL) {
            return []; // handled inline in toCreateDDL()
        }

        $stmts = [];
        $qt    = $this->_quoteTable($typeId);

        foreach ($this->columns as $col) {
            if (!$col->isIndexed()) {
                continue;
            }
            $name = 'idx_' . $this->table . '_' . $col->getName();
            $qc   = $this->_q($col->getName(), $typeId);

            if ($typeId === DatabaseConnection::CONNTYPE_MSSQL) {
                // MSSQL does not support IF NOT EXISTS for CREATE INDEX
                $stmts[] = "CREATE INDEX {$this->_q($name, $typeId)} ON {$qt} ({$qc})";
            } else {
                // PostgreSQL and SQLite both support IF NOT EXISTS
                $qn      = '"' . str_replace('"', '""', (string) $name) . '"';
                $stmts[] = "CREATE INDEX IF NOT EXISTS {$qn} ON {$qt} ({$qc})";
            }
        }

        return $stmts;
    }

    /**
     * Generate ALTER TABLE ... ADD COLUMN DDL statements (one per column).
     * @param int $typeId
     * @return string[]
     */
    public function toAlterAddDDL($typeId)
    {
        $stmts = [];
        $qt = $this->_quoteTable($typeId);
        foreach ($this->columns as $col) {
            $stmts[] = "ALTER TABLE {$qt} ADD COLUMN " . $col->toSQL($typeId);
        }
        return $stmts;
    }

    /**
     * Generate ALTER TABLE statements to modify existing columns.
     *
     * Driver differences:
     *   MySQL:  ALTER TABLE … MODIFY COLUMN (single statement per column)
     *   MSSQL:  ALTER TABLE … ALTER COLUMN (single statement; cannot change DEFAULT inline)
     *   PG:     Three statements per column: ALTER COLUMN TYPE … USING, SET/DROP NOT NULL,
     *           SET/DROP DEFAULT
     *   SQLite: Not supported; throws InvalidArgumentException
     *
     * @param int $typeId DatabaseConnection::CONNTYPE_*
     * @return string[]
     * @throws \InvalidArgumentException  On SQLite, or for a generated column (drop and re-add it).
     */
    public function toAlterModifyDDL($typeId)
    {
        $stmts  = [];
        $qt     = $this->_quoteTable($typeId);
        $pg     = ($typeId === DatabaseConnection::CONNTYPE_POSTGRES);
        $mssql  = ($typeId === DatabaseConnection::CONNTYPE_MSSQL);
        $sqlite = ($typeId === DatabaseConnection::CONNTYPE_SQLITE);

        foreach ($this->columns as $col) {
            if ($col->isGenerated()) {
                throw new \InvalidArgumentException(
                    'Generated columns cannot be modified in place. Drop and re-add the column.'
                );
            }
            if ($sqlite) {
                throw new \InvalidArgumentException(
                    'SQLite does not support ALTER TABLE MODIFY/ALTER COLUMN. ' .
                    'Recreate the table with the new schema.'
                );
            }

            $qc = $this->_q($col->getName(), $typeId);

            if ($pg) {
                // PostgreSQL requires separate statements for type, nullability, and default.
                $sqlType = $col->toTypeSQL($typeId);
                $stmts[] = "ALTER TABLE {$qt} ALTER COLUMN {$qc} TYPE {$sqlType} USING {$qc}::{$sqlType}";
                $stmts[] = $col->isNullable()
                    ? "ALTER TABLE {$qt} ALTER COLUMN {$qc} DROP NOT NULL"
                    : "ALTER TABLE {$qt} ALTER COLUMN {$qc} SET NOT NULL";
                $defaultSql = $col->getDefaultSQL($typeId);
                $stmts[] = $defaultSql !== null
                    ? "ALTER TABLE {$qt} ALTER COLUMN {$qc} SET DEFAULT {$defaultSql}"
                    : "ALTER TABLE {$qt} ALTER COLUMN {$qc} DROP DEFAULT";
            } elseif ($mssql) {
                $stmts[] = "ALTER TABLE {$qt} ALTER COLUMN " . $col->toSQL($typeId);
            } else {
                // MySQL
                $stmts[] = "ALTER TABLE {$qt} MODIFY COLUMN " . $col->toSQL($typeId);
            }
        }

        return $stmts;
    }

    // ── Quoting helpers ──────────────────────────────────────────────────────

    private function _quoteTable($typeId)
    {
        if ($typeId === DatabaseConnection::CONNTYPE_POSTGRES || $typeId === DatabaseConnection::CONNTYPE_SQLITE) {
            return '"' . str_replace('"', '""', (string) $this->table) . '"';
        }
        if ($typeId === DatabaseConnection::CONNTYPE_MSSQL) {
            return '[' . str_replace(']', ']]', $this->table) . ']';
        }
        return '`' . str_replace('`', '``', (string) $this->table) . '`';
    }

    /** Quote a column name for the driver, doubling any quote character in it. */
    private function _q($name, $typeId)
    {
        if ($typeId === DatabaseConnection::CONNTYPE_POSTGRES || $typeId === DatabaseConnection::CONNTYPE_SQLITE) {
            return '"' . str_replace('"', '""', (string) $name) . '"';
        }
        if ($typeId === DatabaseConnection::CONNTYPE_MSSQL) {
            return '[' . str_replace(']', ']]', $name) . ']';
        }
        return '`' . str_replace('`', '``', (string) $name) . '`';
    }
}
