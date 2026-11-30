<?php
namespace Taphra\Ai\Stream;

/**
 * Newline-delimited JSON parser (Ollama streams): one JSON object per line.
 * A line with "done": true ends the stream.
 */
final class NdjsonParser implements StreamParser
{
    private string $buffer = '';

    private bool $done = false;

    /**
     * Split the buffered body into complete lines and decode each one. Blank lines and lines that
     * are not a JSON object are skipped; after a line with "done": true the rest is dropped.
     */
    public function feed(string $chunk): array
    {
        if ($this->done) {
            return [];
        }
        $this->buffer .= $chunk;
        $events = [];

        while (($pos = strpos($this->buffer, "\n")) !== false) {
            $line         = substr($this->buffer, 0, $pos);
            $this->buffer = (string) substr($this->buffer, $pos + 1);
            $event        = $this->decode($line);
            if ($event !== null) {
                $events[] = $event;
                if ($this->done) {
                    $this->buffer = '';
                    break;
                }
            }
        }

        return $events;
    }

    /**
     * Decode the last line when it had no trailing newline. Empty once the stream is done.
     */
    public function finish(): array
    {
        $line         = $this->buffer;
        $this->buffer = '';
        if ($this->done) {
            return [];
        }
        $event = $this->decode($line);
        return $event === null ? [] : [$event];
    }

    /**
     * True once a line with "done": true has been read.
     */
    public function done(): bool
    {
        return $this->done;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $line): ?array
    {
        $line = trim($line);
        if ($line === '') {
            return null;
        }
        $decoded = json_decode($line, true);
        if (!is_array($decoded)) {
            return null;
        }
        if (($decoded['done'] ?? false) === true) {
            $this->done = true;
        }
        return $decoded;
    }
}
