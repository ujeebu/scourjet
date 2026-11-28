<?php
namespace App\DataStores;

use Taphra\DataStore;

class RunDataStore extends DataStore
{
    public $connection = 'main';
    public $objectName = 'runs';
}
