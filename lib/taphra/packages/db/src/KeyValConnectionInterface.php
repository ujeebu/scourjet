<?php
namespace Taphra;

/*
Taphra (http://www.taphra.com)

*/
interface KeyValConnectionInterface  {

  function __construct($host = false, $port = false,$database='',$charset='utf8', $username = '', $password = '',$persistent=true,$extraParams=[]);
  function connect($host,$port = false,$database='',$charset='utf8',$username="",$password="",$persistent=true,$extraParams=[]);

  function selectDB($database);
  function createDB($database);
  function dropDB($database=false);

  function getRawConnection();

}
