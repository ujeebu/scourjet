<?php
namespace Taphra;

use Taphra\DbObject;
use Taphra\CriteriaGroup;
use Taphra\Db\DbException;

/*

Taphra (https://github.com/taphra/taphra)

*/
class Criteria extends DbObject implements \Countable {

  const CONNECTOR_OR  = 1;
  const CONNECTOR_AND = 2;
  const CONNECTOR_XOR = 3;

  public $field;
  public $operator;
  public $value;

  public $connector;

  /**
   * Start a set of conditions, optionally with a first one (same forms as
   * add()). $connector (CONNECTOR_AND, CONNECTOR_OR or CONNECTOR_XOR) joins
   * the conditions at this level.
   *
   * The default operator here is '', which makes a string $fieldOrCondition a
   * raw SQL expression; add() defaults to '='.
   */
  function __construct($fieldOrCondition = "", $operator = '', $value = '', $connector = self::CONNECTOR_AND) {

    $this->connector = $connector;

    if ($fieldOrCondition) {
      $this->add($fieldOrCondition,$operator,$value);
    }

  }

  /**
   *
   * @param mixed $fieldOrCondition either Criteria obj, associative array of field=>value, or indexed array(expr,...)
   * @param <type> $operator default is =
   * @param <type> $value
   * @param <type> $connector
   */
  function add($fieldOrCondition, $operator = '=', $value = '') {

    if (is_array($fieldOrCondition)) {
      // Associative entries are column => value conditions: the key must be a
      // column name (table.column allowed) and the value is always bound.
      // Integer-keyed entries may only be nested Criteria objects.
      foreach($fieldOrCondition as $f=>$v) {
        if (is_int($f)) {
          if ($v instanceof Criteria) {
            $this->add($v);
          } else {
            throw new DbException('Invalid condition', 'Condition arrays need column-name keys; pass raw SQL as a string or a Criteria');
          }
        } else {
          DatabaseConnection::assertIdentifier($f);
          if ($v === null) {
            $this->add($f, 'IS NULL', null);
          } elseif (is_array($v)) {
            $this->add($f, 'IN', $v);
          } else {
            $this->add($f, '=', $v);
          }
        }
      }
    } elseif ( $fieldOrCondition instanceof  Criteria ) {
      $this->field[] = $fieldOrCondition;
      $this->operator[] = '';
      $this->value[] = '';
    } else {
      $this->field[] = $fieldOrCondition;
      $this->operator[] = $operator;
      $this->value[] = $value;
    }

  }

  /**
   * Add a grouped sub-expression.
   *
   * Example:
   *   $c->addGroup('OR', function (Criteria $g) {
   *       $g->add('role', '=', 'admin');
   *       $g->add('role', '=', 'moderator');
   *   }, 'AND');
   *
   * @param string   $innerConnector Connector used WITHIN the group ('AND' or 'OR')
   * @param callable $builder        fn(Criteria $group): void
   * @param string   $outerConnector How this group joins the preceding condition ('AND' or 'OR')
   * @return $this
   */
  public function addGroup($innerConnector, callable $builder, $outerConnector = 'AND')
  {
      $inner = new Criteria();
      $inner->connector = ($innerConnector === 'OR') ? self::CONNECTOR_OR : self::CONNECTOR_AND;
      $builder($inner);
      $group = new CriteriaGroup($innerConnector, $outerConnector, $inner);
      $this->field[]    = $group;
      $this->operator[] = '';
      $this->value[]    = '';
      return $this;
  }

  /**
   * Shorthand for addGroup('OR', $builder, 'AND') — adds an OR-group joined by AND.
   * Produces: ... AND (a OR b OR c)
   */
  public function orGroup(callable $builder)
  {
      return $this->addGroup('OR', $builder, 'AND');
  }

  /**
   * Shorthand for addGroup('AND', $builder, 'OR') — adds an AND-group joined by OR.
   * Produces: ... OR (a AND b AND c)
   */
  public function andGroup(callable $builder)
  {
      return $this->addGroup('AND', $builder, 'OR');
  }

  /**
   * convert condition to string
   * @return string
   */
  function toString(DatabaseConnection $connection) {
    return $connection->criteriaToString($this);
  }

  /** Number of conditions at this level (a nested Criteria or group counts as one). */
  public function count(): int {
    return !empty($this->field) ? count($this->field) : 0;
  }

  /**
   * The conditions as a list, one entry per condition: ['field' => ...,
   * 'operator' => ..., 'value' => ...], or ['group' => CriteriaGroup] for a
   * group added with addGroup(). A nested Criteria is an entry whose field is
   * that Criteria, with an empty operator and value.
   *
   * @return list<array<string, mixed>>
   */
  function toArray() {
    $arr = array();
    if (!empty($this->field)) {
      foreach($this->field as $i=>$f) {
        if ($f instanceof CriteriaGroup) {
          $arr[] = ['group' => $f];
        } else {
          $arr[] = array("field"=>$f,"operator"=>$this->operator[$i],"value"=>$this->value[$i]);
        }
      }
    }

    return $arr;
  }

}
