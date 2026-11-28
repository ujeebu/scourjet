<?php
namespace App\Lib\Harvester\Service;

/**
 * An action a person took outside a pass (AiActions) that was refused before its AI was asked: nothing
 * was called, saved or billed. $reason says why:
 *
 * - out_of_credits: the account can start nothing (nothing left, credits owed), or, while the action
 *   debits are sent, what is left ($left credits) cannot cover the call at its worst ($needed credits);
 * - unavailable: the balance could not be read now (try again in a moment);
 * - not_verified, account_blocked: the account cannot be used yet, or Ujeebu blocked it;
 * - llm_budget, llm_budget_project: the workspace's or this search's monthly AI limit is reached;
 * - key_budget_exceeded, key_unusable: the API key that made the search has no budget left, or was revoked;
 * - allowance_spent: the search (one an API key made) has used the credits it was allowed;
 * - steer_running, review_running: one of these runs on the search already (one at a time, held by the server).
 */
final class AiActionRefused extends \RuntimeException
{
    public const REASONS = ['out_of_credits', 'unavailable', 'not_verified', 'account_blocked', 'llm_budget', 'llm_budget_project',
        'key_budget_exceeded', 'key_unusable', 'allowance_spent', 'steer_running', 'review_running'];

    /** What a content check refused for want of credits says first (forCheck): adding or changing text needs credits. */
    public const FOR_CHECK = 'Adding or changing this needs credits: it is checked against the usage policy first.';

    /** @param bool $forCheck the content check of a change after the first run was refused (review N3): said so first */
    public function __construct(public readonly string $reason, public readonly ?int $needed = null, public readonly ?int $left = null,
        public readonly bool $forCheck = false)
    {
        parent::__construct('AI action refused: ' . $reason);
    }

    /** This refusal, as the content check of a change refused for want of credits: its sentence says that adding needs credits. */
    public function forCheck(): self
    {
        return new self($this->reason, $this->needed, $this->left, true);
    }

    /** The sentence the person reads, in plain words (sentence case, no dashes, no exclamation marks). */
    public static function message(string $reason, ?int $needed = null, ?int $left = null): string
    {
        if ($reason === 'out_of_credits' && $needed !== null && $left !== null) {
            return 'This needs up to ' . number_format($needed) . ' ' . ($needed === 1 ? 'credit' : 'credits') . ' and you have '
                . number_format($left) . ' left.' . ($left < $needed ? ' Top up on Billing and usage.' : '');
        }
        // Hosted shows no AI limit fields (the AI is in the credit limits): its sentences point at nothing to change.
        $hosted = \App\Lib\Account\Edition::isHosted();
        return match ($reason) {
            'out_of_credits' => "You're out of credits. Top up on Billing and usage.",
            'unavailable' => \App\Lib\Edition\Extensions::billing()->balanceUnreadMessage(),
            'not_verified' => 'Enter the code we emailed you first, then try again.',
            'account_blocked' => 'Your Ujeebu account is blocked. See your Ujeebu dashboard for the reason.',
            'llm_budget' => $hosted ? 'This workspace reached its monthly AI limit. Try again next month.'
                : 'This workspace reached its monthly AI limit. Raise it in Settings, or wait until next month.',
            'llm_budget_project' => $hosted ? 'This search reached its monthly AI limit. Try again next month.'
                : 'This search reached its monthly AI limit. Raise it in Setup, Limits, or wait until next month.',
            'key_budget_exceeded' => 'The API key that made this search has used its monthly budget. Raise it on API keys, or wait until next month.',
            'key_unusable' => 'The API key that made this search was revoked or has expired.',
            'allowance_spent' => 'This search has used the credits it was allowed. Approve more for it to go on.',
            'review_running' => 'A review is already running.',
            'steer_running' => 'A steering note is already being read.',
            default => "That couldn't be done right now. Try again in a moment.",
        };
    }

    /** This refusal's sentence: for a change's content check out of credits, that adding needs credits first. */
    public function sentence(): string
    {
        $s = self::message($this->reason, $this->needed, $this->left);
        return $this->forCheck && $this->reason === 'out_of_credits' ? self::FOR_CHECK . ' ' . $s : $s;
    }

    /** True when topping up would let the action through: the Billing link goes with the sentence then. */
    public function topUp(): bool
    {
        return $this->reason === 'out_of_credits' && ($this->needed === null || $this->left === null || $this->left < $this->needed);
    }

    /** The sentence as HTML, "Billing and usage" a link when topping up helps. */
    public function html(): string
    {
        $text = htmlspecialchars($this->sentence(), ENT_QUOTES, 'UTF-8');
        return $this->topUp() ? str_replace('Billing and usage', '<a href="/account?topup=needed">Billing and usage</a>', $text) : $text;
    }

    /** The ?err= code a page shows this refusal by (DatasetController::datasetError). */
    public function code(): string
    {
        return ($this->forCheck && $this->reason === 'out_of_credits' ? 'aicheck_' : 'ai_') . $this->reason;
    }
}
