<?php
namespace Taphra;

/*
Taphra (https://github.com/taphra/taphra)

*/
interface KeyStructInterface  {

  /**
   * Store $data under $key, replacing any earlier value. With a $ttl other
   * than 0, the key expires after $ttl seconds.
   */
  public function updateByKey($key,$data,$ttl=0);
  /**
   * Delete $key. Returns what the driver reports (for Redis, the number of
   * keys removed).
   */
  public function deleteByKey($key);
  /** The value stored under $key, or null when there is none. */
  public function findByKey($key);

}
