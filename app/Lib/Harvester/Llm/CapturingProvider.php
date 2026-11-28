<?php
namespace App\Lib\Harvester\Llm;

use Taphra\Ai\ProviderInterface;

/**
 * A provider that keeps the last answer's raw text, usage and stop reason in $seen (shared by the copies
 * withOutputSchema() makes), so TaphraLlm can record what the model said before StructuredOutput
 * decodes it, and what it used. The usage is the API's own (the raw answer's `usage`: cache writes
 * and reads included, which the provider's normalised usage leaves out), else the normalised one.
 * The raw answer's stop details (a refusal's category) and the model that answered are kept too.
 * It changes nothing else.
 */
final class CapturingProvider implements ProviderInterface
{
    public function __construct(private readonly ProviderInterface $inner, private readonly \ArrayObject $seen) {}

    public function complete(array $messages, array $options = []): array
    {
        $reply = $this->inner->complete($messages, $options);
        $this->seen['content'] = (string) ($reply['content'] ?? '');
        $this->seen['usage'] = is_array($reply['raw']['usage'] ?? null) ? $reply['raw']['usage'] : (array) ($reply['usage'] ?? []);
        $this->seen['stop_reason'] = (string) ($reply['stop_reason'] ?? '');
        $this->seen['stop_details'] = is_array($reply['raw']['stop_details'] ?? null) ? $reply['raw']['stop_details'] : null;
        $this->seen['model'] = is_string($reply['raw']['model'] ?? null) && $reply['raw']['model'] !== '' ? $reply['raw']['model'] : null;
        return $reply;
    }

    public function stream(array $messages, array $options = []): \Generator
    {
        return $this->inner->stream($messages, $options);
    }

    public function embed($input, array $options = [])
    {
        return $this->inner->embed($input, $options);
    }

    public function getName(): string
    {
        return $this->inner->getName();
    }

    public function withOutputSchema(array $schema): ProviderInterface
    {
        return new self($this->inner->withOutputSchema($schema), $this->seen);
    }

    public function withTools(array $tools): ProviderInterface
    {
        return new self($this->inner->withTools($tools), $this->seen);
    }
}
