<?php
namespace Taphra\Ai;

use Taphra\Ai\Schema\StructuredAnswer;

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

    /**
     * Private: start with StructuredOutput::from().
     */
    private function __construct(ProviderInterface $provider)
    {
        $this->provider = $provider;
    }

    /**
     * Start a structured extraction on $provider.
     */
    public static function from(ProviderInterface $provider): self
    {
        return new self($provider);
    }

    /**
     * Set the JSON Schema the answer must match.
     */
    public function schema(array $schema): self
    {
        $this->schema = $schema;
        return $this;
    }

    /**
     * Run the completion and decode the structured JSON response.
     *
     * @return array  Decoded JSON matching the schema
     * @throws AiStructuredOutputException  If the answer is declined, cut, not JSON, or does not match the schema
     */
    public function extract(array $messages, array $options = []): array
    {
        $response = $this->provider
            ->withOutputSchema($this->schema)
            ->complete($messages, $options);

        // Taphra's providers decode and check the answer already; check it here for any other.
        if (isset($response['parsed']) && is_array($response['parsed'])) {
            return $response['parsed'];
        }
        return StructuredAnswer::fromResponse($response, $this->schema);
    }
}
