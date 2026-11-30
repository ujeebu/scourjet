<?php
namespace Taphra\Ai\Http;

/**
 * One HTTP POST request as a provider sends it: the URL, the headers and the JSON body.
 */
final class HttpRequest
{
    /**
     * @param array<string, string> $headers Header name to value
     */
    public function __construct(
        public readonly string $url,
        public readonly array $headers,
        public readonly string $body,
        public readonly int $timeoutSeconds = 120,
    ) {
    }

    /**
     * The body decoded as an associative array (handy in tests).
     *
     * @return array<string, mixed>
     */
    public function json(): array
    {
        $data = json_decode($this->body, true);
        return is_array($data) ? $data : [];
    }

    /**
     * The header lines in the "Name: value" form cURL expects.
     *
     * @return list<string>
     */
    public function headerLines(): array
    {
        $lines = [];
        foreach ($this->headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        return $lines;
    }
}
