<?php
namespace App\Lib\Edition\SelfHosted;

use App\Lib\Edition\PolicyHooks;

/** Self-hosted: the core's content check alone; a request is logged under no account and no one reviews a refusal. */
final class NoPolicyHooks implements PolicyHooks
{
    public function accountOf(): string { return ''; }
    public function reviewOpen(): bool { return false; }
}
