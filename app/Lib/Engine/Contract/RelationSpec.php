<?php

declare(strict_types=1);

namespace App\Lib\Engine\Contract;

/** The relation a search states ("customers of X"): the word, the side the rows are on ('same_kind', 'other_kind' or '' when unsaid), and the subject. */
final class RelationSpec
{
    public const DIRECTIONS = ['same_kind', 'other_kind', ''];

    public function __construct(
        public readonly string $word,
        public readonly string $direction,
        public readonly string $subject,
    ) {}

    /** @return array{word:string, direction:string, subject:string} */
    public function toArray(): array
    {
        return ['word' => $this->word, 'direction' => $this->direction, 'subject' => $this->subject];
    }

    public static function fromArray(array $a): self
    {
        return new self((string) ($a['word'] ?? ''), (string) ($a['direction'] ?? ''), (string) ($a['subject'] ?? ''));
    }
}
