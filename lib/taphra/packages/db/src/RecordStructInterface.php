<?php
namespace Taphra;

/*

Taphra (http://www.taphra.com)

*/

interface RecordStructInterface  {

  //insert,update,delete,getkey,find,findbykey,findcount

  public function find($conditions,$object,$links=array(),$limit=0,$offset=0,$orderField=false,$order=false);
  public function findCount($conditions, $object,$links=array());

  public function insert($data,$object);
  public function update($data,$conditions,$object,$links=array());
  public function delete($conditions,$object);

  //public function getKey();

  public function link(RecordStructInterface $rec,$relationship=array());
}
