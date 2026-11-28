<?php
namespace App\Test\SelfHosted;

use App\Test\Support\TestServer;

/**
 * The stand-in AI APIs (test/Support/fake-ai-router.php: Anthropic, OpenAI and Ollama, each in its own wire format) on a
 * php -S server of this machine, answering from an answer book. Its address is the base address each client is pointed at
 * (anthropicBase, openaiBase: ANTHROPIC_BASE_URL and OPENAI_BASE_URL; ollamaBase: the local model's address), so the
 * engine's own clients, request shaping and answer reading are all exercised, and nothing leaves the machine.
 */
final class FakeAi
{
    private TestServer $server;
    private string $book;
    private string $log;

    /** @param list<array{has?: list<string>, keys?: list<string>, answer: mixed}> $rules */
    public function __construct(private readonly string $dir, array $rules = [])
    {
        $this->book = $dir . '/fake-ai-book.json';
        $this->log = $dir . '/fake-ai.jsonl';
        $this->answer($rules);
        $this->server = new TestServer(dirname(__DIR__, 2), $dir . '/fake-ai.log', ['PATH' => (string) getenv('PATH'),
            'SJ_FAKE_AI_BOOK' => $this->book, 'SJ_FAKE_AI_LOG' => $this->log], dirname(__DIR__) . '/Support/fake-ai-router.php');
    }

    /** The answer book from now on. @param list<array<string, mixed>> $rules */
    public function answer(array $rules): void
    {
        file_put_contents($this->book, (string) json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function anthropicBase(): string { return $this->server->url('/v1'); }
    public function openaiBase(): string { return $this->server->url('/v1'); }
    public function ollamaBase(): string { return $this->server->url(''); }
    /** An OpenAI-compatible endpoint's address at the stand-in, under its own path ($name), so its calls are told apart. */
    public function compatibleBase(string $name): string { return $this->server->url('/' . $name . '/v1'); }

    /** The requests answered, in order. @return list<array{api: string, model: string, keys: list<string>, rule: int, text: string, sent: list<string>}> */
    public function calls(): array
    {
        $out = [];
        foreach (is_file($this->log) ? (file($this->log, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            $d = json_decode($line, true);
            if (is_array($d)) { $out[] = $d; }
        }
        return $out;
    }

    public function forget(): void
    {
        @unlink($this->log);
    }

    public function stop(): void
    {
        $this->server->stop();
    }
}
