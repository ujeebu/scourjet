<?php
namespace App\Test\Llm;

use App\Lib\Harvester\Llm\TaphraLlm;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\{AI, ProviderInterface};

/**
 * A structured answer has room for a long page's entries, and one the model's output limit cut
 * short is an error that says so, never an empty answer (a cut tool answer arrives as {}).
 */
final class TaphraLlmOutputLimitTest extends TestCase
{
    protected function tearDown(): void
    {
        AI::reset();
    }

    /** Every provider name answers with $reply; the options of each call are kept. */
    private function model(array $reply): \ArrayObject
    {
        $options = new \ArrayObject();
        $p = new class($reply, $options) implements ProviderInterface {
            public function __construct(private array $reply, private \ArrayObject $options) {}
            public function complete(array $messages, array $options = []): array { $this->options->append($options); return $this->reply; }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = []) { return []; }
            public function getName(): string { return 'scripted'; }
            public function withOutputSchema(array $schema): ProviderInterface { return $this; }
            public function withTools(array $tools): ProviderInterface { return $this; }
        };
        AI::configure(['default_provider' => 'anthropic', 'providers' => ['anthropic' => ['api_key' => '', 'model' => 'x']]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['anthropic' => $p]);
        return $options;
    }

    private const SCHEMA = ['type' => 'object', 'properties' => ['rows' => ['type' => 'array']]];

    public function test_a_structured_answer_may_be_longer_than_the_providers_default(): void
    {
        $options = $this->model(['content' => '{"rows":[{"title":"A"}]}', 'stop_reason' => 'tool_use']);

        $out = (new TaphraLlm())->extract(self::SCHEMA, [['role' => 'user', 'content' => 'PAGE TEXT: x']]);

        $this->assertSame(['rows' => [['title' => 'A']]], $out);
        $this->assertSame(TaphraLlm::EXTRACT_MAX_TOKENS, $options[0]['max_tokens'] ?? null);
        $this->assertGreaterThan(4096, TaphraLlm::EXTRACT_MAX_TOKENS, 'a page of a hundred entries does not fit the 4096 default');
    }

    public function test_an_answer_cut_at_the_output_limit_is_an_error_not_an_empty_answer(): void
    {
        $this->model(['content' => '[]', 'stop_reason' => 'max_tokens']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cut at the output limit');
        (new TaphraLlm())->extract(self::SCHEMA, [['role' => 'user', 'content' => 'PAGE TEXT: x']]);
    }
}
