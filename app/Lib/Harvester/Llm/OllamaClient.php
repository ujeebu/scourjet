<?php
namespace App\Lib\Harvester\Llm;

use Taphra\Ai\OllamaProvider;

/**
 * ScourJet's Ollama client: Taphra's OllamaProvider, with a chat request that asks for a structured answer sent that
 * answer's schema as its `format` (Ollama then answers JSON of that shape) at temperature 0, as Ollama advises for
 * structured answers. Taphra's own client drops the schema, so a local model answered in prose. An answer that is still
 * no JSON fails plainly where it is read (StructuredAnswers). How the answer ended is read from `done_reason`: an answer
 * cut at the output limit says so (stop reason length), so the engine tells it from an unreadable one (AnswerCut).
 * Every other request is sent as Taphra sends it.
 *
 * Self-hosted, Llm\TaphraLlm uses it in place of Taphra's own client (TaphraLlm::ownClient).
 */
class OllamaClient extends OllamaProvider
{
    use ReadsStructuredAnswers;

    protected function httpPost(string $url, array $payload, array $headers = []): array
    {
        // Only a chat request is shaped (an embedding goes to another endpoint).
        if (!str_ends_with(rtrim($url, '/'), '/api/chat')) { return $this->send($url, $payload, $headers); }
        if ($this->outputSchema !== null) {
            $payload['format'] = $this->outputSchema;
            $payload['options']['temperature'] = 0;
        }
        $raw = $this->send($url, $payload, $headers);
        // Taphra reads `done` as how the answer ended, and an answer that is not streamed always sets it.
        if (($raw['done_reason'] ?? null) === 'length') { $raw['done'] = false; }
        return $raw;
    }

    /** One request sent, as Taphra's client sends it (its retry on a rate limit included): the decoded answer. */
    protected function send(string $url, array $payload, array $headers): array
    {
        return parent::httpPost($url, $payload, $headers);
    }
}
