<?php
namespace Taphra;

/*
Taphra (http://www.taphra.com)

*/
interface KeyStructInterface  {

  public function updateByKey($key,$data,$ttl=0);
  public function deleteByKey($key);
  public function findByKey($key);

}
