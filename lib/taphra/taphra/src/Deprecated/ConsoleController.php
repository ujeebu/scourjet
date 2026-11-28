<?php
namespace Taphra;

/*

Taphra (http://www.taphra.com)

*/

/**
 * Legacy base class for console controllers.
 *
 * New console commands should extend Symfony\Component\Console\Command\Command
 * and be registered in app/Config/console.yml.
 */
class ConsoleController extends TaphraObject {

  public $name        = "";   // name of the controller
  public $action      = '';   // currently executed action
  protected $actionId = "";

  function __construct() {
  }

  /**
   *
   */
  public function beforeAction() {
    $this->actionId = $this->name . $this->action;
    TaphraTimer::start($this->actionId);
  }

  /**
   * Collects execution stats.
   *
   * @param  mixed $error
   * @return array  execution stats
   */
  public function afterAction($error=false) {
    TaphraTimer::stop($this->actionId);
    $timeTaken = TaphraTimer::get($this->actionId);
    $memory    = memory_get_peak_usage(true);

    return array(
      "start_date"  => TaphraTimer::$start[$this->actionId],
      "end_date"    => TaphraTimer::$stop[$this->actionId],
      "error"       => $error,
      "time_taken"  => $timeTaken,
      "peak_memory" => $memory,
    );
  }

}
