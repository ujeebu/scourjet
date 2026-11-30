<?php
namespace Taphra\Ai\Stream;

/**
 * Server-Sent Events parser (Anthropic and OpenAI streams).
 *
 * Follows the SSE rules that matter here: lines end with LF, CRLF or CR; "data:" lines of one
 * event are joined with a newline; a blank line ends the event; lines starting with ":" are
 * comments. The event name, when there is one, is added to the decoded data as "event" unless
 * the data already has that key. "data: [DONE]" ends the stream.
 */
final class SseParser implements StreamParser
{
    private string $buffer = '';

    /** @var list<string> */
    private array $data = [];

    private ?string $event = null;

    private bool $done = false;

    /**
     * Split the buffered body into complete lines and return the events they complete. A CR at
     * the very end of the chunk waits for the next one, since it may be half of a CRLF; after
     * "data: [DONE]" the rest is dropped.
     */
    public function feed(string $chunk): array
    {
        if ($this->done) {
            return [];
        }
        $this->buffer .= $chunk;
        $events = [];

        while (preg_match('/\r\n|\n|\r/', $this->buffer, $m, PREG_OFFSET_CAPTURE) === 1) {
            $end = $m[0][1];
            // A lone CR at the very end may be the first half of CRLF: wait for the next chunk.
            if ($m[0][0] === "\r" && $end === strlen($this->buffer) - 1) {
                break;
            }
            $line         = substr($this->buffer, 0, $end);
            $this->buffer = (string) substr($this->buffer, $end + strlen($m[0][0]));

            $event = $this->line($line);
            if ($event !== null) {
                $events[] = $event;
            }
            if ($this->done) {
                $this->buffer = '';
                break;
            }
        }

        return $events;
    }

    /**
     * Treat the end of the body as the end of the last line and of the last event, so an event
     * not followed by a blank line is still returned.
     */
    public function finish(): array
    {
        $events = [];
        if (!$this->done && $this->buffer !== '') {
            $event = $this->line($this->buffer);
            if ($event !== null) {
                $events[] = $event;
            }
        }
        $this->buffer = '';
        if (!$this->done) {
            $event = $this->dispatch();
            if ($event !== null) {
                $events[] = $event;
            }
        }
        return $events;
    }

    /**
     * True once a "data: [DONE]" event has been read.
     */
    public function done(): bool
    {
        return $this->done;
    }

    /**
     * @return array<string, mixed>|null The event this line completes, if any
     */
    private function line(string $line): ?array
    {
        if ($line === '') {
            return $this->dispatch();
        }
        if ($line[0] === ':') {
            return null;
        }

        $colon = strpos($line, ':');
        $field = $colon === false ? $line : substr($line, 0, $colon);
        $value = $colon === false ? '' : substr($line, $colon + 1);
        if (str_starts_with($value, ' ')) {
            $value = substr($value, 1);
        }

        if ($field === 'data') {
            $this->data[] = $value;
        } elseif ($field === 'event') {
            $this->event = $value;
        }
        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function dispatch(): ?array
    {
        $data        = $this->data;
        $name        = $this->event;
        $this->data  = [];
        $this->event = null;

        if ($data === []) {
            return null;
        }
        $payload = implode("\n", $data);
        if (trim($payload) === '[DONE]') {
            $this->done = true;
            return null;
        }

        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return null;
        }
        if ($name !== null && $name !== '' && !array_key_exists('event', $decoded)) {
            $decoded['event'] = $name;
        }
        return $decoded;
    }
}
