<?php
namespace App\Lib\Harvester\Extract;

/**
 * The schema of a one-record answer whose keys are the search's column names ("Free plan", "Fecha límite",
 * "Cheapest paid plan (per month)"). The model provider takes a structured answer's top-level keys only when each is
 * made of letters, digits, `_`, `.` and `-` (KEY, at most 64 of them): any other name fails the call, unread, as every
 * detail page and gap fill read of battery run 1 with such a column did (482 calls, 9 searches of 20). The keys of an
 * object nested in the answer are not held to it (a listing's rows carry the same names and read fine), so a record whose
 * names are not all plain is asked as one object under `record` and read back from it; a record of plain names is asked
 * exactly as it was (the same call, so its recordings still answer it).
 */
final class RecordSchema
{
    /** The top-level keys a provider takes. */
    public const KEY = '/^[a-zA-Z0-9_.-]{1,64}$/';

    /** The key the record is asked under when its names are not all plain. */
    public const WRAP = 'record';

    /** @param array<string, array<string, mixed>> $props the record's properties, name => its schema */
    private function __construct(public readonly array $schema, private readonly bool $wrapped) {}

    /** @param array<string, array<string, mixed>> $props */
    public static function of(array $props): self
    {
        foreach (array_keys($props) as $k) {
            if (preg_match(self::KEY, (string) $k) !== 1) {
                return new self(['type' => 'object', 'properties' => [self::WRAP => ['type' => 'object', 'properties' => $props]]], true);
            }
        }
        return new self(['type' => 'object', 'properties' => $props], false);
    }

    /** Whether the record is asked under WRAP. */
    public function wrapped(): bool
    {
        return $this->wrapped;
    }

    /** What the prompt adds when the record is asked under WRAP ('' when not). */
    public function promptLine(): string
    {
        return $this->wrapped ? ' Return them as one object in "' . self::WRAP . '".' : '';
    }

    /**
     * The record an answer gives: its WRAP object when the record was asked so (an answer that gave the fields at its top
     * level anyway is read as it is; one that wrapped the record twice, an object holding nothing but another WRAP object,
     * is read from the inner one: battery run 3, 212 of 364 record reads), else the answer.
     *
     * @param array<string, mixed> $out
     * @return array<string, mixed>
     */
    public function record(array $out): array
    {
        if ($this->wrapped && is_array($out[self::WRAP] ?? null)) {
            $inner = $out[self::WRAP];
            return array_keys($inner) === [self::WRAP] && is_array($inner[self::WRAP]) ? $inner[self::WRAP] : $inner;
        }
        return $out;
    }
}
