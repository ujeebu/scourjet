<?php
namespace App\DataStores;

use Taphra\DataStore;

class SteeringDataStore extends DataStore
{
    public $connection = 'main';
    public $objectName = 'steering';
}
