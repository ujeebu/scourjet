<?php
namespace App\Test;

use App\Lib\Harvester\Field;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\ScrapeProvider;
use App\Lib\Harvester\SingleRecordExtractor;
use PHPUnit\Framework\TestCase;

class SingleRecordExtractorTest extends TestCase
{
    private function scraper(string $html): ScrapeProvider
    {
        return new class($html) implements ScrapeProvider {
            public function __construct(private string $html) {}
            public function fetch(string $url, array $opts = []): string { return $this->html; }
        };
    }

    public function test_deterministic_record_from_a_well_marked_page(): void
    {
        $html = '<meta property="og:site_name" content="Smile Dental Austin">'
            . '<a href="tel:+15125550142">x</a><a href="mailto:dr@smileaustin.example">y</a>';
        $rec = (new SingleRecordExtractor($this->scraper($html)))->extract('https://smileaustin.example/');

        $this->assertSame('Smile Dental Austin', $rec['name']);
        $this->assertStringStartsWith('+1', $rec['phone']);
        $this->assertSame('dr@smileaustin.example', $rec['email']);
        $this->assertSame('https://smileaustin.example/', $rec['url']);
    }

    public function test_schema_aware_product_extraction_from_structured_data(): void
    {
        // a product page with JSON-LD + microdata; schema wants name/price/availability/sku/url.
        $html = '<script type="application/ld+json">' . json_encode([
                '@type' => 'Product', 'name' => 'Gigabyte RTX 4070 Gaming OC',
                'offers' => ['price' => '7790', 'availability' => 'https://schema.org/InStock'],
            ]) . '</script><meta itemprop="sku" content="GV-N4070">';
        $rec = (new SingleRecordExtractor($this->scraper($html), null, 'haiku', ['name', 'price', 'availability', 'sku', 'url']))
            ->extract('https://shop.example/rtx4070');

        $this->assertSame('Gigabyte RTX 4070 Gaming OC', $rec['name']);
        $this->assertSame('7790', $rec['price']);
        $this->assertSame('in stock', $rec['availability']);
        $this->assertSame('GV-N4070', $rec['sku']);
        $this->assertSame('https://shop.example/rtx4070', $rec['url']);
    }

    public function test_quality_gate_drops_name_only_contactless_pages(): void
    {
        // a name but no value field (no phone/email/price/etc) -> not a usable record
        $html = '<title>Some Clinic Austin</title><p>welcome</p>';
        $this->assertNull((new SingleRecordExtractor($this->scraper($html)))->extract('https://x.test/'));
    }

    public function test_llm_fallback_fires_only_when_deterministic_is_thin(): void
    {
        // no markers at all -> deterministic yields nothing -> LLM fallback supplies name+phone
        $html = '<html><body>unstructured page, contact us on our facebook</body></html>';
        $llm = (new FakeLlm())->pushExtract(['name' => 'Austin Dental', 'phone' => '+15125550188', 'email' => '', 'address' => '']);
        $rec = (new SingleRecordExtractor($this->scraper($html), $llm, 'haiku', ['name', 'phone', 'email', 'address']))
            ->extract('https://x.test/');

        $this->assertSame('Austin Dental', $rec['name']);
        $this->assertSame('+15125550188', $rec['phone']);
        $this->assertCount(1, $llm->calls, 'one LLM fallback call');
    }

    public function test_no_llm_call_when_deterministic_record_is_complete(): void
    {
        $html = '<meta property="og:site_name" content="Clinic A"><a href="mailto:a@a.example">m</a>';
        $llm = new FakeLlm();
        $rec = (new SingleRecordExtractor($this->scraper($html), $llm))->extract('https://a.example/');

        $this->assertSame('Clinic A', $rec['name']);
        $this->assertSame([], $llm->calls, 'deterministic was sufficient — no LLM call');
    }

