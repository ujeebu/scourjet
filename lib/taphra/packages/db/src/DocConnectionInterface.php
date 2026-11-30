<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/
interface DocConnectionInterface  {

  /**
   * Set up the connection with these settings. $name is the database to use;
   * $extraParams holds driver options (for MongodbConnection, "param.*" keys
   * go to the connection URI and "option.*" keys to the driver).
   */
  function __construct($host = false, $port = false, $name='',$charset='utf8', $username = '', $password = '',$persistent=true,$extraParams=[]);

  /** Connect with these settings; a false $port means the driver's default port. */
  function connect($host,$port = false,$name='',$charset='utf8',$username="",$password="",$persistent=true,$extraParams=[]);

  /** Switch to another database on the same server. */
  function selectDB($database);
  /**
   * Create a database (MongodbConnection makes MongoDB create it now rather
   * than on the first write).
   */
  function createDB($database);
  /** Drop $database, or the current database when it is false. */
  function dropDB($database=false);

  /**
   * The driver's own client object (for MongoDB, the MongoDB\Client), for
   * features this interface does not cover.
   */
  function getRawConnection();

  /**
   * Translate a Criteria, or a field => value array, into the driver's own
   * filter (a MongoDB filter document for MongodbConnection). Empty conditions
   * give an empty filter, which matches every document.
   */
  function parseConditions($conditions);
}
