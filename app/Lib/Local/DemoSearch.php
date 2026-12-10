<?php
namespace App\Lib\Local;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, DatasetRow, DatasetStatus, PlanStatus, PlanVersion, Run, RunEvent, RunStage, RunStatus, SearchState};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FilePlanVersionRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Repository\RowStores;

/**
 * The demo search shipped with the self-hosted edition: a finished search of 40 research papers recorded from OpenAlex
 * (app/Config/demo/openalex-rag-papers.json: CC0 data, work fields only, no person named, no page recorded). It needs no
 * key and spent nothing. Its name starts with "Demo:", so it reads as one wherever it is listed.
 *
 * importOnce() writes it straight to the stores (no AI, no content check, no worker), once by its fixture's version:
 * <storage>/meta/demo.json remembers the version imported and the search's id, so a deleted demo stays deleted and an
 * upgrade only adds a newer version's. `scourjet demo:import` and the end of setup call it.
 */
final class DemoSearch
{
    public const FIXTURE = 'openalex-rag-papers.json';
    public const ORIGIN = 'demo';

    public function __construct(private readonly string $storage, private readonly ?string $fixture = null) {}

    public static function app(): self
    {
        return new self(LocalConfig::storage());
    }

    /** @return array<string,mixed> */
    public function fixture(): array
    {
        $f = $this->fixture ?? dirname(__DIR__, 2) . '/Config/demo/' . self::FIXTURE;
        $d = json_decode((string) @file_get_contents($f), true);
        if (!is_array($d) || !is_array($d['rows'] ?? null) || !is_array($d['columns'] ?? null)) { throw new \RuntimeException('The demo fixture cannot be read.'); }
        return $d;
    }

    private function marker(): string
    {
        return LocalConfig::metaDir($this->storage) . '/demo.json';
    }

    /** The demo search's id, '' when it was never imported or has been deleted. */
    public function datasetId(): string
    {
        try {
            $id = (string) (PrivateFile::readJson($this->marker())['dataset'] ?? '');
        } catch (\RuntimeException) {
            return '';
        }
        return $id !== '' && is_file($this->storage . '/datasets/' . $id . '.json') ? $id : '';
    }

    /**
     * Imports the fixture unless this version (or a later one) was imported before. @return array{imported: bool, dataset: string,
     * version: int} dataset: the demo's id ('' when it was deleted since)
     */
    public function importOnce(string $workspaceId = 'default'): array
    {
        $fx = $this->fixture();
        $version = (int) ($fx['version'] ?? 0);
        $out = ['imported' => false, 'dataset' => '', 'version' => $version];
        try {
            PrivateFile::update($this->marker(), function (array $d) use ($fx, $version, $workspaceId, &$out): array {
                if ((int) ($d['version'] ?? 0) >= $version) {
                    $out = ['imported' => false, 'dataset' => $this->datasetId() !== '' ? (string) $d['dataset'] : '', 'version' => (int) $d['version']];
                    throw new NoChange();
                }
                $id = $this->write($fx, $workspaceId);
                $out = ['imported' => true, 'dataset' => $id, 'version' => $version];
                return ['v' => 1, 'version' => $version, 'dataset' => $id, 'imported_at' => Clock::now()];
            });
        } catch (NoChange) {
        }
        return $out;
    }

