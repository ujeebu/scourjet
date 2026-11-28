<?php
namespace Taphra;

/*

Taphra (http://www.taphra.com)

*/

interface QueueStructInterface {

  function pop();
  function push();
  function emptyQ();

}
