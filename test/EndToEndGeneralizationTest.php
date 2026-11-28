<?php
namespace App\Test;

use App\Lib\Harvester\CampaignOrchestrator;
use App\Lib\Harvester\ConfigSynthesizer;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Evaluator\CampaignEvaluator;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use App\Lib\Harvester\Read\UjeebuPageReader;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Provider\ScrapeProvider;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\RowEnricher;
use App\Lib\Harvester\RowNormalizer;
use App\Lib\Harvester\SingleRecordExtractor;
use App\Lib\Harvester\Store\ArrayRunRecorder;
use App\Lib\Harvester\Store\InMemoryRowSink;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end proof: the harvester engine is genuinely domain-agnostic.
 *
 * The same engine that scrapes dentists in English must, with ZERO code changes
 * and only config/LLM-output differences, harvest a completely unrelated use case
 * in a non-English language: public EV charging stations in Berlin (German schema).
 */
class EndToEndGeneralizationTest extends TestCase
{

    /**
     * The real page reader over the test's Ujeebu provider: /markdown (billed like the old
     * /extract response) read by an LLM that answers $extractJson's entries.
     */
    private function reader(UjeebuProvider $uj, string $extractJson): UjeebuPageReader
    {
        $entries = json_decode($extractJson, true)['data']['entries'] ?? [];
        return new UjeebuPageReader($uj, null, new LlmExtractor((new FakeLlm())->pushExtract(['rows' => $entries]), 'm'), new RecipeFieldMapper(null, 'm', null));
    }
    // -------------------------------------------------------------------------
    // Shared German EV-station schema definition
    // -------------------------------------------------------------------------

    /** @return array<array<string,mixed>> raw schema array for JobConfig */
    private function evSchema(): array
    {
        return [
            ['name' => 'name',          'type' => 'string', 'required' => true,  'priority' => 'high', 'role' => 'identity'],
            ['name' => 'betreiber',     'type' => 'string', 'required' => false, 'priority' => 'med'],   // role left unset — infer
            ['name' => 'anschlusstyp', 'type' => 'string', 'required' => false, 'priority' => 'med',  'role' => 'value'],
            ['name' => 'adresse',       'type' => 'string', 'required' => false, 'priority' => 'med',  'role' => 'contact'],
            ['name' => 'url',           'type' => 'url',    'required' => false, 'priority' => 'low',  'role' => 'meta'],
        ];
    }

    /** @return array<string,mixed> full JobConfig array for the EV use case */
    private function evConfigArray(): array
    {
        return [
            'objective' => 'Öffentliche Ladestationen für Elektroautos in Berlin',
            'schema'    => $this->evSchema(),
            'dedup_key' => ['name', 'adresse'],
            'budget'    => ['max_credits' => 100000, 'max_iterations' => 1, 'target_rows' => 0],
        ];
    }

    // =========================================================================
    // Test 1: ConfigSynthesizer produces domain-agnostic config from a German prompt
    // =========================================================================

    public function test_synthesizer_produces_domain_agnostic_config_from_a_german_prompt(): void
    {
        $llm = (new FakeLlm())->pushExtract([
            'objective' => 'Öffentliche Ladestationen für Elektroautos in Berlin',
            'schema'    => $this->evSchema(),
            'dedup_key' => ['name', 'adresse'],
        ]);

        $synth  = new ConfigSynthesizer($llm, 'claude-sonnet-4-6');
        $raw    = $synth->synthesize('Öffentliche Ladestationen für Elektroautos in Berlin finden');
        $config = JobConfig::fromArray($raw);

        $fields = $config->schema();
        $this->assertCount(5, $fields, 'five EV-station fields should be synthesized');

        // Index fields by name for assertions
        $byName = [];
        foreach ($fields as $f) {
            $byName[$f->name] = $f;
        }

        // Explicit role assertions
        $this->assertSame('identity', $byName['name']->role,          'name → identity (explicit)');
        $this->assertSame('value',    $byName['anschlusstyp']->role,  'anschlusstyp → value (explicit)');
        $this->assertSame('contact',  $byName['adresse']->role,       'adresse → contact (explicit)');
        $this->assertSame('meta',     $byName['url']->role,           'url → meta (explicit)');

        // 'betreiber' role was NOT set in the canned LLM output — Field::inferRole must handle it.
        // It is not a known identity/contact/url name, so inference must return 'value'.
        $this->assertSame('value', $byName['betreiber']->role,
            'betreiber role must be inferred as "value" (not in identity/contact/meta lists)');

        // Sanity: the prompt carried the German objective through
        $this->assertSame(
            'Öffentliche Ladestationen für Elektroautos in Berlin',
            $config->objective()
        );
    }

