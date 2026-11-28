<?php
namespace App\Test\Read;

use App\Lib\Harvester\Field;
use App\Lib\Harvester\Knowledge\Recipe;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use PHPUnit\Framework\TestCase;

class RecipeFieldMapperTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_map_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function listing(): Recipe
    {
        return new Recipe('board/listing', 'board.test', 'listing', 'https://board.test/{slug}', ['jobs'], [], 1);
    }

    public function test_maps_list_items_by_name_alias_and_type(): void
    {
        $schema = [
            new Field('name'),
            new Field('company'),
            new Field('website', 'url'),
            new Field('contact_email', 'email'),
        ];
        $out = ['success' => true, 'result' => ['jobs' => [
            ['title' => 'Engineer', 'company' => 'Acme', 'link' => 'https://acme.test/jobs/1', 'mail' => 'hr@acme.test'],
            ['title' => 'Designer', 'company' => 'Beta', 'link' => 'https://beta.test/jobs/2', 'mail' => 'jobs@beta.test'],
        ]]];
        $rows = (new RecipeFieldMapper(null, 'm', $this->dir . '/mappings.json'))->map($this->listing(), $out, $schema);

        $this->assertCount(2, $rows);
        $this->assertSame('Engineer', $rows[0]['name'], 'title → name by alias');
        $this->assertSame('Acme', $rows[0]['company'], 'same name');
        $this->assertSame('https://acme.test/jobs/1', $rows[0]['website'], 'url-typed field takes the link');
        $this->assertSame('hr@acme.test', $rows[0]['contact_email'], 'email-typed field takes the e-mail value');
        $this->assertSame('https://acme.test/jobs/1', $rows[0]['_detail_url'], 'item link kept as the detail URL');
    }

    public function test_unmappable_recipe_fields_are_ignored(): void
    {
        $schema = [new Field('name'), new Field('phone', 'phone')];
        $out = ['result' => ['jobs' => [
            ['title' => 'Engineer', 'zzz_internal' => 'x1', 'tracking' => ['a' => 1]],
            ['zzz_internal' => 'x2'],                       // nothing mappable: no empty row
            ['title' => 'Designer', 'zzz_internal' => 'x3'],
        ]]];
        $llm = new FakeLlm();   // answers {} — maps nothing
        $rows = (new RecipeFieldMapper($llm, 'm', $this->dir . '/mappings.json'))->map($this->listing(), $out, $schema);

        $this->assertSame([['name' => 'Engineer'], ['name' => 'Designer']], $rows, 'leftover fields dropped, no empty rows');
    }

    public function test_llm_maps_leftovers_once_and_caches_per_recipe_and_schema(): void
    {
        $schema = [new Field('name'), new Field('pay')];
        $out = ['result' => ['jobs' => [['title' => 'Engineer', 'comp_range' => '$100k']]]];
        $llm = (new FakeLlm())->pushExtract(['pairs' => [['recipe_field' => 'comp_range', 'schema_field' => 'pay']]]);
        $cache = $this->dir . '/mappings.json';

        $rows = (new RecipeFieldMapper($llm, 'm', $cache))->map($this->listing(), $out, $schema);
        $this->assertSame('$100k', $rows[0]['pay']);
        $this->assertCount(1, $llm->calls);
        $this->assertFileExists($cache);

        // A new mapper (next run) reads the cache: no second LLM call.
        $llm2 = new FakeLlm();
        $rows2 = (new RecipeFieldMapper($llm2, 'm', $cache))->map($this->listing(), $out, $schema);
        $this->assertSame('$100k', $rows2[0]['pay']);
        $this->assertCount(0, $llm2->calls, 'mapping cached per recipe and schema signature');
    }

    public function test_detail_record_nested_object_is_flattened(): void
    {
        $r = new Recipe('news/detail', 'news.test', 'detail', 'https://news.test/a/{slug}', ['article'], [], 5);
        $out = ['result' => ['article' => ['headline' => 'Big news', 'published' => '2026-01-01']]];
        $rows = (new RecipeFieldMapper(null, 'm', null))->map($r, $out, [new Field('title'), new Field('published', 'date')]);
        $this->assertSame([['title' => 'Big news', 'published' => '2026-01-01']], $rows);
    }

    public function test_failed_llm_mapping_is_not_cached(): void
    {
        $schema = [new Field('name'), new Field('pay')];
        $out = ['result' => ['jobs' => [['title' => 'Engineer', 'comp_range' => '$100k']]]];
        $cache = $this->dir . '/mappings.json';
        $throwing = new class implements \App\Lib\Harvester\Llm\Llm {
            public int $calls = 0;
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array { $this->calls++; throw new \RuntimeException('LLM down'); }
        };
        $prev = ini_set('error_log', '/dev/null');
        $rows = (new RecipeFieldMapper($throwing, 'm', $cache))->map($this->listing(), $out, $schema);
        ini_set('error_log', (string) $prev);

        $this->assertSame([['name' => 'Engineer']], $rows, 'name/alias mapping still applies');
        $this->assertFileDoesNotExist($cache, 'a failed LLM mapping is not cached');

        $llm = (new FakeLlm())->pushExtract(['pairs' => [['recipe_field' => 'comp_range', 'schema_field' => 'pay']]]);
        $rows = (new RecipeFieldMapper($llm, 'm', $cache))->map($this->listing(), $out, $schema);
        $this->assertCount(1, $llm->calls, 'the next read asks the LLM again');
        $this->assertSame('$100k', $rows[0]['pay']);
    }

    public function test_nested_object_name_never_takes_the_identity(): void
    {
        $out = ['result' => ['jobs' => [
            ['title' => 'Engineer', 'company' => ['name' => 'Acme', 'url' => 'https://acme.test'], 'location' => 'Remote'],
            ['title' => 'Designer', 'company' => ['name' => 'Beta'], 'location' => 'Paris'],
        ]]];
        $rows = (new RecipeFieldMapper(null, 'm', null))->map($this->listing(), $out, [new Field('name'), new Field('location')]);
        $this->assertSame(['Engineer', 'Designer'], array_column($rows, 'name'), "the item's own title wins over company.name");
        $this->assertSame('Remote', $rows[0]['location']);
    }

    public function test_nested_field_is_used_when_the_item_has_no_own_candidate(): void
    {
        $out = ['result' => ['jobs' => [['company' => ['name' => 'Acme'], 'salary' => '$1']]]];
        $rows = (new RecipeFieldMapper(null, 'm', null))->map($this->listing(), $out, [new Field('name'), new Field('salary')]);
        $this->assertSame([['name' => 'Acme', 'salary' => '$1']], $rows);
    }

    public function test_detail_recipe_lists_are_not_rows(): void
    {
        $r = new Recipe('shop/product', 'shop.test', 'detail', 'https://shop.test/p/{id}', ['title', 'price'], [], 5);
        $out = ['result' => ['title' => 'Lamp', 'price' => '10', 'reviews' => [['name' => 'Ann', 'text' => 'ok'], ['name' => 'Bob']]]];
        $schema = [new Field('name'), new Field('price', 'price')];
        $this->assertSame([['name' => 'Lamp', 'price' => '10']], (new RecipeFieldMapper(null, 'm', null))->map($r, $out, $schema));

        // A listing recipe read as a record: also one record unless its fields name the list.
        $l = new Recipe('shop/list', 'shop.test', 'listing', 'https://shop.test/c/{id}', ['products'], [], 5);
        $page = ['result' => ['title' => 'Lamps', 'price' => 'from 5', 'related' => [['name' => 'Ann'], ['name' => 'Bob']]]];
        $this->assertSame([['name' => 'Lamps', 'price' => 'from 5']], (new RecipeFieldMapper(null, 'm', null))->map($l, $page, $schema, 'record'));
    }

    public function test_rows_without_identity_are_dropped(): void
    {
        $out = ['result' => ['jobs' => [['title' => 'Engineer', 'location' => 'Remote'], ['location' => 'Paris']]]];
        $rows = (new RecipeFieldMapper(null, 'm', null))->map($this->listing(), $out, [new Field('name'), new Field('location')]);
        $this->assertSame([['name' => 'Engineer', 'location' => 'Remote']], $rows);
    }

    public function test_detail_record_with_list_or_empty_fields_is_one_record(): void
    {
        $r = new Recipe('news/detail', 'news.test', 'detail', 'https://news.test/doc/{id}', ['title', 'description', 'image', 'url'], [], 5);
        $schema = [new Field('name'), new Field('description'), new Field('image', 'url')];
        foreach ([['https://news.test/a.jpg'], [], 'https://news.test/a.jpg'] as $image) {
            $out = ['success' => true, 'result' => ['title' => 'Claim checked', 'description' => 'False', 'image' => $image, 'url' => 'https://news.test/doc/1']];
            $this->assertCount(1, RecipeFieldMapper::items($r, $out, 'record'), 'image ' . json_encode($image));
            $this->assertCount(1, RecipeFieldMapper::items($r, $out, 'listing'), 'a detail recipe is one record in any mode');
            $rows = (new RecipeFieldMapper(null, 'm', null))->map($r, $out, $schema, 'record');
            $this->assertSame('Claim checked', $rows[0]['name']);
            $this->assertSame('False', $rows[0]['description']);
        }
    }

    public function test_detail_recipe_naming_an_object_list_is_still_one_record(): void
    {
        $r = new Recipe('shop/product', 'shop.test', 'detail', 'https://shop.test/p/{id}', ['title', 'reviews'], [], 5);
        $out = ['result' => ['title' => 'Lamp', 'reviews' => [['name' => 'Ann', 'text' => 'ok'], ['name' => 'Bob', 'text' => 'meh']]]];
        $this->assertCount(1, RecipeFieldMapper::items($r, $out, 'listing'));
        $this->assertSame([['name' => 'Lamp']], (new RecipeFieldMapper(null, 'm', null))->map($r, $out, [new Field('name')]));
    }

    public function test_listing_with_an_empty_list_has_no_items(): void
    {
        $named = ['result' => ['jobs' => [], 'company' => 'Acme']];
        $this->assertSame([], RecipeFieldMapper::items($this->listing(), $named), 'the named list is empty');

        $unnamed = new Recipe('dir/listing', 'dir.test', 'listing', 'https://dir.test/{slug}', ['listings'], [], 1);
        $this->assertSame([], RecipeFieldMapper::items($unnamed, ['result' => ['results' => [], 'total' => 0]]), 'an empty top-level list');
        $this->assertCount(2, RecipeFieldMapper::items($unnamed, ['result' => ['results' => [['title' => 'A'], ['title' => 'B']], 'total' => 2]]));
    }
    public function test_a_field_named_by_one_word_of_a_schema_field_maps_to_it(): void
    {
        $items = [['title' => 'Nurse', 'company' => 'City Hospital', 'description' => 'Night shifts.', 'salary' => '50K', 'posted' => '2 days ago']];
        $schema = [
            new Field('job_title', 'string', true, 'high', null, [], 'identity'),
            new Field('company_name'), new Field('job_description'), new Field('salary_min', 'price'), new Field('salary_max', 'price'),
            new Field('date_posted'),
        ];
        $rows = (new RecipeFieldMapper(null, 'm', null))->mapItems('serp:jobs', $items, $schema);
        $this->assertSame('City Hospital', $rows[0]['company_name']);
        $this->assertSame('Night shifts.', $rows[0]['job_description']);
        $this->assertSame('2 days ago', $rows[0]['date_posted']);
        $this->assertNull($rows[0]['salary_min'] ?? null, 'two candidate fields: left to the LLM');
    }
    /** The word step never guesses: identity, numbers in text fields, values of another kind and fields of another entity are left to the LLM. */
    public function test_the_word_step_leaves_doubtful_matches_to_the_llm(): void
    {
        $map = static fn(array $items, array $schema) => (new RecipeFieldMapper(null, 'm', null))->mapItems('t', $items, $schema)[0] ?? [];

        // identity: "practice" is a specialty, not the practice's name
        $this->assertSame([], $map([['practice' => 'Orthodontics']], [new Field('practice_name', 'string', true, 'high', null, [], 'identity')]));

        $schema = [new Field('name', 'string', true, 'high', null, [], 'identity'), new Field('contact_name'), new Field('email_address'),
            new Field('job_position'), new Field('company_description')];
        $row = $map([['name' => 'Acme', 'contact' => '+1 555 010 0199', 'address' => '1 Main St', 'position' => 3,
            'company' => 'Acme Inc', 'description' => 'Build APIs.']], $schema);
        $this->assertNull($row['contact_name'] ?? null, 'a phone number is not a contact name');
        $this->assertNull($row['email_address'] ?? null, 'an email field takes only an email');
        $this->assertNull($row['job_position'] ?? null, 'a number (a rank) does not fill a text field');
        $this->assertNull($row['company_description'] ?? null, 'the record\'s own company field says this one belongs to another entity');
    }
    public function test_no_llm_mapping_once_the_llm_budget_is_spent(): void
    {
        $meter = new \App\Lib\Harvester\LlmMeter();
        $meter->setCapUsd(0.01);
        $meter->record('extract', 'claude-haiku', 1_000_000, 0);
        $llm = (new FakeLlm())->pushExtract(['pairs' => [['recipe_field' => 'org', 'schema_field' => 'employer']]]);
        $cache = $this->dir . '/budget.json';
        $schema = [new Field('name', 'string', true, 'high', null, [], 'identity'), new Field('employer')];

        $rows = (new RecipeFieldMapper($llm, 'm', $cache, $meter))->mapItems('t', [['name' => 'Ann', 'org' => 'Acme']], $schema, true);

        $this->assertCount(0, $llm->calls);
        $this->assertNull($rows[0]['employer'] ?? null);
        $this->assertFileDoesNotExist($cache, 'a mapping made without the LLM is not cached: it is asked again later');
    }

    public function test_only_the_carried_source_key_passes_through_unmapped(): void
    {
        $schema = [new Field('name', 'string', role: 'identity'), new Field('site', 'url')];
        $rows = (new RecipeFieldMapper(null, 'm', null))->mapItems('serp:maps', [
            ['title' => 'Ann', '__source_url' => 'https://maps.test/?cid=1', '__other' => 'x'],
        ], $schema);

        $this->assertSame('https://maps.test/?cid=1', $rows[0]['__source_url']);
        $this->assertArrayNotHasKey('__other', $rows[0]);
        $this->assertNull($rows[0]['site'] ?? null, 'the source page never maps into a url field');
    }
}
