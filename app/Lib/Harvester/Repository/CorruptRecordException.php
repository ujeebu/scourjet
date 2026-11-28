<?php
namespace App\Lib\Harvester\Repository;

/** A stored record exists but cannot be read (truncated, corrupt, or not a JSON object). */
final class CorruptRecordException extends \RuntimeException {}
