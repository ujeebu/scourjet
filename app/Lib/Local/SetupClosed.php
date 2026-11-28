<?php
namespace App\Lib\Local;

/** Setup is done (initialized): no setup token is made again. Recovery is `scourjet password`. */
final class SetupClosed extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Setup is finished: no setup link is made again. To set a new password, run: scourjet password');
    }
}
