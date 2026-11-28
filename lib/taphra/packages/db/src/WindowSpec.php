<?php
namespace Taphra;

/**
 * Fluent builder for a SQL window function OVER() clause.
 *
 * Used with SqlQuery::selectWindow() to attach a window specification to
 * any aggregate or ranking expression.
 *
 * Example:
 *   $spec = (new WindowSpec())
 *       ->partitionBy('dept_id')
 *       ->orderBy('salary', 'DESC')
 *       ->rowsBetween('UNBOUNDED PRECEDING', 'CURRENT ROW');
 *
 *   $q->from('employees')
 *     ->selectWindow('RANK()', $spec, 'rnk');
 *   // → SELECT RANK() OVER (PARTITION BY dept_id ORDER BY salary DESC
 *   //         ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS `rnk`
 *   //         FROM `employees`
 */
class WindowSpec
{
    /** @var string[] */
    private $partitionBy = [];

    /** @var string[] */
    private $orderBy = [];

    /** @var string|null  e.g. "ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW" */
    private $frameClause = null;

    /**
     * Add one or more PARTITION BY columns.
     *
     * @param string ...$columns  Column names (passed through unquoted — use dot notation as needed)
     * @return $this
     */
    public function partitionBy(string ...$columns): self
    {
        foreach ($columns as $col) {
            $this->partitionBy[] = $col;
        }
        return $this;
    }

    /**
     * Add an ORDER BY expression to the window frame.
     *
     * @param string $column    Column or expression
     * @param string $direction 'ASC' (default) or 'DESC'
     * @return $this
     */
    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $this->orderBy[] = $column . ' ' . strtoupper($direction);
        return $this;
    }

    /**
     * Set a ROWS BETWEEN frame clause.
     *
     * @param string $start  e.g. 'UNBOUNDED PRECEDING', 'CURRENT ROW', '1 PRECEDING'
     * @param string $end    e.g. 'CURRENT ROW', 'UNBOUNDED FOLLOWING', '1 FOLLOWING'
     * @return $this
     */
    public function rowsBetween(string $start, string $end): self
    {
        $this->frameClause = 'ROWS BETWEEN ' . $start . ' AND ' . $end;
        return $this;
    }

    /**
     * Set a RANGE BETWEEN frame clause.
     *
     * @param string $start
     * @param string $end
     * @return $this
     */
    public function rangeBetween(string $start, string $end): self
    {
        $this->frameClause = 'RANGE BETWEEN ' . $start . ' AND ' . $end;
        return $this;
    }

    /**
     * Render the complete OVER(...) clause.
     *
     * @return string  e.g. "OVER (PARTITION BY dept_id ORDER BY salary DESC)"
     */
    public function toSql(): string
    {
        $parts = [];

        if (!empty($this->partitionBy)) {
            $parts[] = 'PARTITION BY ' . implode(', ', $this->partitionBy);
        }

        if (!empty($this->orderBy)) {
            $parts[] = 'ORDER BY ' . implode(', ', $this->orderBy);
        }

        if ($this->frameClause !== null) {
            $parts[] = $this->frameClause;
        }

        return 'OVER (' . implode(' ', $parts) . ')';
    }
}
