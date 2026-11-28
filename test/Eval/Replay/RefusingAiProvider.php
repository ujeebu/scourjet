<?php
namespace App\Test\Eval\Replay;

use Taphra\Ai\ProviderInterface;

/**
 * Every AI provider of a replay that answers from an LLM recording (RunReplay): TaphraLlm answers
 * from the recording before any provider is reached, so a call that gets here went around it. It
 * is refused (an exception) and counted, like a refused network call. Never a stand-in answer.
 */
final class RefusingAiProvider implements ProviderInterface
{
    /** @param \ArrayObject<int, string> $refused what was refused, shared by the copies withOutputSchema() makes */
    public function __construct(private readonly \ArrayObject $refused = new \ArrayObject()) {}

    public function refused(): array
    {
        return $this->refused->getArrayCopy();
    }

    public function withOutputSchema(array $schema): ProviderInterface
    {
        return $this;
    }

    public function withTools(array $tools): ProviderInterface
    {
        return $this;
    }

    public function getName(): string
    {
        return 'replay-refusing';
    }

    public function complete(array $messages, array $options = []): array
    {
        $this->refused->append('complete');
        throw new \RuntimeException('a replay reaches no LLM: this call went around the recording');
    }

    public function stream(array $messages, array $options = []): \Generator
    {
        $this->refused->append('stream');
        throw new \RuntimeException('a replay streams no LLM answer');
    }

    public function embed($input, array $options = [])
    {
        $this->refused->append('embed');
        throw new \RuntimeException('a replay embeds nothing');
    }
}
