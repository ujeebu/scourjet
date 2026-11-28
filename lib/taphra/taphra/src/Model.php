<?php
namespace Taphra;

use Taphra\TaphraObject;

/*

Taphra (http://www.taphra.com)

*/

/**
 * A Model encapsulates the business logic of the application. It knows how to
 * interface and work with DataStores.
 */
abstract class Model extends TaphraObject {
  var $dataStores = null;
}
