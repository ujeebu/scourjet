<?php
namespace Taphra;

/*

Taphra (http://www.taphra.com)

*/

// launch <controller> <action> <args>
// return JSON string with: start_date, end_date, time_taken, peak_memory, job_msg

class Launch {

  protected $args = array();
  private $logger = null;
  private $methodName = null;
  private $controllerName = null;
  private $actionArgs = null;

  static private $statsOutOption = false; //if --withstats is provided, JSON stats are output at the end

  /**
   * Entry point — called by taphra launch.
   *
   * @param array $args
   * @return mixed
   */
  public static function console(array $args) {
    $object = new Launch($args);
    return $object->run(self::$statsOutOption);
  }

  /**
   * @param array $args
   */
  private function __construct(array $args) {
    $this->args = $args;
    $this->throwIfInvalidRequestMethod();
    $this->logger = Logger::getInstance('launch');
  }

  /**
   * @throws TaphraException
   */
  private function throwIfInvalidRequestMethod() {
    if (count($this->args) === 0) {
      throw new TaphraException($this->methodName);
    }

    $inflector = Inflector::getInstance();

    $this->controllerName = $inflector->studlyCaps($this->args[0])."Controller";

    foreach($this->args as $i=>$a) {
      if ($a == "--withstats") {
        unset($this->args[$i]);
        self::$statsOutOption = true;
      }
    }

    $this->methodName = $this->args[1];
    $this->actionArgs = array_slice($this->args,2);

    if (!method_exists($this->controllerName, $this->methodName)) {
      throw new TaphraException($this->methodName);
    }
  }

  /**
   * Will run controller::action()
   * @return mixed
   */
  protected function run($output=false) {

    $error = false;

    $this->log('['.$this->connectionType.'] Starting launch script', "LAUNCH_{$this->controllerName}{$this->methodName}_START");

    $controller = new $this->controllerName();
    $controller->name   = $this->controllerName;
    $controller->action = $this->methodName;

    try {
      $controller->beforeAction();
      $jobMsg = call_user_func_array(array($controller, $this->methodName),$this->actionArgs);
    } catch (TaphraException $e) {
      $jobMsg = $e->getMessage();
      $error = true;
    }

    $stats = $controller->afterAction($error);

    $this->log('['.$this->connectionType.'] Stopping launch script', "LAUNCH_{$this->controllerName}{$this->methodName}_STOP");

    if ($output) {
      $stats['job_msg'] = $jobMsg;
      $outputStr = "\n".json_encode($stats);
    } else {
      $outputStr = $jobMsg;
    }

    return $outputStr;
  }

  /**
   * @param mixed $message
   * @param mixed $category
   * @param mixed $type
   */
  protected function log($message, $category, $type = 'MESSAGE') {
    $prepared = $this->logger->prepare($message, $type, $category);
    $this->logger->write($prepared);
  }

}
