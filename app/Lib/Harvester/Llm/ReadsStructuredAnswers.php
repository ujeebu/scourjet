<?php
namespace App\Lib\Harvester\Llm;

/**
 * For ScourJet's clients (Taphra's providers, subclassed): a structured answer read as ScourJet reads one
 * (StructuredAnswers). Taphra 1.0's providers read it inside complete(), against the whole schema, and throw before the
 * caller sees it. Here an answer that cannot be read (declined, cut at the output limit, no JSON, a required field
 * missing) is returned unread, and fails where TaphraLlm reads it, after the caller kept what the model said
 * (CapturingProvider: the text, usage and stop reason of an answer that was billed).
 */
trait ReadsStructuredAnswers
{
    /** @param array<string, mixed> $response @return array<string, mixed> */
    protected function checkStructuredAnswer(array $response): array
    {
        if ($this->outputSchema === null || !empty($response['tool_calls'])) { return $response; }
        $parsed = StructuredAnswers::readable($response, $this->outputSchema);
        return $parsed !== null ? ['parsed' => $parsed] + $response : $response;
    }
}
