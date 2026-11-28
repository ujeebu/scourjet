<?php
namespace Test\Enrich;

use App\Lib\Harvester\Enrich\DetailPhase;
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use PHPUnit\Framework\TestCase;

/**
 * A host's detail pages that gave a field nothing: dropped for the search either way, but learned
 * as barren for later searches only when their reads showed no value of it. A read that gave one
 * our own checks did not keep is no proof the host lacks it.
 */
final class DetailPhaseYieldTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
    ];

    /** @return array{0: DetailPhase, 1: HostKnowledge} */
    private static function phase(): array
    {
        $k = new HostKnowledge(null);
        $k->noteDetailFields('dir.test', [HostKnowledge::fieldKey(self::SCHEMA[1], self::SCHEMA)]);
        return [new DetailPhase(self::SCHEMA, new Frontier('s1'), $k, 5, 0.8), $k];
    }

    public function test_reads_that_showed_no_value_teach_the_host_knowledge_it_lacks_the_field(): void
    {
        [$phase, $k] = self::phase();
        $key = HostKnowledge::fieldKey(self::SCHEMA[1], self::SCHEMA);
        $this->assertSame(['website'], $phase->noteYield('dir.test', ['website' => [5, 0, 0]]));
        $this->assertSame([5, 0], $k->all()['dir.test']['detail_yield'][$key]);
        $this->assertSame([], $k->detailKeys('dir.test'), 'forgotten: the pages do not hold it');
    }

    public function test_reads_whose_value_our_checks_did_not_keep_are_not_learned_as_barren(): void
    {
        [$phase, $k] = self::phase();
        $key = HostKnowledge::fieldKey(self::SCHEMA[1], self::SCHEMA);
        // Five pages read, none filled, four of them gave an address the checks did not keep.
        $this->assertSame(['website'], $phase->noteYield('dir.test', ['website' => [5, 0, 4]]), 'this search stops paying for them');
        $this->assertSame([1, 0], $k->all()['dir.test']['detail_yield'][$key], 'only the page that showed nothing counts');
        $this->assertSame([$key], $k->detailKeys('dir.test'), 'still known to hold it: a later search reads them again');
    }
}
