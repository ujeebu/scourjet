<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, DataApis, DataApiTool, Filters, RecordMapper};
use App\Lib\Harvester\Frontier\Cursor;
use App\Test\Engine\Run\LoopRig;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * The Hugging Face Hub's models and datasets described as data (app/Config/data_apis/huggingface_models.json,
 * huggingface_datasets.json), on their tapes (free anonymous calls of 2026-11-26): each request is built from the planner's
 * filters exactly as recorded (the fields it asks for, repeated expand[] params, in its address; its tag filters one param,
 * comma meaning and; a parameter range in whole numbers); a top-level list of repositories maps to the search's columns (its
 * licence from its card, its parameter count from its weights, its page made of its id); one call holds the answer (no paging);
 * offered for models and datasets, never for code libraries or papers. No network.
 */
final class HuggingFaceTest extends TestCase
{
    use CommittedSwitches;

    private const MODELS = [['name' => 'Model', 'type' => 'string', 'role' => 'identity'], ['name' => 'Link', 'type' => 'url'], ['name' => 'Licence', 'type' => 'string'],
        ['name' => 'Parameters', 'type' => 'number'], ['name' => 'Downloads', 'type' => 'number'], ['name' => 'Publisher', 'type' => 'string'], ['name' => 'Release date', 'type' => 'date']];

