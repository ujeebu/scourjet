<?php
namespace App\Lib\Harvester\Llm;

/**
 * The one price table of AI calls, by model id: US dollars per million tokens of input, output,
 * input written to the prompt cache for 5 minutes, for an hour, and input read from the cache.
 * Every recorded AI cost is a call's own usage (Usage, the API's count) priced here: the pass's
 * AI cap (LlmMeter), the AI spend ledger, a recording's cost and the hosted bill all read it.
 *
 * Anthropic's rates are its first-party API prices (checked 2026-11-17: claude-api reference of
 * 2026-11-03): a 5-minute cache write is 1.25 times the input rate, a 1-hour write twice it, and a
 * cache read the rate each model lists (about a tenth of input). Every model id the app names
 * (the picker's list, the hard-wired models) has its own row (ModelPricesTest checks that). An id
 * not in the table is priced by its dated or prefixed form's row (claude-haiku-4-5-20251001,
 * anthropic.claude-sonnet-4-6), else at its family's dearest current row so a cost is never under
 * counted. A local provider's call (Ollama, Usage::$local) costs nothing whatever its model's name,
 * and so does a model whose name reads as local; a call of a connection priced at the person's own
 * rates (Usage::$rates) is priced at them, and one whose rates are unknown (Usage::$unpriced) is
 * not priced at all. OpenAI's current models are at its list prices (checked 2026-11-21: OpenAI's
 * pricing page, standard tier), with its 30-minute and 12-hour cache writes in the two write
 * columns; gpt-4o, gpt-4o-mini and o3-mini keep the earlier figures, with no cache discount, for
 * older recordings.
 */
final class ModelPrices
{
    /** model id => [input, output, cache write 5 min, cache write 1 h, cache read], USD per million tokens. */
    public const TABLE = [
        'claude-fable-5-2'   => [8.00, 40.00, 10.00, 16.00, 0.20],
        'claude-mythos-5-2'  => [8.00, 40.00, 10.00, 16.00, 0.20],
        'claude-fable-5-1'   => [10.00, 50.00, 12.50, 20.00, 0.25],
        'claude-mythos-5-1'  => [10.00, 50.00, 12.50, 20.00, 0.25],
        'claude-fable-5'     => [10.00, 50.00, 12.50, 20.00, 1.00],
        'claude-mythos-5'    => [10.00, 50.00, 12.50, 20.00, 1.00],
        'claude-opus-5-5'    => [4.00, 20.00, 5.00, 8.00, 0.20],
        'claude-opus-5'      => [5.00, 25.00, 6.25, 10.00, 0.50],
        'claude-opus-4-8'    => [5.00, 25.00, 6.25, 10.00, 0.50],
        'claude-opus-4-7'    => [5.00, 25.00, 6.25, 10.00, 0.50],
        'claude-opus-4-6'    => [5.00, 25.00, 6.25, 10.00, 0.50],
        'claude-sonnet-5-5'  => [2.00, 10.00, 2.50, 4.00, 0.10],
        'claude-sonnet-5'    => [2.00, 10.00, 2.50, 4.00, 0.20],
        'claude-sonnet-4-6'  => [3.00, 15.00, 3.75, 6.00, 0.30],
        // Haiku 5.5 has a second rate card for prompts over 100K tokens (LONG_PROMPT).
        'claude-haiku-5-5'   => [0.10, 0.50, 0.125, 0.20, 0.01],
        'claude-haiku-4-5'   => [1.00, 5.00, 1.25, 2.00, 0.10],
        'claude-haiku-4-5-20251001' => [1.00, 5.00, 1.25, 2.00, 0.10],
        'gpt-6.2-astra'      => [8.00, 40.00, 10.00, 20.00, 0.40],
        'gpt-6.2-sol'        => [2.00, 10.00, 2.50, 5.00, 0.10],
        'gpt-6.1-terra'      => [1.00, 5.00, 1.25, 2.50, 0.05],
        'gpt-6-luna'         => [0.10, 0.50, 0.125, 0.25, 0.01],
        'gpt-4o-mini'        => [0.15, 0.60, 0.15, 0.15, 0.15],
        'gpt-4o'             => [2.50, 10.00, 2.50, 2.50, 2.50],
        'o3-mini'            => [1.10, 4.40, 1.10, 1.10, 1.10],
    ];

