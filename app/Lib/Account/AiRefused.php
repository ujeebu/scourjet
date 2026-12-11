<?php
namespace App\Lib\Account;

/**
 * The AI provider refused ScourJet: its key (401, 403, or a 400 about the workspace header), or the
 * account behind it, which it cannot bill or which may spend no more (billing()). Every further call
 * fails the same way, so the pass stops instead of reading on (AiRefusal).
 */
final class AiRefused extends \Taphra\Ai\AiException
{
    /**
     * Phrases of a provider's error message that say the account behind the key cannot be billed (matched without regard to
     * case), read only after its status, its error type and its error code said nothing (billing()): Anthropic's "Your credit
     * balance is too low to access the Anthropic API. Please go to Plans & Billing to upgrade or purchase credits." (prod,
     * 2026-12-10), and a payment the provider says it requires.
     */
    public const BILLING = ['credit balance is too low', 'purchase credits', 'payment required'];

    /** The error type of an answer that says the account cannot be billed. */
    public const BILLING_TYPE = 'billing_error';

    /** The error code (error.details.error_code) of a 429 that says the account reached the spend limit set on it: it may spend no more. */
    public const SPEND_LIMIT_CODE = 'enforced_spend_limit_reached';

    /** True when the provider refused because it cannot bill the account behind the key, or it may spend no more (not the key itself). */
    public readonly bool $cannotBill;

    /**
     * @param ?bool $cannotBill null: read from $status and $providerMessage (billing())
     * @param string $model the model the refused request asked for ('' when not known)
     */
    public function __construct(public readonly int $status, public readonly string $providerMessage, ?bool $cannotBill = null, public readonly string $model = '')
    {
        $this->cannotBill = $cannotBill ?? self::billing($status, $providerMessage);
        parent::__construct('AI provider refused ' . ($this->cannotBill ? 'to bill the account behind the key' : 'the key') . ' (' . $status . '): ' . $providerMessage);
    }

    /** This refusal, of a request for $model (the hosted client names it: AiRefusal tells a refused model from a refused key). */
    public function forModel(string $model): self
    {
        return new self($this->status, $this->providerMessage, $this->cannotBill, $model);
    }

    /**
     * What an error answer of the provider says: its message, its error type and its error code (Anthropic's error object:
     * {"type": "error", "error": {"type", "message", "details": {"error_code"}}}; '' for what it does not say).
     *
     * @return array{message: string, type: string, code: string}
     */
    public static function errorOf(string $body): array
    {
        $data = json_decode($body, true);
        $e = is_array($data) ? ($data['error'] ?? null) : null;
        if (is_string($e)) { return ['message' => $e, 'type' => '', 'code' => '']; }
        if (!is_array($e)) { return ['message' => '', 'type' => '', 'code' => '']; }
        $code = is_array($e['details'] ?? null) ? ($e['details']['error_code'] ?? '') : ($e['error_code'] ?? '');
        return ['message' => is_scalar($e['message'] ?? null) ? (string) $e['message'] : '', 'type' => is_string($e['type'] ?? null) ? $e['type'] : '',
            'code' => is_string($code) ? $code : ''];
    }

    /** The refusal an error answer means ($status, its body: errorOf()), or null when it is none (refuses()). */
    public static function of(int $status, string $body): ?self
    {
        ['message' => $message, 'type' => $type, 'code' => $code] = self::errorOf($body);
        if (!self::refuses($status, $message, $type, $code)) { return null; }
        return new self($status, mb_substr($message !== '' ? $message : 'HTTP ' . $status, 0, 300), self::billing($status, $message, $type, $code));
    }

    /**
     * Whether the provider's answer ($status, its error message, type and code) refuses ScourJet: its key (401, 403, a 400
     * that names the workspace header), or the account behind it (billing()). Any other answer is about the request or a
     * passing state of the provider, not about ScourJet.
     */
    public static function refuses(int $status, string $message, string $type = '', string $code = ''): bool
    {
        return $status === 401 || $status === 403 || ($status === 400 && str_contains($message, 'anthropic-workspace-id'))
            || self::billing($status, $message, $type, $code);
    }

    /**
     * Whether the answer says the account behind the key cannot be billed or may spend no more. Its status, its error type and
     * its error code decide first (a 402, the type billing_error, a 429 with the code enforced_spend_limit_reached); its
     * message only last, and only a 400's (BILLING's phrases). Any other 429 is a rate limit.
     */
    public static function billing(int $status, string $message, string $type = '', string $code = ''): bool
    {
        if ($status === 402 || $type === self::BILLING_TYPE || $code === self::SPEND_LIMIT_CODE) { return true; }
        return $status === 400 && self::saysBilling($message);
    }

    /** Whether $text says, in BILLING's phrases, that an account cannot be billed. */
    public static function saysBilling(string $text): bool
    {
        $text = strtolower($text);
        foreach (self::BILLING as $w) {
            if (str_contains($text, $w)) { return true; }
        }
        return false;
    }
}
