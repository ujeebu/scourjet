<?php
namespace Taphra;

/**
 * Represents a single column in a TableBlueprint.
 * Methods return $this for chaining.
 */
class ColumnDefinition
{
    /** @var string */
    private $name;

    /** @var string internal type token */
    private $type;

    /** @var array */
    private $attrs;

    /** @var bool */
    private $nullable = false;

    /** @var mixed */
    private $default = null;

    /** @var bool */
    private $hasDefault = false;

    /** @var bool */
    private $unique = false;

    /** @var bool */
    private $index = false;

    /** @var bool */
    private $primary = false;

    /** @var bool */
    private $unsigned = false;

    /** @var string */
    private $comment = '';

    public function __construct($name, $type, array $attrs = [])
    {
        $this->name  = $name;
        $this->type  = $type;
        $this->attrs = $attrs;
    }

    public function nullable()
    {
        $this->nullable = true;
        return $this;
    }

    public function default($value)
    {
        $this->default    = $value;
        $this->hasDefault = true;
        return $this;
    }

    public function unique()
    {
        $this->unique = true;
        return $this;
    }

    public function index()
    {
        $this->index = true;
        return $this;
    }

    /**
     * Mark this column as the table's PRIMARY KEY (non-auto-increment).
     * Use id() instead when you want an auto-increment PK.
     */
    public function primary()
    {
        $this->primary = true;
        return $this;
    }

    /**
     * Mark this column as UNSIGNED (MySQL only; ignored on other drivers).
     */
    public function unsigned()
    {
        $this->unsigned = true;
        return $this;
    }

    /**
     * Add an inline COMMENT to this column (MySQL only; ignored on other drivers).
     * PostgreSQL and MSSQL use separate COMMENT ON COLUMN statements.
     */
    public function comment(string $text)
    {
        $this->comment = $text;
        return $this;
    }

    public function getName()    { return $this->name; }
    public function getType()    { return $this->type; }
    public function isUnique()   { return $this->unique; }
    public function isIndexed()  { return $this->index; }
    public function isPrimary()  { return $this->primary; }
    public function isNullable() { return $this->nullable; }
    public function hasDefaultValue() { return $this->hasDefault; }
    public function getDefaultValue() { return $this->default; }

    /**
     * Return just the SQL type string for this column (no NULL/DEFAULT/PRIMARY KEY modifiers).
     * Used by TableBlueprint::toAlterModifyDDL() for PostgreSQL ALTER COLUMN TYPE.
     *
     * @param int $typeId DatabaseConnection::CONNTYPE_*
     * @return string
     */
    public function toTypeSQL($typeId)
    {
        return $this->_mapType($this->type, $typeId);
    }

    /**
     * Return the SQL literal representation of this column's default value,
     * or null when no default has been set.
     *
     * @return string|null
     */
    public function getDefaultSQL()
    {
        if (!$this->hasDefault) {
            return null;
        }
        return $this->_renderDefault($this->default);
    }

    /**
     * Render this column to a SQL fragment for a given DB type.
     * @param int $typeId DatabaseConnection::CONNTYPE_*
     * @return string
     */
    public function toSQL($typeId)
    {
        $q    = $this->_quoteCol($this->name, $typeId);
        $sqlT = $this->_mapType($this->type, $typeId);

        // UNSIGNED modifier — MySQL only; silently ignored on PG/SQLite/MSSQL
        if ($this->unsigned && $typeId === DatabaseConnection::CONNTYPE_MYSQL) {
            $sqlT .= ' UNSIGNED';
        }

        $def = "$q $sqlT";

        if (!$this->nullable && $this->type !== 'AUTOINCREMENT_PK') {
            $def .= ' NOT NULL';
        } elseif ($this->nullable) {
            $def .= ' NULL';
        }

        if ($this->hasDefault) {
            $def .= ' DEFAULT ' . $this->_renderDefault($this->default);
        }

        if ($this->primary && $this->type !== 'AUTOINCREMENT_PK') {
            $def .= ' PRIMARY KEY';
        }

        // Inline COMMENT — MySQL only; PG/MSSQL need separate COMMENT ON COLUMN statements
        if ($this->comment !== '' && $typeId === DatabaseConnection::CONNTYPE_MYSQL) {
            $def .= " COMMENT '" . str_replace("'", "''", $this->comment) . "'";
        }

        return $def;
    }

    private function _renderDefault($val)
    {
        if ($val === null)   return 'NULL';
        if (is_bool($val))  return $val ? '1' : '0';
        if (is_int($val) || is_float($val)) return (string)$val;
        return "'" . addslashes((string)$val) . "'";
    }

    private function _quoteCol($name, $typeId)
    {
        if ($typeId === DatabaseConnection::CONNTYPE_POSTGRES || $typeId === DatabaseConnection::CONNTYPE_SQLITE) {
            return '"' . addslashes($name) . '"';
        }
        if ($typeId === DatabaseConnection::CONNTYPE_MSSQL) {
            return '[' . str_replace(']', ']]', $name) . ']';
        }
        return '`' . addslashes($name) . '`';
    }

