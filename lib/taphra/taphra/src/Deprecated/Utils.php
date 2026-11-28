<?php
namespace Taphra;

require_once __DIR__ . '/ConsoleBase.php';

/*

Taphra (http://www.taphra.com)

*/

/** Legacy framework code-generation / maintenance CLI dispatcher. */
class Utils extends ConsoleBase {

  var $versionFile = "../taphra/Updates/version";
  var $masterFile = "../taphra/Updates/master";
  var $releaseFolder = "../taphra/Updates/tmp/release";
  var $updatesFolder = "../taphra/Updates";
  var $tmpFolder = "../taphra/Updates/tmp";

  /**
   * @param array $args
   * @return mixed
   */
  public static function console(array $args) {
    $object = new self($args);
    return $object->run();
  }

  /**
   * @param array $args
   */
  protected function __construct(array $args) {
    parent::__construct($args);
    $this->throwIfInvalidParameters();
  }

  /**
   * @throws TaphraException
   */
  private function throwIfInvalidParameters() {
    $usageArr = [
        "app"         => ["c"=>1,"m"=>"php taphra utils app <name of application>                                     //creates an app"],
        "datastore"   => ["c"=>2,"m"=>"php taphra utils datastore <connection> <objectname> [name of datastore]       //creates a datastore"],
        "helper"      => ["c"=>1,"m"=>"php taphra utils helper <name of helper>                                       //creates a helper"],
        "model"       => ["c"=>1,"m"=>"php taphra utils model <name of model>                                         //creates a model"],
        "controller"  => ["c"=>1,"m"=>"php taphra utils controller <name of controller>                               //creates a controller"],
        "console"     => ["c"=>1,"m"=>"php taphra utils console <name of util>                                        //creates a console controller"],
        "composer"    => ["c"=>0,"m"=>"php taphra utils composer                                                      //runs composer for app(s)"],
        "prepare"     => ["c"=>0,"m"=>"php taphra utils prepare                                                       //creates cache and tmp folder for app"],
        "clearcache"  => ["c"=>0,"m"=>"php taphra utils clearcache                                                    //clears cache for app"],
        "route:list"  => ["c"=>0,"m"=>"php taphra utils route:list                                                    //lists all registered routes"],
    ];

    if (!count($this->args) || !in_array($this->args[0], array_keys($usageArr))) {
      $usage = implode("\n", array_column($usageArr, "m"));
      throw new TaphraException("Wrong Parameters - Usage:\n".$usage);
    }

    if (count($this->args)-1 < $usageArr[$this->args[0]]['c']) {
      throw new TaphraException("Wrong parameters for command `{$this->args[0]}`. Usage:\n".$usageArr[$this->args[0]]['m']);
    }
  }

  /**
   *
   */
  protected function run() {
    $method = $this->args[0];
    if ($method === 'console')     $method = '_console';
    if ($method === 'route:list')  $method = 'routeList';

    return call_user_func_array([$this, $method], array_slice($this->args, 1));
  }

  // ── Commands ──────────────────────────────────────────────────────────────

  protected function app($name) {
    $this->out("to be implemented");
  }

  /**
   * @param mixed $connection
   * @param mixed $objectName
   * @param mixed $dsName
   * @throws TaphraException
   */
  protected function datastore($connection, $objectName, $dsName = "") {
    $name = (TaphraString::studlyCaps($dsName ? $dsName : $objectName) . "DataStore");
    $parent = TaphraString::studlyCaps($this->getAppHandle()) . "DataStore";

    $filePath = APP_PATH . "/DataStores/{$name}.class.php";

    $content = <<<EOD
<?php

class $name extends $parent {
  var \$connection = "$connection";
  var \$objectName = "$objectName";
  var \$dataDefinition = false;

}

EOD;
    if (file_exists($filePath)) {
      throw new TaphraException("File $filePath already exists.");
    }

    if ($this->createFile($filePath, $content)) {
      $this->out("$name successfully created");
    } else {
      die("$name could not be created\n");
    }
  }