    /**
     * Role generalization: a schema whose identity field is 'title' (not 'name') should still
     * get the scraped site name assigned via identity aliasing, and the 'price' value field
     * must be extracted deterministically from JSON-LD Product data.
     */
    public function test_role_aware_schema_with_title_as_identity_and_price_as_value(): void
    {
        // JSON-LD Product page: name + price available deterministically
        $html = '<script type="application/ld+json">' . json_encode([
                '@type' => 'Product',
                'name'  => 'Samsung 55-inch QLED',
                'offers' => ['price' => '12990'],
            ]) . '</script>';

        $schema = [
            new Field('title', 'string', false, 'high', null, [], 'identity'),
            new Field('price', 'string', false, 'high', null, [], 'value'),
            new Field('url',   'url',   false, 'med',  null, [], 'meta'),
        ];

        $rec = (new SingleRecordExtractor($this->scraper($html), null, 'haiku', $schema))
            ->extract('https://shop.example/samsung-tv');

        // Identity aliasing: scraped 'name' → assigned to 'title' (first identity-role field)
        $this->assertSame('Samsung 55-inch QLED', $rec['title'], 'identity aliased to title');
        $this->assertSame('12990', $rec['price'], 'price extracted from JSON-LD');
        $this->assertSame('https://shop.example/samsung-tv', $rec['url'], 'url in meta field');
        // No raw 'name' key in output (not a schema field)
        $this->assertArrayNotHasKey('name', $rec);
    }

    /**
     * Negative: identity present but no value/contact field populated → null (gate blocks it).
     */
    public function test_role_aware_gate_rejects_identity_without_value(): void
    {
        // Only title on the page, no price, no contact
        $html = '<script type="application/ld+json">' . json_encode([
                '@type' => 'Product', 'name' => 'Some Widget',
            ]) . '</script>';

        $schema = [
            new Field('title', 'string', false, 'high', null, [], 'identity'),
            new Field('price', 'string', false, 'high', null, [], 'value'),
        ];

        $result = (new SingleRecordExtractor($this->scraper($html), null, 'haiku', $schema))
            ->extract('https://shop.example/widget');

        $this->assertNull($result, 'identity-only record must be rejected by the gate');
    }

    /**
     * LLM system prompt must not say "business/person" — it should be domain-neutral.
     */
    public function test_llm_prompt_is_domain_neutral(): void
    {
        $html = '<html><body>no structured data</body></html>';
        $llm = (new FakeLlm())->pushExtract(['title' => 'Acme Widget', 'price' => '299']);
        $schema = [
            new Field('title', 'string', false, 'high', null, [], 'identity'),
            new Field('price', 'string', false, 'high', null, [], 'value'),
        ];
        (new SingleRecordExtractor($this->scraper($html), $llm, 'haiku', $schema))
            ->extract('https://example.com/p');

        $system = $llm->lastSystemMessage();
        $this->assertStringNotContainsString('business/person', $system, 'prompt must not say business/person');
        $this->assertStringContainsString('single record', $system, 'prompt should mention single record');
    }

    /**
     * Part-1a/1b RED test: type-driven value aliasing.
     *
     * Schema: titel (identity), preis (type:price, role:value), url (meta).
     * Page is JSON-LD-ONLY — no visible price text, no <body> text.
     * llm = null so ONLY the deterministic fast-path can fill fields.
     *
     * Before the fix: 'preis' stays empty → gate drops the row → null.
     * After the fix: type-driven value aliasing maps JSON-LD price → preis → non-null.
     */
    public function test_deterministic_value_aliasing_fills_foreign_named_typed_value_field(): void
    {
        // JSON-LD-only product page; NO body text, no visible price anywhere.
        $html = '<html><head>'
            . '<script type="application/ld+json">' . json_encode([
                '@type'  => 'Product',
                'name'   => 'Schnellladegerät ZX500',
                'offers' => ['price' => '399', 'availability' => 'https://schema.org/InStock'],
            ]) . '</script>'
            . '</head></html>';

        // Schema: 'preis' is typed 'price' with role 'value' — foreign name, typed commerce field.
        $schema = [
            new Field('titel', 'string', false, 'high', null, [], 'identity'),
            new Field('preis', 'price',  false, 'high', null, [], 'value'),
            new Field('url',   'url',    false, 'med',  null, [], 'meta'),
        ];

        // llm = null → deterministic-only path. Before fix this returns null.
        $rec = (new SingleRecordExtractor($this->scraper($html), null, 'haiku', $schema))
            ->extract('https://ladeprodukt.test/zx500');

        $this->assertNotNull($rec, 'type-driven value aliasing must yield a non-null record');
        $this->assertSame('Schnellladegerät ZX500', $rec['titel'], 'JSON-LD name → titel via identity aliasing');
        $this->assertSame('399', $rec['preis'], 'JSON-LD price → preis via type-driven value aliasing');
    }

