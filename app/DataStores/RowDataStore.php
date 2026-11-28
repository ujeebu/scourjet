<?php
namespace App\DataStores;

use Taphra\DataStore;

class RowDataStore extends DataStore
{
    public $connection = 'main';
    public $objectName = 'rows';
}
