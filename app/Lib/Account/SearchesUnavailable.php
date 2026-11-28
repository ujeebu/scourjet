<?php
namespace App\Lib\Account;

/** A hosted search cannot start (HostedReadiness::blocker): refused before any worker is spawned. */
final class SearchesUnavailable extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct(\App\Lib\Edition\Extensions::operations()->readinessMessage());
    }
}