    // ── Part C: objective + location-aware extraction ────────────────────────

    /**
     * Test 1: location set, deterministic gave name+address, FakeLlm verification returns all-empty
     * → extract() returns null (off-target rejection).
     */
    public function test_location_off_target_returns_null_when_llm_returns_all_empty(): void
    {
        // Page has name + address (contact role) → triggers LLM location verification.
        $html = '<meta property="og:site_name" content="Global HQ Corp">'
            . '<address>123 Main Street, New York</address>';
        $llm = (new FakeLlm())->pushExtract(['name' => '', 'phone' => '', 'email' => '', 'address' => '']);
        $rec = (new SingleRecordExtractor(
            $this->scraper($html),
            $llm,
            'haiku',
            ['name', 'phone', 'email', 'address'],
            12000,
            'Find dentists',
            'Casablanca',
        ))->extract('https://globalcorp.example/');

        $this->assertNull($rec, 'off-target LLM all-empty response must drop the record');
        $this->assertCount(1, $llm->calls, 'LLM must be called once for location verification');
    }

    /**
     * Test 2: location set, FakeLlm verification returns proper fields → record kept with LLM's name.
     */
    public function test_location_llm_verification_keeps_record_with_corrected_name(): void
    {
        $html = '<meta property="og:site_name" content="Tagline Only">'
            . '<address>Rue Hassan II, Casablanca</address>';
        $llm = (new FakeLlm())->pushExtract([
            'name' => 'Cabinet Dentaire Hassan II', 'phone' => '+212522360890',
            'email' => '', 'address' => 'Rue Hassan II, Casablanca',
        ]);
        $rec = (new SingleRecordExtractor(
            $this->scraper($html),
            $llm,
            'haiku',
            ['name', 'phone', 'email', 'address'],
            12000,
            'Find dentists',
            'Casablanca',
        ))->extract('https://cabinet-hassan.example/');

        $this->assertNotNull($rec, 'on-target record must be kept');
        $this->assertSame('Cabinet Dentaire Hassan II', $rec['name'], 'LLM corrected name must be used');
    }

    /**
     * Test 3: location set but record has NO address-role field → LLM NOT triggered by location
     * (only thinness trigger). An address-less but otherwise complete deterministic record
     * must NOT trigger a location-verification LLM call.
     */
    public function test_location_does_not_trigger_llm_when_no_address_role_field(): void
    {
        // Schema has only name (identity) + price (value) — no address/contact field.
        $html = '<script type="application/ld+json">' . json_encode([
            '@type' => 'Product', 'name' => 'Some Widget',
            'offers' => ['price' => '99'],
        ]) . '</script>';
        $schema = [
            new Field('name',  'string', false, 'high', null, [], 'identity'),
            new Field('price', 'string', false, 'high', null, [], 'value'),
        ];
        $llm = new FakeLlm();
        $rec = (new SingleRecordExtractor(
            $this->scraper($html),
            $llm,
            'haiku',
            $schema,
            12000,
            'Find products',
            'Casablanca',
        ))->extract('https://shop.example/widget');

        $this->assertNotNull($rec, 'complete deterministic record without address must be kept');
        $this->assertSame([], $llm->calls, 'LLM must NOT be called when no address-role field exists');
    }

