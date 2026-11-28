<?php
namespace App\Lib\Production;

/**
 * The live stream's response (Server-Sent Events), written for the proxies in front of it:
 * nginx (X-Accel-Buffering: no) and Cloudflare, which must neither buffer, cache nor compress it
 * (Cache-Control: no-cache, no-transform; PHP's own output compression is turned off for it) and
 * cuts a connection silent for about 100 seconds: a stream sends a keep-alive comment while it
 * has nothing to say (SearchStream::KEEPALIVE, written as an SSE comment line, which browsers
 * ignore). Replaces the framework's Controller::sse() for the app's controllers, frame for frame
 * otherwise the same (`data:` lines, a blank line, a final `data: [DONE]`).
 */
final class EventStream
{
    /** The headers every stream answers with. */
    public const HEADERS = [
        'Content-Type' => 'text/event-stream; charset=utf-8',
        'Cache-Control' => 'no-cache, no-transform',
        'X-Accel-Buffering' => 'no',
    ];

    /** A chunk that starts with this is a comment line, not data (a keep-alive). */
    public const COMMENT = ':';

    /** Sends $source as the response, flushing each frame. */
    public static function send(\Generator|callable $source): void
    {
        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', '0');
        @ini_set('implicit_flush', '1');
        while (ob_get_level() > 0) { ob_end_clean(); }
        if (!headers_sent()) {
            header_remove('Content-Encoding');
            foreach (self::HEADERS as $k => $v) { header($k . ': ' . $v); }
        }
        if (is_callable($source) && !($source instanceof \Generator)) { $source = $source(); }
        foreach ($source as $chunk) {
            $frame = self::frame((string) $chunk);
            if ($frame === '') { continue; }
            echo $frame;
            flush();
            if (connection_aborted()) { break; }
        }
        echo "data: [DONE]\n\n";
        flush();
    }

    /** One chunk as it goes on the wire: a comment line, or `data:` lines (one per line of the chunk). */
    public static function frame(string $chunk): string
    {
        if ($chunk === '') { return ''; }
        if (str_starts_with($chunk, self::COMMENT)) {
            return ': ' . trim(str_replace(["\r", "\n"], ' ', substr($chunk, 1))) . "\n\n";
        }
        $out = '';
        foreach (explode("\n", $chunk) as $line) { $out .= 'data: ' . $line . "\n"; }
        return $out . "\n";
    }
}