    private function _mapType($type, $typeId)
    {
        $pg     = ($typeId === DatabaseConnection::CONNTYPE_POSTGRES);
        $sqlite = ($typeId === DatabaseConnection::CONNTYPE_SQLITE);
        $mssql  = ($typeId === DatabaseConnection::CONNTYPE_MSSQL);

        switch ($type) {
            case 'AUTOINCREMENT_PK':
                if ($pg)     return 'SERIAL PRIMARY KEY';
                if ($sqlite) return 'INTEGER PRIMARY KEY AUTOINCREMENT';
                if ($mssql)  return 'INT IDENTITY(1,1) PRIMARY KEY';
                return 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY'; // MySQL

            case 'VARCHAR':
                $len = isset($this->attrs['length']) ? $this->attrs['length'] : 255;
                if ($mssql) return "NVARCHAR({$len})";
                return "VARCHAR({$len})";

            case 'CHAR':
                $len = isset($this->attrs['length']) ? $this->attrs['length'] : 1;
                if ($mssql) return "NCHAR({$len})";
                return "CHAR({$len})";

            case 'TEXT':
                if ($mssql) return 'NVARCHAR(MAX)';
                return 'TEXT';

            case 'MEDIUMTEXT':
                if ($mssql || $pg || $sqlite) return 'TEXT';
                return 'MEDIUMTEXT'; // MySQL only

            case 'LONGTEXT':
                if ($mssql) return 'NVARCHAR(MAX)';
                if ($pg || $sqlite) return 'TEXT';
                return 'LONGTEXT'; // MySQL only

            case 'INTEGER':
                if ($pg) return 'INTEGER';
                return 'INT';

            case 'BIGINT':
                return 'BIGINT';

            case 'TINYINT':
                if ($pg)     return 'SMALLINT';
                if ($sqlite) return 'INTEGER';
                return 'TINYINT'; // MySQL, MSSQL

            case 'DOUBLE':
                if ($pg)     return 'DOUBLE PRECISION';
                if ($sqlite) return 'REAL';
                return 'DOUBLE'; // MySQL, MSSQL

            case 'BOOLEAN':
                if ($pg)     return 'BOOLEAN';
                if ($sqlite) return 'INTEGER'; // SQLite uses 0/1
                if ($mssql)  return 'BIT';
                return 'TINYINT(1)'; // MySQL

            case 'FLOAT':
                return 'FLOAT';

            case 'DECIMAL':
                $p = isset($this->attrs['precision']) ? $this->attrs['precision'] : 10;
                $s = isset($this->attrs['scale']) ? $this->attrs['scale'] : 2;
                return "DECIMAL({$p},{$s})";

            case 'DATETIME':
                if ($pg) return 'TIMESTAMP';
                return 'DATETIME';

            case 'TIMESTAMP':
                if ($pg)     return 'TIMESTAMPTZ'; // with time zone
                if ($sqlite) return 'TEXT';
                if ($mssql)  return 'DATETIME2';
                return 'TIMESTAMP'; // MySQL

            case 'DATE':
                return 'DATE';

            case 'TIME':
                if ($sqlite) return 'TEXT';
                return 'TIME'; // MySQL, PostgreSQL, MSSQL

            case 'JSON':
                if ($sqlite) return 'TEXT'; // SQLite stores JSON as TEXT
                if ($mssql)  return 'NVARCHAR(MAX)';
                return 'JSON';

            case 'JSONB':
                if ($pg)     return 'JSONB';
                if ($sqlite) return 'TEXT';
                if ($mssql)  return 'NVARCHAR(MAX)';
                return 'JSON'; // MySQL has no JSONB; use JSON

            case 'UUID':
                if ($pg)     return 'UUID';
                if ($mssql)  return 'UNIQUEIDENTIFIER';
                if ($sqlite) return 'TEXT';
                return 'CHAR(36)'; // MySQL

            case 'ENUM':
                $vals = isset($this->attrs['values']) ? $this->attrs['values'] : [];
                if ($pg || $sqlite) return 'TEXT'; // enforce via CHECK constraint separately
                if ($mssql)         return 'NVARCHAR(255)'; // enforce via CHECK constraint separately
                // MySQL native ENUM
                $quoted = array_map(fn($v) => "'" . str_replace("'", "''", $v) . "'", $vals);
                return 'ENUM(' . implode(', ', $quoted) . ')';

            case 'BLOB':
                if ($pg)    return 'BYTEA';
                if ($mssql) return 'VARBINARY(MAX)';
                return 'BLOB';

            case 'VECTOR':
                // pgvector native type — falls back to TEXT on non-Postgres
                $dims = isset($this->attrs['dimensions']) ? (int) $this->attrs['dimensions'] : 1536;
                if ($pg) return "vector({$dims})";
                return 'TEXT'; // store as JSON text on MySQL/SQLite/MSSQL

            default:
                return $type;
        }
    }
}