    /**
     * Test 4: system prompt contains objective + location strings when provided.
     */
    public function test_system_prompt_contains_objective_and_location(): void
    {
        $html = '<html><body>unstructured</body></html>';
        $llm = (new FakeLlm())->pushExtract(['name' => 'Test', 'phone' => '+15125550100', 'email' => '', 'address' => '']);
        (new SingleRecordExtractor(
            $this->scraper($html),
            $llm,
            'haiku',
            ['name', 'phone', 'email', 'address'],
            12000,
            'Find dentists in Morocco',
            'Casablanca',
        ))->extract('https://test.example/');

        $system = $llm->lastSystemMessage();
        $this->assertStringContainsString('Find dentists in Morocco', $system);
        $this->assertStringContainsString('Casablanca', $system);
    }

    // ── Part Task-4A: host-name guard ────────────────────────────────────────

    /**
     * A directory homepage whose only derivable name equals the site host (e.g. "MonDentiste.ma"
     * for www.mondentiste.ma) must be rejected — the host-name guard blanks the name before
     * the gate, and with no real name and no value field the row is dropped (null).
     */
    public function test_host_name_is_rejected_and_row_dropped(): void
    {
        // Page has an og:site_name that is just the domain name — a directory site, not a practice.
        $html = '<meta property="og:site_name" content="MonDentiste.ma">'
            . '<p>Find dentists across Morocco</p>';

        // No LLM, no value fields — gate must drop the row because name = host.
        $result = (new SingleRecordExtractor($this->scraper($html)))
            ->extract('https://www.mondentiste.ma/');

        $this->assertNull($result, 'host-like name must be rejected and the row dropped');
    }

    /**
     * A real practice page with a genuine name and a value field must still pass the guard
     * unchanged — a legitimate name that happens to share a word with the host must not be
     * rejected (only exact/substring host matches are blocked).
     */
    public function test_real_name_with_value_field_is_kept_by_host_name_guard(): void
    {
        // Real practice: name is "Cabinet Dentaire Amine" — does NOT resemble host "clinic-amine.ma".
        $html = '<meta property="og:site_name" content="Cabinet Dentaire Amine">'
            . '<a href="tel:+212522001122">x</a>';

        $result = (new SingleRecordExtractor($this->scraper($html)))
            ->extract('https://clinic-amine.ma/');

        $this->assertNotNull($result, 'legitimate name must not be rejected by the host-name guard');
        $this->assertSame('Cabinet Dentaire Amine', $result['name']);
    }

    /**
     * Part-1c RED test: JSON-LD must be fed into the LLM fallback text.
     *
     * Schema: titel (identity), verfuegbarkeit (type:string, role:value), url (meta).
     * The availability is ONLY in JSON-LD — no visible text on the page.
     * Before the fix: toText() strips all <script> → LLM sees no structured data → can't fill field.
     * After the fix: toText() appends JSON-LD content → LLM user message contains 'InStock'.
     */
    public function test_json_ld_is_fed_to_llm_fallback_for_untyped_foreign_value_field(): void
    {
        // JSON-LD-only: availability only in JSON-LD, typed 'string' so type-aliasing can't help.
        $html = '<html><head>'
            . '<script type="application/ld+json">' . json_encode([
                '@type'  => 'Product',
                'name'   => 'Schnellladegerät ZX500',
                'offers' => ['price' => '399', 'availability' => 'https://schema.org/InStock'],
            ]) . '</script>'
            . '</head></html>';

        // Schema: verfuegbarkeit typed 'string' (not 'availability') so type-aliasing won't map it.
        $schema = [
            new Field('titel',          'string', false, 'high', null, [], 'identity'),
            new Field('verfuegbarkeit', 'string', false, 'high', null, [], 'value'),
            new Field('url',            'url',    false, 'med',  null, [], 'meta'),
        ];

        // FakeLlm: returns verfuegbarkeit filled so the row passes the gate.
        $llm = (new FakeLlm())->pushExtract(['titel' => '', 'verfuegbarkeit' => 'in stock', 'url' => '']);

        $rec = (new SingleRecordExtractor($this->scraper($html), $llm, 'haiku', $schema))
            ->extract('https://ladeprodukt.test/zx500');

        // The JSON-LD blob must appear in the LLM user message (proves toText() includes JSON-LD).
        $userMsg = $llm->lastUserMessage();
        $this->assertStringContainsString('InStock', $userMsg,
            'JSON-LD availability must appear in LLM user message after fix');

        // Row must be kept (FakeLlm supplied verfuegbarkeit → gate passes).
        $this->assertNotNull($rec, 'row must be kept when LLM supplies the value field');
        $this->assertSame('in stock', $rec['verfuegbarkeit'], 'FakeLlm value preserved in record');
    }

