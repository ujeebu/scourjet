<?php
namespace Taphra;

/*
Taphra (https://github.com/taphra/taphra)

*/
interface KeyValConnectionInterface  {

  /**
   * Set up the connection with these settings. $database is the database to
   * use (for Redis, a database index); $extraParams holds driver options (for
   * RedisConnection, "option.*" and "param.*" keys go to the Predis client).
   */
  function __construct($host = false, $port = false,$database='',$charset='utf8', $username = '', $password = '',$persistent=true,$extraParams=[]);
  /** Connect with these settings; a false $port means the driver's default port. */
  function connect($host,$port = false,$database='',$charset='utf8',$username="",$password="",$persistent=true,$extraParams=[]);

  /** Switch to another database on the same server (for Redis, a database index). */
  function selectDB($database);
  /**
   * Create a database. Drivers that have no such operation throw DbException
   * (RedisConnection does).
   */
  function createDB($database);
  /**
   * Drop $database, or the current one when it is false. Drivers that have no
   * such operation throw DbException (RedisConnection does).
   */
  function dropDB($database=false);

  /**
   * The driver's own client object (for Redis, the Predis\Client), for
   * features this interface does not cover.
   */
  function getRawConnection();

}
