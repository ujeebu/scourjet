<?php
namespace App\DataStores;

use Taphra\DataStore;

class FeedbackDataStore extends DataStore
{
    public $connection = 'main';
    public $objectName = 'feedback';
}