    // =========================================================================
    // Test 2: Full pipeline harvests a non-dentist use case (the core proof)
    // =========================================================================

    public function test_full_pipeline_harvests_a_non_dentist_use_case(): void
    {
        // Two charging-station rows with German field keys
        $entries = [
            [
                'name'          => 'Ladepark Alexanderplatz',
                'betreiber'     => 'Allego',
                'anschlusstyp' => 'CCS',
                'adresse'       => 'Alexanderplatz 1, Berlin',
            ],
            [
                'name'          => 'Schnellladepunkt Potsdamer Platz',
                'betreiber'     => 'Ionity',
                'anschlusstyp' => 'CHAdeMO',
                'adresse'       => 'Potsdamer Platz 1, Berlin',
            ],
        ];

        $serp = json_encode([
            'organic_results' => [
                ['title' => 'Ladestationen Berlin', 'link' => 'https://ladenetz.test/berlin', 'position' => 1],
            ],
        ]);
        $extract = json_encode([
            'page_type' => 'directory',
            'data'      => ['entries' => $entries],
        ]);

        $http = (new ArrayHttpTransport())
            ->on('/serp',    new HttpResponse(200, $serp,    ['Ujb-credits' => '25']))
            ->on('/markdown', new HttpResponse(200, '{"markdown":"listing page"}', ['Ujb-credits' => '10']));

        $meter  = new CostMeter();
        $uj     = new UjeebuProvider($http, $meter, 'ujeebu-qa', 'http://gw.test', 'ApiKey', 'KEY', 0.0);
        $config = JobConfig::fromArray($this->evConfigArray());

        $orch = new CampaignOrchestrator(
            new Discoverer($uj, $this->reader($uj, $extract)),
            new RowNormalizer($config, new ValidatorRegistry()),
            new RowJudge(new FakeLlm(), 'haiku'),
            new RowEnricher($uj),
            new CampaignEvaluator(new FakeLlm(), 'sonnet'),
            $sink = new InMemoryRowSink(),
            $rec  = new ArrayRunRecorder(),
            $meter,
            $config,
        );

        $plan = Plan::fromArray([
            'discovery_mode'  => 'search',
            'seed_queries'    => ['Ladestationen Berlin'],
            'estimated_credits' => 50,
        ]);

        $summary = $orch->run($plan, 'ev-stations');

        // Core proof assertions
        $this->assertSame(2, $summary->totalRows,
            'engine must keep both EV-station rows (domain-agnostic gate)');

        // German field values must survive normalisation intact
        $rows = array_values($sink->rows);
        $names = array_map(fn($r) => $r->data['name'] ?? null, $rows);
        $this->assertContains('Ladepark Alexanderplatz',        $names, 'first station name preserved');
        $this->assertContains('Schnellladepunkt Potsdamer Platz', $names, 'second station name preserved');

        // betreiber must be present in the first row that has it
        $allBetreiber = array_filter(array_map(fn($r) => $r->data['betreiber'] ?? null, $rows));
        $this->assertNotEmpty($allBetreiber, 'betreiber field must be present in at least one row');
        $this->assertContains('Allego', $allBetreiber, 'betreiber value "Allego" preserved');

        // Coverage for betreiber (a value field, not required, but both rows have it) must be 1.0
        $this->assertArrayHasKey('betreiber', $summary->coverage,
            'coverage must include betreiber field');
        $this->assertSame(1.0, $summary->coverage['betreiber'],
            'betreiber coverage must be 1.0 — both rows supply it');

        // Retrospective must record the source domain (proves the discovery path executed)
        $this->assertNotEmpty($summary->retrospective['sources'],
            'retrospective must list at least one source domain');
        $this->assertSame('ladenetz.test', $summary->retrospective['sources'][0]['domain'],
            'retrospective must record the EV-station source domain');

        $this->assertSame('max_iterations', $summary->stopReason);
    }

