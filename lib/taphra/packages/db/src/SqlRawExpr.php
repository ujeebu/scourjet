<?php
namespace Taphra;

/**
 * Wraps a raw SQL fragment so it is rendered unquoted when used as a value
 * in a Criteria condition.
 *
 * Without this wrapper, any value passed to Criteria is treated as a string
 * literal and wrapped in quotes by DatabaseConnection::formCondition().
 * SqlRawExpr bypasses quoting so you can express server-side SQL functions
 * and column references as Criteria values:
 *
 *   // Renders: expires <= NOW()  (not  expires <= 'NOW()')
 *   new Criteria('expires', '<=', new SqlRawExpr('NOW()'))
 *
 *   // Readable via SqlDatabaseConnection::now():
 *   new Criteria('expires', '<=', $conn->now())
 *
 *   // Upsert EXCLUDED reference — generated internally by the adapters:
 *   new Criteria('col', '=', new SqlRawExpr('EXCLUDED.col'))
 */
class SqlRawExpr
{
    /** @var string The raw SQL fragment to embed verbatim. */
    public $sql;

    /**
     * Wrap a SQL fragment.
     *
     * @param string $sql  Raw SQL, emitted as is: never build it from user input.
     */
    public function __construct(string $sql)
    {
        $this->sql = $sql;
    }
}
