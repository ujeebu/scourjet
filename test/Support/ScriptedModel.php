<?php
namespace App\Test\Support;

use Taphra\Ai\{AI, ProviderInterface};

/**
 * A model that answers every AI call made through ScourJet's client (Llm\TaphraLlm) with the
 * answer and the usage $answer gives for it, as the API would report them (Anthropic's shape: the
 * raw usage carries the cache). $answer is told the call's system prompt, user message and output
 * schema, and returns [content, usage] or [content, usage, stop reason] ('max_tokens': cut at the output
 * room). Every call is logged ($calls: system, user, model, max_tokens). It is
 * reached under the provider name "openai", as a hosted test must: hosted, an Anthropic call goes
 * to ScourJet's own client. Nothing leaves the process.
 */
final class ScriptedModel
{
    /** @param callable(string $system, string $user, array $schema): array{0: string, 1: array<string,int>, 2?: string} $answer */
    public static function install(callable $answer): \ArrayObject
    {
        $calls = new \ArrayObject();
        $p = new class($answer, $calls) implements ProviderInterface {
            private array $schema = [];
            /** @var callable */
            private $answer;
            public function __construct(callable $answer, private \ArrayObject $calls) { $this->answer = $answer; }
            public function complete(array $messages, array $options = []): array
            {
                $system = ''; $user = '';
                foreach ($messages as $m) {
                    if (($m['role'] ?? '') === 'system') { $system .= (string) ($m['content'] ?? ''); }
                    if (($m['role'] ?? '') === 'user') { $user .= (string) ($m['content'] ?? ''); }
                }
                $this->calls->append(['system' => $system, 'user' => $user, 'model' => (string) ($options['model'] ?? ''), 'max_tokens' => $options['max_tokens'] ?? null]);
                $a = ($this->answer)($system, $user, $this->schema);
                [$content, $usage] = $a;
                return ['content' => $content, 'stop_reason' => (string) ($a[2] ?? 'tool_use'),
                    'usage' => ['input_tokens' => $usage['input_tokens'] ?? 0, 'output_tokens' => $usage['output_tokens'] ?? 0], 'raw' => ['usage' => $usage]];
            }
            public function stream(array $messages, array $options = []): \Generator { yield ''; }
            public function embed($input, array $options = []) { return []; }
            public function getName(): string { return 'scripted'; }
            public function withOutputSchema(array $schema): ProviderInterface { $c = clone $this; $c->schema = $schema; return $c; }
            public function withTools(array $tools): ProviderInterface { return $this; }
        };
        AI::configure(['default_provider' => 'openai', 'providers' => ['openai' => ['api_key' => '', 'model' => 'x']]]);
        (new \ReflectionProperty(AI::class, 'instances'))->setValue(null, ['openai' => $p]);
        return $calls;
    }
}
