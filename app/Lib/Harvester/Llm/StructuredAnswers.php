<?php
namespace App\Lib\Harvester\Llm;

use Taphra\Ai\AiStructuredOutputException;
use Taphra\Ai\Schema\StructuredAnswer;

/**
 * How ScourJet reads a structured answer: its JSON (a code fence around it left out), with the schema's top-level
 * required fields. The code that uses the answer checks the rest, as it always has: a schema is the model's guide, and
 * the engine takes a list where it asked for one thing, a word where it asked for a list.
 *
 * Taphra 1.0 reads an answer against the whole schema (StructuredOutput, and its providers inside complete()), which
 * refuses answers the engine reads well. ScourJet's clients leave it to this reader (ReadsStructuredAnswers) and
 * TaphraLlm reads every structured answer here, whatever client gave it.
 */
final class StructuredAnswers
{
    /** Stop reasons of an answer that was declined or cut at the output limit: never read. */
    private const UNREAD = ['refusal', 'max_tokens', 'length', 'max_output_tokens'];

    /**
     * The answer of a structured call: the client's own reading when it gave one (`parsed`), else this one.
     * @param array<string, mixed> $reply @param array<string, mixed> $schema @return array<mixed>
     * @throws AiStructuredOutputException when it cannot be read: declined, cut, no JSON, or a required field missing
     */
    public static function read(array $reply, array $schema): array
    {
        if (isset($reply['parsed']) && is_array($reply['parsed'])) { return $reply['parsed']; }
        return self::readable($reply, $schema) ?? StructuredAnswer::fromResponse($reply, $schema);
    }

    /**
     * The answer's JSON when it has every top-level required field of $schema; null when it is none, or the answer was
     * declined or cut (its stop reason).
     * @param array<string, mixed> $reply @param array<string, mixed> $schema @return array<mixed>|null
     */
    public static function readable(array $reply, array $schema): ?array
    {
        if (in_array((string) ($reply['stop_reason'] ?? ''), self::UNREAD, true)) { return null; }
        try {
            $decoded = StructuredAnswer::decode((string) ($reply['content'] ?? ''));
        } catch (AiStructuredOutputException) {
            return null;
        }
        foreach ((array) ($schema['required'] ?? []) as $field) {
            if (!array_key_exists((string) $field, $decoded)) { return null; }
        }
        return $decoded;
    }
}
