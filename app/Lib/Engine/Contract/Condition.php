<?php

declare(strict_types=1);

namespace App\Lib\Engine\Contract;

/** One inclusion rule, in the person's words, marked must or nice-to-have. */
final class Condition
{
    public function __construct(
        public readonly string $text,
        public readonly bool $must,
    ) {}

    /** @return array{text:string, must:bool} */
    public function toArray(): array
    {
        return ['text' => $this->text, 'must' => $this->must];
    }

    public static function fromArray(array $a): self
    {
        return new self((string) ($a['text'] ?? ''), (bool) ($a['must'] ?? false));
    }
}
