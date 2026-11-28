<?php
namespace Taphra;

/**
 * A grouped sub-expression within a Criteria.
 *
 * Usage:
 *   $c = new Criteria();
 *   $c->add('status', '=', 'active');
 *   $c->addGroup('OR', function (Criteria $g) {
 *       $g->add('role', '=', 'admin');
 *       $g->add('role', '=', 'moderator');
 *   });
 *   // WHERE status = 'active' AND (role = 'admin' OR role = 'moderator')
 */
class CriteriaGroup
{
    /** @var string 'AND' or 'OR' — connector used between items inside this group */
    public $innerConnector;

    /** @var string 'AND' or 'OR' — how this group connects to the preceding condition */
    public $outerConnector;

    /** @var Criteria */
    public $criteria;

    /**
     * @param string   $innerConnector 'AND' or 'OR'
     * @param string   $outerConnector 'AND' or 'OR'
     * @param Criteria $criteria
     */
    public function __construct($innerConnector, $outerConnector, Criteria $criteria)
    {
        $this->innerConnector = strtoupper($innerConnector);
        $this->outerConnector = strtoupper($outerConnector);
        $this->criteria       = $criteria;
    }
}
