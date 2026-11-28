<?php
namespace Taphra;

use Taphra\DbObject;
use Taphra\CriteriaGroup;

/*

Taphra (http://www.taphra.com)

*/
class Criteria extends DbObject implements \Countable {

  const CONNECTOR_OR  = 1;
  const CONNECTOR_AND = 2;
  const CONNECTOR_XOR = 3;

  public $field;
  public $operator;
  public $value;

  public $connector;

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
      //associative or indexed array?
      foreach($fieldOrCondition as $f=>$v) {
        if (is_int($f))
          $this->add($v,'','');
        else
          $this->add($f,'',$v);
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

  /**
   *
   * @return array array with keys ('field','operator','value','connector') or ('group' => CriteriaGroup)
   */
  public function count(): int {
    return !empty($this->field) ? count($this->field) : 0;
  }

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
