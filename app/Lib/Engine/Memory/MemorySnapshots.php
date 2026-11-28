<?php

declare(strict_types=1);

namespace App\Lib\Engine\Memory;

use App\Lib\Harvester\Domain\Dataset;

/**
 * A source memory a replay can start from as its run did: what the pass read, in the file memory's form ({file, data}:
 * FileSourceMemory::restore writes it back under a replay's storage), whichever store it was read from.
 */
interface MemorySnapshots
{
    /** @return ?array{file: string, data: array<string, mixed>} null: nothing remembered for the search */
    public function snapshot(Dataset $d): ?array;
}
