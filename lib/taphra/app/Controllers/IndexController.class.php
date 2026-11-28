<?php
namespace App\Controllers;

class IndexController extends AppController {
  
  public function beforeAction() {
    parent::beforeAction();
    $this->viewTitle = "Awesome Page!";
  }

  public function index() {
    echo "index:index";
  }
}