    /** model id => [prompt tokens above which, the rates then]: a prompt's whole length decides the card. */
    public const LONG_PROMPT = [
        'claude-haiku-5-5' => [100_000, [0.50, 2.50, 0.625, 1.00, 0.05]],
        'gpt-6.2-astra'    => [272_000, [16.00, 60.00, 20.00, 40.00, 0.80]],
        'gpt-6.2-sol'      => [272_000, [4.00, 15.00, 5.00, 10.00, 0.20]],
        'gpt-6.1-terra'    => [272_000, [2.00, 7.50, 2.50, 5.00, 0.10]],
        'gpt-6-luna'       => [272_000, [0.20, 0.75, 0.25, 0.50, 0.02]],
    ];

    /** A model of a family the table does not name: its dearest current row, so a cost is never under counted. */
    private const FAMILY = ['fable' => 'claude-fable-5-1', 'mythos' => 'claude-mythos-5-1', 'opus' => 'claude-opus-4-8',
        'sonnet' => 'claude-sonnet-4-6', 'haiku' => 'claude-haiku-4-5'];

    /**
     * OpenAI's rows, each before any id it contains (gpt-4o-mini before gpt-4o): a dated or suffixed id is priced by the
     * first row it contains.
     */
    private const OPENAI = ['gpt-6.2-astra', 'gpt-6.2-sol', 'gpt-6.1-terra', 'gpt-6-luna', 'gpt-4o-mini', 'gpt-4o', 'o3-mini'];

    /** Any other model: the rates the meter always used for an unknown one. */
    private const OTHER = [1.00, 5.00, 1.25, 2.00, 0.10];

    /** Local and open-weights models (Ollama) run on your own hardware: no AI bill, for a call not known local by its provider. */
    private const LOCAL = '/llama|mistral|mixtral|qwen|gemma|phi|deepseek|vicuna|gguf|granite|smollm/';

    /** The providers whose models run on the person's own hardware: their calls cost nothing, whatever the model. */
    public const LOCAL_PROVIDERS = ['ollama'];

    /** True when $provider (an AI layer provider name) runs its models on the person's own hardware. */
    public static function isLocalProvider(string $provider): bool
    {
        return in_array(strtolower(trim($provider)), self::LOCAL_PROVIDERS, true);
    }

    /** The dollars of one call's usage at its model's rates; nothing for a local provider's call (Usage::$local). */
    public static function usd(string $model, Usage $u): float
    {
        if ($u->local || $u->unpriced) { return 0.0; }   // free, or unknown: never guessed (LlmMeter counts its tokens apart)
        if ($u->rates !== null) { return ($u->totalInput() * $u->rates[0] + $u->output * $u->rates[1]) / 1_000_000; }   // the person's rates
        $r = self::rates($model, $u->totalInput());
        return ($u->input * $r[0] + $u->output * $r[1] + $u->cacheWrite5m * $r[2] + $u->cacheWrite1h * $r[3] + $u->cacheRead * $r[4]) / 1_000_000;
    }

    /** @return array{0:float,1:float,2:float,3:float,4:float} the rates of $model for a prompt of $promptTokens */
    public static function rates(string $model, int $promptTokens = 0): array
    {
        $id = self::row($model);
        if ($id === null) {
            return preg_match(self::LOCAL, strtolower($model)) === 1 ? [0.0, 0.0, 0.0, 0.0, 0.0] : self::OTHER;
        }
        if (isset(self::LONG_PROMPT[$id]) && $promptTokens > self::LONG_PROMPT[$id][0]) {
            return self::LONG_PROMPT[$id][1];
        }
        return self::TABLE[$id];
    }

    /** The table row that prices $model (null: none, a local or unknown model). */
    public static function row(string $model): ?string
    {
        $l = strtolower(trim($model));
        // Amazon Bedrock and Google Vertex forms: a provider prefix, a version suffix.
        $l = (string) preg_replace(['/^(?:[a-z]{2}\.)?anthropic\./', '/@\d{8}$/', '/-v\d+(?::\d+)?$/'], '', $l);
        if (isset(self::TABLE[$l])) { return $l; }
        $undated = (string) preg_replace('/-\d{8}$/', '', $l);
        if (isset(self::TABLE[$undated])) { return $undated; }
        if (preg_match(self::LOCAL, $l) === 1) { return null; }
        if (str_starts_with($l, 'claude')) {
            foreach (self::FAMILY as $family => $row) {
                if (str_contains($l, $family)) { return $row; }
            }
        }
        foreach (self::OPENAI as $openai) {
            if (str_contains($l, $openai)) { return $openai; }
        }
        return null;
    }

}
