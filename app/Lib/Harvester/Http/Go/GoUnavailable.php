<?php
namespace App\Lib\Harvester\Http\Go;

/**
 * The Go transport's socket did not answer, or cut its answer. A call it was making may have been sent: it is never
 * sent again by PHP's own transport (that could pay twice); its reservation counts in full until the ledger says.
 */
final class GoUnavailable extends \RuntimeException {}
