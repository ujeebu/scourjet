<?php
namespace App\Lib\Edition\SelfHosted;

use App\Lib\Account\ActionDebits;
use App\Lib\Harvester\Domain\Dataset;

/** Self-hosted: an action's AI is on the person's own key, so nothing is debited and nothing is held back. */
final class NoActionDebits implements ActionDebits
{
    public function record(Dataset $ds, string $actionId, string $what, float $usd): ?string { return null; }
    public function send(Dataset $ds, string $id): void {}
    public function withdraw(Dataset $ds, string $id): bool { return true; }
}
