<?php
namespace Taphra\Ai\Schema;

use Taphra\Ai\AiStructuredOutputException;

/**
 * Reads a structured answer: decodes the JSON the model returned and checks it against the schema.
 */
final class StructuredAnswer
{
    /** Stop reasons that mean the answer was cut at the output limit. */
    private const CUT = ['max_tokens', 'length', 'max_output_tokens'];

    /**
     * The decoded answer of a normalized provider response.
     *
     * @param array<string, mixed> $response A normalized response (content, stop_reason, ...)
     * @param array<string, mixed> $schema
     * @return array<mixed>
     * @throws AiStructuredOutputException When the answer was declined, cut, is not JSON, or does not match
     */
    public static function fromResponse(array $response, array $schema): array
    {
        $stop = (string) ($response['stop_reason'] ?? '');
        if ($stop === 'refusal') {
            throw new AiStructuredOutputException('The model declined to give a structured answer (stop reason: refusal).');
        }
        if (in_array($stop, self::CUT, true)) {
            throw new AiStructuredOutputException(
                "The structured answer was cut at the output limit (stop reason: $stop). Raise max_tokens."
            );
        }
        return self::fromText((string) ($response['content'] ?? ''), $schema);
    }

    /**
     * The decoded answer in $text, which may be wrapped in a Markdown code fence.
     *
     * @param array<string, mixed> $schema
     * @return array<mixed>
     */
    public static function fromText(string $text, array $schema): array
    {
        $decoded = self::decode($text);
        $errors  = (new JsonSchemaValidator())->errors($decoded, $schema);
        if ($errors !== []) {
            throw new AiStructuredOutputException(
                'The structured answer does not match its schema: ' . implode('; ', array_slice($errors, 0, 5))
            );
        }
        return $decoded;
    }

    /**
     * @return array<mixed>
     */
    public static function decode(string $text): array
    {
        $content = trim($text);
        if (str_contains($content, '```')) {
            $content = (string) preg_replace('/^```(?:json)?\s*/m', '', $content);
            $content = (string) preg_replace('/```\s*$/m', '', $content);
            $content = trim($content);
        }
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            $shown = strlen($content) > 300 ? substr($content, 0, 300) . '...' : $content;
            throw new AiStructuredOutputException("Structured output response is not valid JSON: $shown");
        }
        return $decoded;
    }
}
