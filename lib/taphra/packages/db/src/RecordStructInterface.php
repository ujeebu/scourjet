<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/

interface RecordStructInterface  {

  //insert,update,delete,getkey,find,findbykey,findcount

  public function find($conditions,$object,$links=array(),$limit=0,$offset=0,$orderField=false,$order=false);
  /**
   * Number of records in $object (a collection or key namespace) that match
   * $conditions; empty conditions count every record.
   */
  public function findCount($conditions, $object,$links=array());

  /**
   * Insert a record (a field => value array) into $object. Returns what the
   * driver reports.
   */
  public function insert($data,$object);
  /**
   * Set the fields in $data on the records of $object that match $conditions.
   * Note the order: data first, then conditions.
   */
  public function update($data,$conditions,$object,$links=array());
  /** Delete the records of $object that match $conditions. */
  public function delete($conditions,$object);

  //public function getKey();

  public function link(RecordStructInterface $rec,$relationship=array());
}
