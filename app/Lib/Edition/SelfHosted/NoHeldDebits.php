<?php
namespace App\Lib\Edition\SelfHosted;

use App\Lib\Harvester\Service\Spend\HeldDebits;

/** Self-hosted: no debit is ever held. */
final class NoHeldDebits implements HeldDebits
{
    public function held(): array { return []; }
}
