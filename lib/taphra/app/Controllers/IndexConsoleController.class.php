<?php
namespace App\Controllers;

use Taphra\Deprecated\ConsoleController;

class IndexConsoleController extends ConsoleController {
  
  public function beforeAction() {
    parent::beforeAction();
  }

  public function index() {
    echo "hello there\n";
  }
}
