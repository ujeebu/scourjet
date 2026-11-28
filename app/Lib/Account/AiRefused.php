<?php
namespace App\Lib\Account;

/**
 * The AI provider refused ScourJet's own key (401, 403, or a 400 about the workspace header): every
 * further call fails the same way, so the pass stops instead of reading on (AiRefusal).
 */
final class AiRefused extends \Taphra\Ai\AiException
{
    public function __construct(public readonly int $status, public readonly string $providerMessage)
    {
        parent::__construct('AI provider refused the key (' . $status . '): ' . $providerMessage);
    }
}
