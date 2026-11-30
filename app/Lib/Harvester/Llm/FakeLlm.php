<?php
namespace App\Lib\Harvester\Llm;

final class FakeLlm implements Llm
{
    /** @var list<string> */ private array $completeQueue = [];
    /** @var list<array<string,mixed>> */ private array $extractQueue = [];
    /** @var list<array<string,mixed>> */ public array $calls = [];
    /** @var array<array<string,string>> */ private array $lastMessages = [];

    public function pushComplete(string $text): self { $this->completeQueue[] = $text; return $this; }
    public function pushExtract(array $data): self { $this->extractQueue[] = $data; return $this; }

    public function complete(array $messages, array $opts = []): string
    {
        $this->calls[] = ['kind' => 'complete', 'messages' => $messages, 'opts' => $opts];
        return array_shift($this->completeQueue) ?? '';
    }

    public function extract(array $schema, array $messages, array $opts = []): array
    {
        $this->calls[] = ['kind' => 'extract', 'schema' => $schema, 'messages' => $messages, 'opts' => $opts];
        $this->lastMessages = $messages;
        // The reading of a message after a run (Steering\SteerReader) takes only an answer queued for it (one with a handling):
        // with none, it reads a note, the path such a message took before, and the queue is left to the calls after it.
        if (isset($schema['properties']['handling']) && !isset(($this->extractQueue[0] ?? [])['handling'])) {
            return ['handling' => 'note', 'touches' => [], 'questions' => [], 'language' => 'en'];
        }
        return array_shift($this->extractQueue) ?? [];
    }

    /** Returns the content of the last user-role message passed to extract(). */
    public function lastUserMessage(): string
    {
        foreach (array_reverse($this->lastMessages) as $msg) {
            if (($msg['role'] ?? '') === 'user') {
                return (string) ($msg['content'] ?? '');
            }
        }
        return '';
    }

    /** Returns the content of the last system-role message passed to extract(). */
    public function lastSystemMessage(): string
    {
        foreach (array_reverse($this->lastMessages) as $msg) {
            if (($msg['role'] ?? '') === 'system') {
                return (string) ($msg['content'] ?? '');
            }
        }
        return '';
    }

    /** Concatenated text of all message contents from the Nth call (for prompt assertions). */
    public function promptText(int $callIndex): string
    {
        $msgs = $this->calls[$callIndex]['messages'] ?? [];
        return implode("\n", array_map(static fn($m) => (string) ($m['content'] ?? ''), $msgs));
    }
}
