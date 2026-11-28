<?php
namespace App\Lib\Edition;

/**
 * Usage-policy hooks: what the content check and the policy pages need from the edition beyond the core's own check.
 * Self-hosted (NoPolicyHooks) the core's check runs alone and refusals are not reviewed by anyone. The hosted overlay
 * names the account behind each request in the review log and opens a review of a refusal; abuse controls at scale
 * plug in here.
 */
interface PolicyHooks
{
    /** The account a checked request is logged under; '' when there is none. */
    public function accountOf(): string;

    /** Whether a person may ask for a review of a refusal (the review form and its link show). */
    public function reviewOpen(): bool;
}
