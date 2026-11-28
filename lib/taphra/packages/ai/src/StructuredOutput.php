<?php
namespace Taphra\Ai;

/**
 * Structured output helper.
 *
 * Wraps a provider call to decode and validate JSON responses against a schema.
 *
 * Usage:
 *   $result = StructuredOutput::from(AI::provider())
 *       ->schema([
 *           'type'       => 'object',
 *           'properties' => ['name' => ['type' => 'string'], 'age' => ['type' => 'integer']],
 *           'required'   => ['name'],
 *       ])
 *       ->extract([['role' => 'user', 'content' => 'Extract: John Smith, 30 years old']]);
 *
 *   echo $result['name']; // "John Smith"
 */
class StructuredOutput
{
    /** @var ProviderInterface */
    private $provider;

    /** @var array */
    private $schema = [];

    private function __construct(ProviderInterface $provider)
    {
        $this->provider = $provider;
    }

    public static function from(ProviderInterface $provider): self
    {
        return new self($provider);
    }

    public function schema(array $schema): self
    {
        $this->schema = $schema;
        return $this;
    }

    /**
     * Run the completion and decode the structured JSON response.
     *
     * @return array  Decoded JSON matching the schema
     * @throws AiException  If response cannot be decoded or doesn't match schema
     */
    public function extract(array $messages, array $options = []): array
    {
        $response = $this->provider
            ->withOutputSchema($this->schema)
            ->complete($messages, $options);

        $content = trim($response['content']);

        // Strip markdown code fences if present
        if (strpos($content, '```') !== false) {
            $content = preg_replace('/^```(?:json)?\s*/m', '', $content);
            $content = preg_replace('/```\s*$/m', '', $content);
            $content = trim($content);
        }

        $decoded = json_decode($content, true);
        if ($decoded === null) {
            throw new AiException("Structured output response is not valid JSON: $content");
        }

        // Basic required-field validation
        foreach ($this->schema['required'] ?? [] as $field) {
            if (!array_key_exists($field, $decoded)) {
                throw new AiException("Structured output missing required field: $field");
            }
        }

        return $decoded;
    }
}
