<?php
namespace App\Lib\Harvester\Service\Pass;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Entity\EntityIndex;
use App\Lib\Harvester\Service\DatasetRecords;

/**
 * Strong keys that turned generic during a pass (a listing's own number on every entry) are
 * recorded once in the dataset's stats.generic_keys.
 */
final class GenericKeys
{
    /** @var array<string,true> key "\0" value => recorded */
    private array $known = [];

    public function __construct(
        private readonly DatasetRecords $records,
        private readonly Dataset $dataset,
        private readonly EntityIndex $index,
    ) {
        foreach ((array) ($dataset->stats['generic_keys'] ?? []) as $g) {
            if (is_array($g)) { $this->known[(string) ($g['key'] ?? '') . "\0" . (string) ($g['value'] ?? '')] = true; }
        }
    }

    /** Record the keys the index found generic since the last call. */
    public function record(): void
    {
        $new = [];
        foreach ($this->index->genericKeys() as $g) {
            $k = $g['key'] . "\0" . $g['value'];
            if (!isset($this->known[$k])) { $this->known[$k] = true; $new[] = $g; }
        }
        if ($new === []) { return; }
        $this->records->patch($this->dataset->id, static function (Dataset $d) use ($new): array {
            $have = array_values(array_filter((array) ($d->stats['generic_keys'] ?? []), 'is_array'));
            foreach ($new as $g) {
                if (!in_array($g, $have, true)) { $have[] = $g; }
            }
            return ['stats' => array_replace($d->stats, ['generic_keys' => $have])];
        });
    }
}
