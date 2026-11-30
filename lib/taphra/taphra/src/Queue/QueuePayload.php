<?php
namespace Taphra\Queue;

/*
Taphra (https://github.com/taphra/taphra)
*/

/**
 * How the built-in queue drivers store a job payload.
 *
 * A string payload is stored exactly as it is (existing callers push
 * serialized or JSON strings). Any other payload (an array, a number, a
 * bool, null, an object) is stored as JSON behind MARKER, and pull() gives
 * the decoded value back: an array as the same array, an object as an array.
 *
 * MARKER starts with an ASCII control character that a serialized string, a
 * JSON document or plain text does not start with, so a string payload that
 * looks like JSON is never decoded by mistake. A string that does start with
 * MARKER is stored in the marked form as well, so it too comes back as it was
 * pushed: decode() only ever undoes what encode() did.
 *
 * Custom drivers (see AbstractQueue) call encode() in push() and decode() on
 * what they read back to behave the same way.
 */
final class QueuePayload
{
    /** Prefix of a stored payload that holds JSON. */
    public const MARKER = "\x1Etaphra-json:";

    /**
     * Turn a payload into the string a driver stores.
     *
     * @param  mixed $payload  String (stored as is) or any JSON-friendly value.
     * @return string
     * @throws \InvalidArgumentException  When the value cannot be written as JSON
     *                                    (invalid UTF-8, a resource, NAN, ...).
     */
    public static function encode(mixed $payload): string
    {
        if (is_string($payload) && strncmp($payload, self::MARKER, strlen(self::MARKER)) !== 0) {
            return $payload;
        }

        try {
            return self::MARKER . json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
            );
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Queue payload cannot be stored as JSON: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Turn what a driver stored back into the payload that was pushed.
     *
     * A value without MARKER (any string a caller pushed, or a non-string a
     * driver kept before this encoding existed) is returned as it is. A marked
     * value whose JSON is broken is returned as stored, so a worker can skip it
     * instead of failing on pull().
     *
     * @param  mixed $stored
     * @return mixed
     */
    public static function decode(mixed $stored): mixed
    {
        if (!is_string($stored) || strncmp($stored, self::MARKER, strlen(self::MARKER)) !== 0) {
            return $stored;
        }

        try {
            return json_decode(substr($stored, strlen(self::MARKER)), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return $stored;
        }
    }
}
