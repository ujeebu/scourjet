<?php

declare(strict_types=1);

namespace App\Lib\Engine\Integrity;

/**
 * One fetched page as the engine saw it: the evidence every value must point back to.
 */
final readonly class PageSnapshot
{
    /** @param list<string> $links absolute links the page contains */
    public function __construct(
        public string $url,
        public int $fetchedAt,
        public string $contentHash,
        public string $text,
        public array $links,
    ) {
    }
}