    /** @param array<string,mixed> $fx @return string the new search's id */
    private function write(array $fx, string $workspaceId): string
    {
        $id = bin2hex(random_bytes(8));
        $recorded = (string) ($fx['recorded_at'] ?? gmdate('Y-m-d\TH:i:s\Z', Clock::now()));
        $t = strtotime($recorded, Clock::now()) ?: Clock::now();
        $rows = (array) $fx['rows'];
        $schema = array_map(static fn(array $c): array => array_filter(['name' => (string) $c['name'], 'type' => (string) ($c['type'] ?? 'string'),
            'required' => !empty($c['required']) ?: null, 'description' => (string) ($c['description'] ?? '')], static fn($v) => $v !== null && $v !== ''), (array) $fx['columns']);

        $plan = new PlanVersion(bin2hex(random_bytes(8)), $id, 1, 1, [
            'queries' => (array) ($fx['queries'] ?? []), 'entity_type' => 'research paper',
            'data_apis' => [(array) ($fx['data_api'] ?? [])],
        ], PlanStatus::Approved, ['source' => 'demo'], ['verdict' => 'pass'], ['perCycle' => 0, 'perRow' => 0], gmdate('Y-m-d\TH:i:s\Z', $t - 120), gmdate('Y-m-d\TH:i:s\Z', $t - 110));
        (new FilePlanVersionRepository($this->storage . '/plans'))->save($plan);

        $search = SearchState::fresh(['max_rows' => count($rows)])->with(['status' => 'done', 'passes' => 1, 'stopReason' => 'max_rows',
            'startedAt' => gmdate('c', $t - 110)]);
        $run = new Run(bin2hex(random_bytes(8)), $id, $plan->id, 1, RunStatus::Complete, gmdate('Y-m-d\TH:i:s\Z', $t - 100), gmdate('Y-m-d\TH:i:s\Z', $t - 40),
            ['search_id' => $search->id, 'credits' => 0.0, 'llmUsd' => 0.0, 'newRows' => count($rows), 'demo' => true], 'complete');
        (new FileRunRepository($this->storage . '/runs'))->save($run);
        $events = new FileRunEventRepository($this->storage . '/events');
        foreach (['Asked OpenAlex for works on retrieval-augmented generation for question answering, published 2023 to 2025',
            'Kept the ' . count($rows) . ' most cited works, with their venue, citations and free-to-read link',
            'Recorded for the demo: no key was used and nothing was spent'] as $k => $line) {
            $events->append(new RunEvent(bin2hex(random_bytes(8)), $run->id, $events->nextSeq($run->id), gmdate('Y-m-d\TH:i:s\Z', $t - 90 + 20 * $k),
                $k === 0 ? RunStage::Discover : RunStage::Extract, 'progress', $line, 0.0, []));
        }

        $repo = new RowStores($this->storage . '/rows');   // where the app keeps the search's rows (its files, or its database)
        foreach ($rows as $r) {
            $work = (string) ($r['openalex_id'] ?? '');
            $page = 'https://openalex.org/' . $work;
            $seen = ['host' => 'openalex.org', 'url' => $page, 'at' => $recorded, 'readable' => false,
                'record' => ['api' => 'openalex', 'id' => $work, 'version' => (string) ($fx['data_api']['version'] ?? '1.0.0')]];
            $fields = (array) $r['fields'];
            $fieldSources = [];
            foreach ($fields as $col => $v) {
                if ($v === '' || $v === null) { continue; }
                $fieldSources[$col] = [['value' => $v, 'host' => 'openalex.org', 'url' => $page, 'at' => $recorded]];
            }
            $rid = \App\Lib\Harvester\Service\RunService::newRowId();
            $repo->save(new DatasetRow($rid, $id, 1, $fields, $seen, [], 90, 'pending', null, 'openalex:' . $work, $fieldSources, [$seen]));
        }

        // The heading (the objective) and the name both start with "Demo:"; the request keeps the words as asked.
        $ds = new Dataset($id, $workspaceId, (string) $fx['name'], 'custom', (string) ($fx['objective'] ?? $fx['name']), $schema,
            ['mode' => 'search', 'single_record' => true], \App\Lib\Harvester\Service\DatasetRecords::DEFAULT_PROVIDERS,
            ['max_credits' => 0, 'max_credits_monthly' => 0, 'max_cycles' => 0, 'max_rows' => count($rows)],
            ['title'], [], DatasetStatus::Complete, ['rows' => count($rows), 'avgQuality' => 90, 'credits' => 0],
            [], [], $search->toArray(), false, [], ['created_by' => self::ORIGIN, 'demo_version' => (int) $fx['version']], (string) $fx['request']);
        (new FileDatasetRepository($this->storage . '/datasets'))->save($ds);
        return $id;
    }
}
