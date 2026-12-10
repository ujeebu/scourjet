<?php
namespace App\Lib\Harvester\Repository;

/** A search's rows could not be moved between its files and its database; nothing was changed. The message names no row content. */
final class RowStoreConversionFailed extends \RuntimeException {}