    protected function setUp(): void
    {
        $this->clearSwitches();
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    private static function api(string $id): ApiDescription
    {
        return DataApis::installed()->get($id) ?? throw new \LogicException($id);
    }

    /** @param array<string, mixed> $given */
    private static function filters(string $id, array $given): array
    {
        [$f, $notes] = Filters::check(self::api($id), $given);
        self::assertSame([], $notes);
        return $f;
    }

    public function test_each_request_is_built_from_the_planner_s_filters_exactly_as_recorded(): void
    {
        $m = self::api('huggingface_models');
        $this->assertSame(['none', 200, 700, 'huggingface.co', true, 0], [$m->pagingStyle(), $m->pageSize(), $m->minIntervalMs(), $m->pageHost(), $m->pageReadable(), $m->creditsPerCall()]);
        $llm = self::filters('huggingface_models', ['task' => 'text-generation', 'parameters' => ['from' => '1B', 'to' => '10B'], 'sort' => 'downloads']);
        $this->assertSame(['from' => 1000000000, 'to' => 10000000000], $llm['parameters'], 'a size as the planner writes it, in whole numbers');
        $r = $m->request($llm, 1);
        $this->assertSame(TapeTransport::url('llm-1b-10b', 'huggingface_models'), $r['url']);
        $this->assertSame(['pipeline_tag' => 'text-generation', 'num_parameters' => 'min:1000000000,max:10000000000', 'sort' => 'downloads', 'direction' => '-1', 'limit' => '200'], $r['params']);
        $this->assertStringContainsString('expand%5B%5D=safetensors&expand%5B%5D=cardData&', $r['url'], 'the fields it asks for: repeated params in its address');
        $this->assertSame('ScourJet/1.0 (+https://scourjet.com; support@ujeebu.com)', $r['headers']['User-Agent']);
        $fr = $m->request(self::filters('huggingface_models', ['task' => 'text classification', 'language' => 'FR', 'license' => 'MIT', 'sort' => 'downloads']), 1);
        $this->assertSame(TapeTransport::url('fr-classifiers-mit', 'huggingface_models'), $fr['url']);
        $this->assertSame('license:mit,fr', $fr['params']['filter'], 'its licence and its language: two tags, both');
        $this->assertSame(['to' => 10000000000], Filters::check($m, ['task' => 'text-generation', 'parameters' => '<10B'])[0]['parameters']);
        $this->assertSame('max:10000000000', $m->request(Filters::check($m, ['task' => 'text-generation', 'parameters' => '<10B'])[0], 1)['params']['num_parameters']);
        $this->assertFalse(Filters::enough($m, self::filters('huggingface_models', ['parameters' => ['to' => '10B']])), 'a size alone is every model');

        $d = self::api('huggingface_datasets');
        $this->assertSame(TapeTransport::url('fr-question-answering', 'huggingface_datasets'), $d->request(self::filters('huggingface_datasets', ['task' => 'question-answering', 'language' => 'fr', 'sort' => 'downloads']), 1)['url']);
        $med = $d->request(self::filters('huggingface_datasets', ['text' => 'medical', 'license' => 'cc-by-4.0', 'modality' => 'text', 'size' => '10k_100k', 'sort' => 'likes']), 1);
        $this->assertSame(TapeTransport::url('medical-text-cc-by', 'huggingface_datasets'), $med['url']);
        $this->assertSame('license:cc-by-4.0,modality:text,size_categories:10K<n<100K', $med['params']['filter']);
    }

    public function test_a_model_fills_the_columns_with_its_card_s_licence_and_its_weights_parameter_count(): void
    {
        $api = self::api('huggingface_models');
        $records = $api->records(TapeTransport::answer('llm-1b-10b', 'huggingface_models'));
        $this->assertCount(60, $records, 'a top-level list: each item a record');
        $map = new RecordMapper($api, self::MODELS);
        $this->assertSame(['Model' => 'name', 'Link' => 'link', 'Licence' => 'license', 'Parameters' => 'parameters', 'Downloads' => 'downloads', 'Publisher' => 'author', 'Release date' => 'created'], $map->columns());
        $c = $map->candidate($records[0], 'q', 1);
        $this->assertSame(['Model' => 'Qwen/Qwen3-4B-Instruct-2507', 'Link' => 'https://huggingface.co/Qwen/Qwen3-4B-Instruct-2507', 'Licence' => 'apache-2.0', 'Parameters' => '4022468096',
            'Downloads' => '11349952', 'Publisher' => 'Qwen', 'Release date' => '2025-08-05'], $c['data']);
        $this->assertSame(['hf:qwen/qwen3-4b-instruct-2507'], $c['provenance']['record']['keys']);
        $this->assertSame('https://huggingface.co/Qwen/Qwen3-4B-Instruct-2507', $c['provenance']['url'], 'its page made of its id, its slash kept');
        $this->assertStringContainsString("safetensors.total: 4022468096\n", $c['provenance']['record_text']);
        $llama = array_values(array_filter($records, static fn(array $r): bool => $r['id'] === 'meta-llama/Llama-3.1-8B-Instruct'))[0];
        $this->assertSame(['llama3.1', '8030261248'], [$map->candidate($llama, 'q', 1)['data']['Licence'], $map->candidate($llama, 'q', 1)['data']['Parameters']]);
        $gguf = $map->candidate(array_values(array_filter($records, static fn(array $r): bool => $r['id'] === 'ornith-ai/Ornith-1.5-9B-GGUF'))[0], 'q', 1);
        $this->assertArrayNotHasKey('Parameters', $gguf['data'], 'a GGUF repository has no safetensors weights: no count');
        $gated = (new RecordMapper($api, [['name' => 'Model', 'type' => 'string', 'role' => 'identity'], ['name' => 'Gated', 'type' => 'string']]))->candidate($llama, 'q', 1);
        $this->assertSame('gated (access approved by its owner)', $gated['data']['Gated']);

        $ds = self::api('huggingface_datasets');
        $dm = new RecordMapper($ds, [['name' => 'Dataset', 'type' => 'string', 'role' => 'identity'], ['name' => 'Link', 'type' => 'url'], ['name' => 'Licence', 'type' => 'string'],
            ['name' => 'Languages', 'type' => 'string'], ['name' => 'Size', 'type' => 'string'], ['name' => 'Downloads', 'type' => 'number']]);
        $first = $dm->candidate($ds->records(TapeTransport::answer('fr-question-answering', 'huggingface_datasets'))[0], 'q', 1);
        $this->assertSame(['facebook/belebele', 'https://huggingface.co/datasets/facebook/belebele', 'cc-by-sa-4.0', '100K<n<1M', '55000'],
            [$first['data']['Dataset'], $first['data']['Link'], $first['data']['Licence'], $first['data']['Size'], $first['data']['Downloads']]);
        $this->assertSame(['hf-dataset:facebook/belebele'], $first['provenance']['record']['keys']);
    }

    public function test_one_call_holds_the_answer_no_page_is_asked_after_it(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $body = ['data_apis' => [['api' => 'huggingface_models', 'filters' => ['task' => 'text-generation', 'parameters' => ['from' => '1B', 'to' => '10B'], 'sort' => 'downloads'], 'label' => 'x', 'why' => 'w']]];
        $http = new TapeTransport('huggingface_models');
        $tool = DataApiTool::forPass($body, $http, self::MODELS, ['serp_lang' => 'en'], null, null, static function (float $s): void {});
        $this->assertNotNull($tool);
        $rig = LoopRig::make([], [], [], null, ['objective' => 'x', 'schema' => self::MODELS, 'dedup_key' => []]);
        $kept = [];
        $c = $tool->roots()[0];
        $tool->step($c, 3, static function (array $candidates) use (&$kept): int { array_push($kept, ...$candidates); return count($candidates); }, $rig->events);
        $this->assertSame(Cursor::EXHAUSTED, $c->state, 'its records end with its one answer');
        $this->assertCount(1, $http->requests);
        $this->assertSame([1, 60], [$tool->trace()['huggingface_models']['calls'], $tool->trace()['huggingface_models']['records']]);
        $this->assertCount(60, $kept);

        // A full answer (as many as it asked) ends it too: there is no next page to ask for.
        $full = array_map(static fn(int $i): array => ['id' => 'org/model-' . $i, 'downloads' => 1000 - $i], range(1, 200));
        $http = (new TapeTransport('huggingface_models'))->then(new \App\Lib\Harvester\Http\HttpResponse(200, (string) json_encode($full), ['Content-Type' => 'application/json']));
        $tool = DataApiTool::forPass($body, $http, self::MODELS, ['serp_lang' => 'en'], null, null, static function (float $s): void {});
        $c = $tool->roots()[0];
        $tool->step($c, 3, static fn(array $candidates): int => count($candidates), $rig->events);
        $this->assertSame([Cursor::EXHAUSTED, 1, 200], [$c->state, count($http->requests), $tool->trace()['huggingface_models']['records']]);
    }

    public function test_they_are_offered_for_models_and_datasets_never_for_code_libraries_or_papers(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $ids = static fn(string $request): array => array_map(static fn(ApiDescription $a): string => $a->id(), DataApis::installed()->relevant(CasePass::dataset($request, [], []), 3));
        $this->assertContains('huggingface_models', $ids('Open-source LLMs under 10B parameters with their licence and downloads'));
        $this->assertContains('huggingface_models', $ids('Modèles de langage open source de moins de 10 milliards de paramètres, avec leur licence'));
        $this->assertContains('huggingface_models', $ids('Embedding models for German text with their licence'));
        $this->assertContains('huggingface_datasets', $ids('Question answering datasets in French with licence and size'));
        $this->assertContains('huggingface_datasets', $ids('Conjuntos de datos de entrenamiento en español con su licencia'));
        // The battery's requests (test/regression/battery.json, private: written out here, as the public tree runs this test).
        foreach ([
            'pdf-table-libraries' => 'Open-source Python libraries on GitHub for extracting tables from PDF files, with repository, stars, licence and year of the latest release',
            'rag-papers-2023-2025' => 'Research papers (conference, journal or arXiv) on retrieval-augmented generation for question answering published 2023 to 2025, with authors, venue, year and DOI or arXiv link',
            'airtable-alternatives' => 'Alternatives to Airtable with their starting price per user per month, whether they have a free plan, and website',
            'saas-free-plan-europe' => 'European SaaS companies whose pricing page lists a free plan, with website, country and the monthly price of their cheapest paid plan',
        ] as $case => $request) {
            $this->assertSame([], array_values(array_intersect($ids($request), ['huggingface_models', 'huggingface_datasets'])), $case);
        }
        $this->assertNotContains('huggingface_models', $ids('Fashion models agencies in Milan with phone'));
    }
}
