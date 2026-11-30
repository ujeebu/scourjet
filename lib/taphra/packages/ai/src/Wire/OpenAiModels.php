<?php
namespace Taphra\Ai\Wire;

/**
 * What an OpenAI model accepts, read from its model id.
 *
 * Reasoning models (the o-series, GPT-5 and later generations) take max_completion_tokens
 * and reasoning effort, and reject max_tokens and sampling settings (temperature, top_p, ...).
 * Earlier generations (GPT-3.5 to GPT-4.5, GPT-4o, GPT-4.1) take the classic parameters.
 * An id of no known family is treated as classic: that is what OpenAI-compatible servers
 * (local models, other vendors) accept.
 */
final class OpenAiModels
{
    /** First GPT generation of reasoning models. */
    private const FIRST_REASONING_GPT = 5;

    /**
     * Whether $model is a reasoning model: an o-series id (o1, o3-mini ...) or GPT-5 and later
     * (gpt-5, chatgpt-5 ...). A fine-tuned id ('ft:' prefix) is read by its base model.
     */
    public static function isReasoning(string $model): bool
    {
        $id = strtolower(trim($model));
        $id = (string) preg_replace('/^ft:/', '', $id);

        if (preg_match('/^o\d+(?:$|-)/', $id) === 1) {
            return true;
        }
        if (preg_match('/^(?:chat)?gpt-(\d+)/', $id, $m) === 1) {
            return (int) $m[1] >= self::FIRST_REASONING_GPT;
        }
        return false;
    }
}
