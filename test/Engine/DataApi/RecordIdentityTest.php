<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{DataApis, RecordMapper};
use App\Lib\Engine\Evidence\{EvidenceGate, EvidencePages};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{EntityIndex, MatchResult};
use PHPUnit\Framework\TestCase;

/**
 * A data API record's identity and its evidence: a candidate whose record shares an identity key with a stored row's (the same
 * paper from OpenAlex and from arXiv, by its arXiv id or DOI; the same repository from two searches) is that row, whatever its
 * values say; one sharing none goes to the resolver's usual rules. The evidence gate checks each of a record's values against the
 * record itself (its text, kept with the row): a value the record shows is kept, one it does not show is dropped.
 */
final class RecordIdentityTest extends TestCase
{
    private static function candidate(string $api, string $tape, int $i): array
    {
        $a = DataApis::installed()->get($api);
        $records = $a->records($a->decode(TapeTransport::raw($tape, $api)) ?? []);
        return (new RecordMapper($a, SourcesMapperTest::PAPERS))->candidate($records[$i], 'q', 1);
    }

    /** A stored row as PassRowWriter stores a data API's candidate (its source the provenance, its sighting the record's ids and keys). */
    private static function row(string $id, array $c): DatasetRow
    {
        $p = $c['provenance'];
        $seen = ['host' => (string) parse_url((string) $p['url'], PHP_URL_HOST), 'url' => $p['url'], 'record' => array_intersect_key($p['record'], ['api' => 1, 'id' => 1, 'version' => 1, 'keys' => 1])];
        return new DatasetRow($id, 'ds', 1, $c['data'], $p, [], 50, 'pending', null, $id, [], [$seen]);
    }

    /** @return array<string, mixed> */
    private static function sighting(array $c): array
    {
        return ['url' => $c['provenance']['url'], 'record' => array_intersect_key($c['provenance']['record'], ['api' => 1, 'id' => 1, 'keys' => 1])];
    }

    public function test_the_same_paper_from_openalex_and_arxiv_is_one_row_by_its_arxiv_id(): void
    {
        // MARAGS: OpenAlex's work W4403555982 (its DOI 10.48550/arxiv.2409.03171) and arXiv's e-print 2409.03171v1.
        $openalex = self::candidate('openalex', 'rag-qa-p1', 0);
        $arxiv = self::candidate('arxiv', 'rag-qa-p1', 13);
        $this->assertSame('MARAGS: A Multi-Adapter System for Multi-Task Retrieval Augmented Generation Question Answering', $openalex['data']['Title']);
        $this->assertStringStartsWith('MARAGS: A Multi-Adapter System for Multi-Task Retrieval Augmented Generation', $arxiv['data']['Title']);
        $this->assertNotSame($openalex['data']['Link'], $arxiv['data']['Link'], 'a DOI link and an arXiv page: their values differ');

        $index = new EntityIndex(SourcesMapperTest::PAPERS);
        $index->addRow(self::row('r1', $openalex));
        $m = $index->match($arxiv['data'], [self::sighting($arxiv)]);
        $this->assertSame([MatchResult::MERGE, 'r1', EntityIndex::RECORD], [$m->kind, $m->rowId, $m->via]);
        $this->assertSame(['arxiv:2409.03171', 'doi:10.48550/arxiv.2409.03171'], array_values(array_intersect($arxiv['provenance']['record']['keys'], $openalex['provenance']['record']['keys'])));

        // Another paper: no key shared, the resolver's own rules.
        $other = self::candidate('arxiv', 'rag-qa-p1', 0);
        $this->assertNotSame(EntityIndex::RECORD, $index->match($other['data'], [self::sighting($other)])->via);
        // A row merged away takes its keys with it.
        $index->forget('r1');
        $this->assertSame(MatchResult::NEW, $index->match($arxiv['data'], [self::sighting($arxiv)])->kind);
        $this->assertSame([], EntityIndex::recordKeysOf([['url' => 'https://example.org/x'], ['record' => 'maps']]), 'a page or a Maps place has none');
    }

    public function test_the_evidence_gate_checks_a_record_s_values_against_the_record_itself(): void
    {
        $c = self::candidate('openalex', 'rag-qa-p1', 1);
        $gate = new EvidenceGate(EvidencePages::ofCache(null), SourcesMapperTest::PAPERS);
        $this->assertSame('data_api:openalex', EvidenceGate::recordKind($c['provenance']));
        $kept = $gate->listing($c['data'], $c['provenance']);
        $this->assertSame($c['data'], $kept['fields'], 'every value on its record');
        $this->assertSame([], $kept['verdict']['unchecked'], 'checked, not left unchecked');

        // A value the record does not show (read elsewhere, or made up) is dropped.
        $wrong = $gate->listing(['Venue' => 'Nature Machine Intelligence'] + $c['data'], $c['provenance']);
        $this->assertSame(['Venue' => 'Nature Machine Intelligence'], $wrong['dropped']);
        $this->assertArrayNotHasKey('Venue', $wrong['fields']);
    }
}
