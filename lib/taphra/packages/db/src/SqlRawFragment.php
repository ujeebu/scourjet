<?php
namespace Taphra;

/**
 * A raw SQL fragment paired with PDO-style '?' placeholder bindings.
 *
 * Use with SqlQuery::whereRaw(), selectRaw(), and havingRaw() to inject
 * literal SQL that bypasses the Criteria builder.
 *
 * Collect all bindings for a query in placeholder order via SqlQuery::getBindings().
 *
 * Example:
 *   $q->whereRaw('age > ? AND score < ?', [18, 100]);
 *   $bindings = $q->getBindings(); // [18, 100]
 */
class SqlRawFragment
{
    /** @var string  SQL fragment, may contain '?' placeholders */
    public $sql;

    /** @var array  Ordered list of values corresponding to '?' placeholders */
    public $bindings;

    /**
     * @param string $sql      SQL fragment, e.g. 'expires_at > ?' or 'deleted_at IS NULL'
     * @param array  $bindings Values matching '?' placeholders in $sql, in order
     */
    public function __construct(string $sql, array $bindings = [])
    {
        $this->sql      = $sql;
        $this->bindings = $bindings;
    }
}
