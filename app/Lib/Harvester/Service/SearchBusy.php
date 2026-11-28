<?php
namespace App\Lib\Harvester\Service;

/**
 * A search's lock could not be taken before the request's deadline (App\Lib\RequestDeadline): another
 * process holds it (a pass folding, a stop billing). Nothing was changed; the request may be sent again.
 */
final class SearchBusy extends \RuntimeException
{
}