    public function test_recipe_record_is_used_when_the_reader_has_one(): void
    {
        $schema = [new Field('title', 'string', false, 'med', null, [], 'identity'), new Field('location'), new Field('url', 'url')];
        $reader = new \App\Test\Support\FakePageReader([\App\Test\Support\FakePageReader::page([['title' => 'Engineer', 'location' => 'Remote']], 'recipe', 'detail')]);
        $scraper = new class implements ScrapeProvider {
            public int $calls = 0;
            public function fetch(string $url, array $opts = []): string { $this->calls++; return ''; }
        };
        $sre = new SingleRecordExtractor($scraper, null, 'm', $schema);
        $sre->useReader($reader);

        $rec = $sre->extract('https://board.test/jobs/view/1');

        $this->assertSame(['title' => 'Engineer', 'location' => 'Remote', 'url' => 'https://board.test/jobs/view/1'], $rec);
        $this->assertSame(['recipe_only' => true], $reader->calls[0]['hints'], 'the reader is asked for its recipe only');
        $this->assertSame('record', $reader->calls[0]['mode']);
        $this->assertSame(0, $scraper->calls, 'no scrape when the recipe answered');
    }

    public function test_generic_path_runs_when_no_recipe_answers(): void
    {
        $reader = new \App\Test\Support\FakePageReader([\App\Test\Support\FakePageReader::page([], 'none', null)]);
        $sre = new SingleRecordExtractor($this->scraper('<meta property="og:site_name" content="Smile Dental Austin"><a href="tel:+15125550142">x</a>'));
        $sre->useReader($reader);

        $rec = $sre->extract('https://smileaustin.example/');

        $this->assertSame('Smile Dental Austin', $rec['name']);
        $this->assertCount(1, $reader->calls);
    }

    public function test_skip_recipe_does_not_ask_the_reader(): void
    {
        $reader = new \App\Test\Support\FakePageReader();
        $sre = new SingleRecordExtractor($this->scraper('<meta property="og:site_name" content="Smile Dental Austin"><a href="tel:+15125550142">x</a>'));
        $sre->useReader($reader);

        $rec = $sre->extract('https://smileaustin.example/', ['skip_recipe' => true]);

        $this->assertSame('Smile Dental Austin', $rec['name']);
        $this->assertSame([], $reader->calls);
    }
    public function test_no_llm_call_once_the_llm_budget_is_spent(): void
    {
        $meter = new \App\Lib\Harvester\LlmMeter();
        $meter->setCapUsd(0.01);
        $meter->record('single_record', 'claude-haiku', 1_000_000, 0);
        $llm = new \App\Lib\Harvester\Llm\FakeLlm();
        $scraper = new class implements \App\Lib\Harvester\Provider\ScrapeProvider {
            public function fetch(string $url, array $opts = []): string
            {
                return '<meta property="og:site_name" content="Dr Smith Dental"><a href="tel:+15125550142">x</a>';
            }
        };
        $sre = new SingleRecordExtractor($scraper, $llm, 'm', [], 12000, 'dentists', 'Austin', $meter);

        $rec = $sre->extract('https://practice.test/');

        $this->assertCount(0, $llm->calls, 'no LLM call over budget');
        $this->assertSame('Dr Smith Dental', $rec['name'] ?? null, 'the deterministic record stands (no empty LLM answer drops it)');
    }
}