    // =========================================================================
    // Test 3: Single-record path generalises to a non-"name" identity field
    // =========================================================================

    /**
     * Prove the role-aware single-record gate on a non-"name" identity field.
     *
     * Schema: titel (identity), preis (value), url (meta).
     *
     * Deterministic pass:
     *   - StructuredData::product extracts JSON-LD name → 'name' key
     *   - Identity aliasing assigns it to 'titel' (the first identity-role field without a value)
     *   - 'preis' is NOT a key StructuredData::product returns (it returns 'price') so the
     *     deterministic rec has identity but no value field → LLM fallback fires
     *
     * LLM fallback (FakeLlm):
     *   - supplies 'preis' = '399' (German field name in schema)
     *   - deterministic 'titel' value is kept (merged: deterministic wins, see line 120)
     *
     * Gate: identity (titel ✓) AND value (preis ✓) → record kept.
     *
     * Key assertion: 'titel' comes from identity aliasing of JSON-LD name (deterministic),
     * 'preis' comes from the LLM fallback that speaks the schema's own field names.
     * Neither path contains domain assumptions; the engine generalises.
     */
    public function test_single_record_path_generalizes_to_a_non_name_identity_field(): void
    {
        // JSON-LD Product page — deterministic extractor finds name via JSON-LD.
        // Note: body text is added here so the LLM fallback path (for 'preis') has visible text.
        // The pure JSON-LD-only case (no body text, type-driven value aliasing or JSON-LD-to-LLM)
        // is covered in SingleRecordExtractorTest::test_deterministic_value_aliasing_fills_foreign_named_typed_value_field
        // and test_json_ld_is_fed_to_llm_fallback_for_untyped_foreign_value_field.
        $html = '<script type="application/ld+json">' . json_encode([
            '@type'  => 'Product',
            'name'   => 'BTC-Schnellladegerät ZX500',
            'offers' => ['price' => '399'],
        ]) . '</script>'
            . '<body><h1>BTC-Schnellladegerät ZX500</h1><p>Preis: 399 EUR</p></body>';

        $scraper = new class($html) implements ScrapeProvider {
            public function __construct(private string $html) {}
            public function fetch(string $url, array $opts = []): string { return $this->html; }
        };

        // Schema whose identity field is 'titel' (not 'name') — proves role-aware aliasing.
        // 'preis' is a value field with a German name that has no deterministic counterpart
        // in the fixed extraction dictionary; the LLM fallback must supply it.
        $schema = [
            new Field('titel', 'string', false, 'high', null, [], 'identity'),
            new Field('preis', 'string', false, 'high', null, [], 'value'),
            new Field('url',   'url',    false, 'med',  null, [], 'meta'),
        ];

        // FakeLlm supplies the German-named value field when the LLM fallback fires.
        // The fallback fires because after identity aliasing: identity=✓ but value=✗.
        // Deterministic 'titel' is preserved (merged rec keeps deterministic values).
        $llm = (new FakeLlm())->pushExtract(['titel' => '', 'preis' => '399', 'url' => '']);

        $rec = (new SingleRecordExtractor($scraper, $llm, 'haiku', $schema))
            ->extract('https://ladeprodukt.test/zx500');

        // Identity aliasing: JSON-LD Product 'name' → 'titel' (deterministic, no LLM needed)
        $this->assertNotNull($rec, 'record must not be null — identity (titel) + value (preis) are present');
        $this->assertSame(
            'BTC-Schnellladegerät ZX500',
            $rec['titel'],
            'identity aliased: JSON-LD name → titel without any domain code'
        );
        // 'preis' was supplied by the LLM fallback (German field name unknown to deterministic layer)
        $this->assertSame('399', $rec['preis'], 'preis populated via LLM fallback for German field name');
        // URL always injected for schema-aware url/meta field
        $this->assertSame('https://ladeprodukt.test/zx500', $rec['url'], 'url in meta field');

        // No raw 'name' key in output — not a declared schema field
        $this->assertArrayNotHasKey('name', $rec,
            'raw "name" must not leak into output (not a schema field)');

        // Exactly one LLM call: the fallback that fires because value field was missing
        $this->assertCount(1, $llm->calls, 'LLM fallback fired exactly once for the missing value field');
    }
}
