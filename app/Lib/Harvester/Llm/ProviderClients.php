<?php
namespace App\Lib\Harvester\Llm;

use Taphra\Ai\{AiConfig, AnthropicProvider, OllamaProvider, OpenAiProvider, ProviderInterface};

/**
 * The client an AI call goes through, for the edition it is built for: ScourJet's own in place of Taphra's exact one,
 * built with the same configuration (the AI layer's for that provider). AnthropicClient in both editions (each request
 * shaped for its model); self-hosted, OpenAiClient and OllamaClient too (a structured answer's schema sent as each
 * takes it). Hosted keeps Taphra's OpenAI and Ollama clients. A client of another kind (hosted's own, a subclass, a
 * test's) is used as it is.
 */
final class ProviderClients
{
    /** ScourJet's own client for each of Taphra's, by Taphra's exact class. */
    private const OWN = [AnthropicProvider::class => AnthropicClient::class, OpenAiProvider::class => OpenAiClient::class,
        OllamaProvider::class => OllamaClient::class];

    /** Taphra's clients that hosted keeps (it builds neither today; a future hosted call is sent as Taphra sends it). */
    private const HOSTED_KEEPS = [OpenAiProvider::class, OllamaProvider::class];

    public function __construct(private readonly bool $hosted) {}

    /**
     * The client a call routed to connection $c (Settings\Routing) goes through, asking $model: ScourJet's own for its adapter
     * (AnthropicClient, OpenAiClient, CompatibleClient), with the connection's key and address, sending through AiTransport.
     */
    public static function forConnection(\App\Lib\Settings\Connection $c, string $model): ProviderInterface
    {
        $config = ['api_key' => $c->key, 'model' => $model] + ($c->baseUrl !== '' || $c->adapter === 'compatible' ? ['base_url' => $c->address()] : []);
        return match ($c->adapter) {
            'anthropic' => (new AnthropicClient($config))->routed(),
            'openai' => (new OpenAiClient($config))->routed(),
            'compatible' => new CompatibleClient($config + ['json' => $c->jsonMode()]),
            default => throw new \InvalidArgumentException('not an AI connection: ' . $c->id),
        };
    }

    /** The client a call to $p goes through. */
    public function for(ProviderInterface $p): ProviderInterface
    {
        $own = self::OWN[get_class($p)] ?? null;
        if ($own === null || ($this->hosted && in_array(get_class($p), self::HOSTED_KEEPS, true))) { return $p; }
        return new $own(AiConfig::provider($p->getName()));
    }
}
