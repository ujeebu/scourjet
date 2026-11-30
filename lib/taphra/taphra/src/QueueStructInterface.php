<?php
namespace Taphra;

/*

Taphra (https://github.com/taphra/taphra)

*/

interface QueueStructInterface {

  /** Remove the next item from the queue and return it. */
  function pop();
  /** Add an item to the queue (implementations declare the item parameter). */
  function push();
  /** Remove every item from the queue. */
  function emptyQ();

}
