<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow};

/**
 * The pairs of rows the person dismissed from Review (DuplicateCheck), as a re-match plans with them: two rows stay apart when
 * a row one of them holds and a row the other holds were dismissed as a pair. A row holds itself, the rows merged into it
 * before (`notes.merged_from`), and those a merge planned earlier in the same re-match joined to it: a third row of the entity
 * never joins the two by the back door.
 */
final class DismissedPairs
{
    /** @var array<string, list<string>> row id => the rows it holds, once a planned merge joined others to it */
    private array $held = [];

    /** @param array<string, true> $keys DuplicateCheck::pairKey => true */
    public function __construct(private readonly array $keys = []) {}

    public static function of(Dataset $ds): self
    {
        return new self(DuplicateCheck::dismissedOf($ds));
    }

    /** The person said $a and $b are two: they never merge. */
    public function apart(DatasetRow $a, DatasetRow $b): bool
    {
        if ($this->keys === []) { return false; }
        foreach ($this->heldBy($a) as $x) {
            foreach ($this->heldBy($b) as $y) {
                if (isset($this->keys[DuplicateCheck::pairKey($x, $y)])) { return true; }
            }
        }
        return false;
    }

    /** A merge was planned: $keep holds what $gone held too. */
    public function joined(DatasetRow $keep, DatasetRow $gone): void
    {
        if ($this->keys === []) { return; }
        $this->held[$keep->id] = array_values(array_unique([...$this->heldBy($keep), ...$this->heldBy($gone)]));
    }

    /** @return list<string> */
    private function heldBy(DatasetRow $r): array
    {
        return $this->held[$r->id] ?? [$r->id, ...array_map('strval', (array) ($r->notes['merged_from'] ?? []))];
    }
}