  /**
   * @param string $name
   * @throws TaphraException
   */
  protected function model($name) {
    $name = (TaphraString::studlyCaps($name) . "Model");
    $parent = TaphraString::studlyCaps($this->getAppHandle()) . "Model";

    $filePath = APP_PATH . "/Models/{$name}.class.php";

    $content = <<<EOD
<?php
class $name extends $parent {

}
EOD;
    if (file_exists($filePath)) {
      throw new TaphraException("File $filePath already exists.");
    }

    if ($this->createFile($filePath, $content)) {
      $this->out("$name successfully created");
    } else {
      die("$name could not be created\n");
    }
  }

  /**
   * @param mixed $name
   */
  protected function controller($name) {
    $name = (TaphraString::studlyCaps($name) . "Controller");
    $parent = TaphraString::studlyCaps($this->getAppHandle()) . "Controller";

    $filePath = APP_PATH . "/Controllers/{$name}.class.php";

    $content = <<<EOD
<?php
class $name extends $parent {

}
EOD;
    if (file_exists($filePath)) {
      throw new TaphraException("File $filePath already exists.");
    }

    if ($this->createFile($filePath, $content)) {
      $this->out("$name successfully created");
    } else {
      die("$name could not be created\n");
    }
  }

  /**
   * @param mixed $name
   */
  protected function _console($name) {
    $name = (TaphraString::studlyCaps($name) . "ConsoleController");
    $parent = "ConsoleController";

    $filePath = APP_PATH . "/Controllers/{$name}.class.php";

    $content = <<<EOD
<?php
class $name extends $parent {

}
EOD;
    if (file_exists($filePath)) {
      throw new TaphraException("File $filePath already exists.");
    }

    if ($this->createFile($filePath, $content)) {
      $this->out("$name successfully created");
    } else {
      die("$name could not be created\n");
    }
  }

  /**
   * @param mixed $name
   */
  protected function helper($name) {
    $name = (TaphraString::studlyCaps($name) . "Helper");
    $parent = TaphraString::studlyCaps($this->getAppHandle()) . "Helper";

    $filePath = APP_PATH . "/Helpers/{$name}.class.php";

    $content = <<<EOD
<?php
class $name extends $parent {

}
EOD;
    if (file_exists($filePath)) {
      throw new TaphraException("File $filePath already exists.");
    }

    if ($this->createFile($filePath, $content)) {
      $this->out("$name successfully created");
    } else {
      die("$name could not be created\n");
    }
  }

  protected function composer() {
    $ret = exec("composer up");
    if (!$ret) {
      $this->out("composer update successful.");
    } else {
      die("done w/ error # $ret");
    }
  }

  protected function prepare() {
    foreach (["tmp/Log", "tmp/Filecache"] as $folder) {
      if (!file_exists($folder)) {
        $ret = exec("mkdir $folder");
        if (!$ret) {
          die("Error: mkdir for $folder/ returned error code $ret\n");
        }
        $this->out("Created $folder/");
      }
    }

    foreach (["tmp/Log", "tmp/Filecache"] as $folder) {
      if (!is_writable($folder)) {
        $this->out("Error: please make sure $folder/ is writable by the console user and your web server");
      }
    }
  }

  protected function clearcache() {
    $appName = $this->getAppHandle();
    $ret = Cache::getInstance()->clear($appName);
    if ($ret) {
      $this->out("cache cleared successfully.");
    } else {
      $this->out("Done w/ error. Please check logs");
    }
  }

  protected function routeList() {
    $routes = Router::getInstance()->getRoutes();

    if (empty($routes)) {
      $this->out("No routes registered.");
      return;
    }

    $methodWidth  = 6;
    $patternWidth = 40;
    foreach ($routes as $r) {
      $methodWidth  = max($methodWidth,  strlen($r['method']));
      $patternWidth = max($patternWidth, strlen($r['pattern']));
    }

    $sep = str_repeat('-', $methodWidth + 2) . '+' . str_repeat('-', $patternWidth + 2) . '+' . str_repeat('-', 32);
    $fmt = "%-{$methodWidth}s | %-{$patternWidth}s | %s";

    $this->out($sep);
    $this->out(sprintf($fmt, 'METHOD', 'PATTERN', 'TARGET'));
    $this->out($sep);
    foreach ($routes as $r) {
      $this->out(sprintf($fmt, $r['method'], $r['pattern'], $r['target']));
    }
    $this->out($sep);
    $this->out(count($routes) . " route(s) registered.");
  }

}
