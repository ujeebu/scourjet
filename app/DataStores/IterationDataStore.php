<?php
namespace App\DataStores;

use Taphra\DataStore;

class IterationDataStore extends DataStore
{
    public $connection = 'main';
    public $objectName = 'iterations';
}
