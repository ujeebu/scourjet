<?php
namespace App\Test\Read;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use App\Lib\Harvester\Read\UjeebuPageReader;
use PHPUnit\Framework\TestCase;

/**
 * A detail page its site's recipe answers is read past the recipe for the wanted fields its answer leaves out. Battery run 1
 * (remote-go-jobs-eu, search 0969cfe1661cdbcf): the job-post recipes answer a post's company, city and dates only, so 15
 * posts read on their own pages gave no requirements and no salary; the answer below is the one the run saved for a
 * ClickHouse post.
 */
final class PastRecipeReadTest extends TestCase
{
    private ArrayHttpTransport $http;
    private CostMeter $meter;

    private const ANSWER = ['result' => ['job' => ['city' => 'Brooklyn', 'company' => 'ClickHouse', 'country' => 'US', 'employment_type' => 'FULL_TIME',
        'posted' => '2026-11-18T16:28:21.000Z', 'region' => 'NY', 'title' => 'Senior Software Engineer - Go SDK - Language Clients'],
        'url' => 'https://board.test/jobs/4491861445'], 'success' => true];
    private const TEXT = "# Senior Software Engineer - Go SDK\n\nClickHouse\n\n## What you bring\n- 5+ years writing Go in production\n- Kubernetes\n\nSalary: \$150,000 - \$200,000 a year";

    protected function setUp(): void
    {
        $this->http = new ArrayHttpTransport();
        $this->meter = new CostMeter();
    }

    private function reader(FakeLlm $llm): UjeebuPageReader
    {
        $knowledge = UjeebuKnowledge::load(sys_get_temp_dir() . '/sj_no_sync_' . bin2hex(random_bytes(3)), __DIR__ . '/../fixtures/knowledge/read');
        $uj = new UjeebuProvider($this->http, $this->meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
        return new UjeebuPageReader($uj, $knowledge, new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null), null, $this->meter);
    }

    /** @return list<Field> the run's columns */
    private static function schema(): array
    {
        return [new Field('Company', role: 'identity'), new Field('Job title'), new Field('Salary range'), new Field('Requirements')];
    }

    private function serve(): void
    {
        $this->http->on('/scrape', new HttpResponse(200, (string) json_encode(self::ANSWER), ['Ujb-credits' => '5']))
            ->on('/markdown', new HttpResponse(200, (string) json_encode(['markdown' => self::TEXT]), ['Ujb-credits' => '5']));
    }

    public function test_the_wanted_fields_a_recipe_leaves_out_are_read_from_the_pages_own_text_the_recipes_values_kept(): void
    {
        $this->serve();
        $llm = (new FakeLlm())->pushExtract(['record' => ['Company' => 'ClickHouse Inc', 'Requirements' => '5+ years writing Go in production; Kubernetes',
            'Salary range' => '$150,000 - $200,000 a year']]);

        $out = $this->reader($llm)->read('https://board.test/acme', self::schema(), 'record', ['want' => ['Requirements', 'Salary range']]);

        $e = $out['entries'][0];
        $this->assertSame('ClickHouse', $e['Company'], 'the recipe\'s value stands');
        $this->assertSame('5+ years writing Go in production; Kubernetes', $e['Requirements'] ?? null);
        $this->assertSame('$150,000 - $200,000 a year', $e['Salary range'] ?? null);
        $this->assertCount(1, $llm->calls, 'one record read of the page text');
        $this->assertStringContainsString('What you bring', (string) $out['text'], 'the page text the values are checked against');
        $this->assertContains('Company', $out['own_data'], 'the recipe\'s fields are traced to it');
        $this->assertSame(10, $out['credits'], 'the recipe and the page text');
    }

    public function test_a_read_that_names_no_wanted_field_takes_the_recipes_answer_as_it_always_did(): void
    {
        $this->serve();
        $llm = new FakeLlm();
        $out = $this->reader($llm)->read('https://board.test/acme', self::schema(), 'record');
        $this->assertSame('recipe', $out['via']);
        $this->assertSame('ClickHouse', $out['entries'][0]['Company']);
        $this->assertCount(0, $llm->calls);
    }

    public function test_a_field_the_text_never_gives_on_a_host_is_not_looked_for_past_its_recipe_there_again(): void
    {
        $this->serve();
        $llm = new FakeLlm();   // every read of the text gives nothing
        $reader = $this->reader($llm);
        for ($i = 0; $i < UjeebuPageReader::HTML_RECORD_TRIES; $i++) {
            $this->serve();
            $reader->read('https://board.test/acme', self::schema(), 'record', ['want' => ['Requirements']]);
        }
        $calls = count($llm->calls);
        $this->serve();
        $out = $reader->read('https://board.test/acme', self::schema(), 'record', ['want' => ['Requirements']]);
        $this->assertSame('recipe', $out['via'], 'the recipe\'s answer, unread past it');
        $this->assertCount($calls, $llm->calls);
    }
}
