<?php
namespace Taphra;

/*

Taphra (http://www.taphra.com)

*/
interface DocConnectionInterface  {

  function __construct($host = false, $port = false, $name='',$charset='utf8', $username = '', $password = '',$persistent=true,$extraParams=[]);

  function connect($host,$port = false,$name='',$charset='utf8',$username="",$password="",$persistent=true,$extraParams=[]);

  function selectDB($database);
  function createDB($database);
  function dropDB($database=false);

  function getRawConnection();

  function parseConditions($conditions);
}
