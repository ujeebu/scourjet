<?php
namespace App\Test\Read;

use App\Lib\Harvester\Field;
use App\Lib\Harvester\Knowledge\Recipe;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use PHPUnit\Framework\TestCase;

/**
 * A recipe's mapping learned from a record that lacked some keys maps those keys once a record holds them, and an LLM
 * pair whose value is not of its column's kind is no pair. Battery run 1 (pdf-table-libraries, search 92a1adf36e7e8fd3):
 * the github page recipe's mapping was learned from a first answer with no star count, the LLM paired its description
 * with the Repository column, and every later repository page's "10.9k" stars, licence-less record and update date were
 * dropped: Stars stayed empty on all 20 rows.
 */
final class RecipeMappingGrowsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_mapgrow_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return list<Field> the run's columns */
    private static function schema(): array
    {
        return [new Field('Library', 'string', true, 'high', null, [], 'identity'), new Field('Repository', 'url', false, 'high', null, [], 'meta'),
            new Field('Stars', 'number', false, 'high', null, [], 'value'), new Field('Licence', 'string', false, 'high', null, [], 'value'),
            new Field('Latest release', 'date', false, 'high', null, [], 'value'), new Field('platform', 'string', false, 'high', null, [], 'value'),
            new Field('language', 'string', false, 'high', null, [], 'value')];
    }

    private static function recipe(): Recipe
    {
        return new Recipe('github/page', 'github.com', 'page', 'https://github.com/{owner}/{repo}', [], [], 1);
    }

    /** The recipe's answer for a page that is no repository (github.com/topics/pdf-extraction, saved by the run): no stars, no url. */
    private const BARE = ['result' => ['description' => 'Camelot: PDF Table Extraction for Humans. Contribute to atlanhq/camelot development by creating an account on GitHub.',
        'forks' => null, 'image' => 'https://opengraph.githubassets.com/4a47/atlanhq/camelot', 'stars' => null,
        'title' => 'GitHub - atlanhq/camelot: Camelot: PDF Table Extraction for Humans', 'updated' => null, 'url' => null], 'success' => true];

    /** The recipe's answer for github.com/jsvine/pdfplumber, saved by the run. */
    private const REPO = ['result' => ['description' => 'Plumb a PDF for detailed information about each char, rectangle, line, et cetera - and easily extract text and tables. - jsvine/pdfplumber',
        'forks' => '957', 'image' => 'https://opengraph.githubassets.com/6560/jsvine/pdfplumber', 'stars' => '10.9k',
        'title' => 'GitHub - jsvine/pdfplumber: Plumb a PDF for detailed information', 'updated' => '2026-11-21T02:32:01.000Z',
        'url' => 'https://github.com/jsvine/pdfplumber'], 'success' => true];

    public function test_keys_a_later_record_holds_are_mapped_and_a_description_is_never_a_repository(): void
    {
        $cache = $this->dir . '/mappings.json';
        // The run's LLM answer to the first record's leftovers.
        $llm = (new FakeLlm())->pushExtract(['pairs' => [['recipe_field' => 'description', 'schema_field' => 'Repository']]]);
        $first = (new RecipeFieldMapper($llm, 'm', $cache))->map(self::recipe(), self::BARE, self::schema(), 'record');
        $this->assertArrayNotHasKey('Repository', $first[0] ?? [], 'a description text is no url column value');
        $this->assertCount(1, $llm->calls);

        // A later pass (the mapping read from its cache): the repository page's stars, url and update date are mapped.
        $llm2 = new FakeLlm();
        $rows = (new RecipeFieldMapper($llm2, 'm', $cache))->map(self::recipe(), self::REPO, self::schema(), 'record');
        $this->assertSame('10.9k', $rows[0]['Stars'] ?? null);
        $this->assertSame('https://github.com/jsvine/pdfplumber', $rows[0]['Repository'] ?? null);
        $this->assertSame('2026-11-21T02:32:01.000Z', $rows[0]['Latest release'] ?? null);
        $this->assertCount(1, $llm2->calls, 'one call, for the new key nothing else pairs');
        $this->assertStringContainsString('- forks: 957', $llm2->promptText(0));
        $this->assertStringNotContainsString('- stars', $llm2->promptText(0), 'stars, url and updated pair by name and type');

        // Learned once: the next record asks nothing and maps the same.
        $llm3 = new FakeLlm();
        $again = (new RecipeFieldMapper($llm3, 'm', $cache))->map(self::recipe(), self::REPO, self::schema(), 'record');
        $this->assertSame($rows, $again);
        $this->assertCount(0, $llm3->calls);
    }

    public function test_a_mapping_cached_with_a_pair_of_the_wrong_kind_heals_on_the_next_record(): void
    {
        $cache = $this->dir . '/mappings.json';
        // The mapping battery run 1 left in its cache (knowledge/ujeebu/mappings.json), from before the keys were kept.
        $key = 'github/page|' . substr(md5(implode('|', array_map(static fn(Field $f): string => $f->name . ':' . $f->type . ':' . $f->role, self::schema()))), 0, 12);
        file_put_contents($cache, json_encode([$key => ['title' => 'Library', 'description' => 'Repository']]));

        $rows = (new RecipeFieldMapper(new FakeLlm(), 'm', $cache))->map(self::recipe(), self::REPO, self::schema(), 'record');
        $this->assertSame('https://github.com/jsvine/pdfplumber', $rows[0]['Repository'] ?? null, 'the url, not the description');
        $this->assertSame('10.9k', $rows[0]['Stars'] ?? null);
        $this->assertSame('GitHub - jsvine/pdfplumber: Plumb a PDF for detailed information', $rows[0]['Library'] ?? null, 'the pair it held stands');
    }

    public function test_a_mapping_with_nothing_new_to_learn_is_served_from_its_cache_unchanged(): void
    {
        $cache = $this->dir . '/mappings.json';
        $llm = new FakeLlm();
        (new RecipeFieldMapper($llm, 'm', $cache))->map(self::recipe(), self::REPO, self::schema(), 'record');
        $before = (string) file_get_contents($cache);
        (new RecipeFieldMapper(new FakeLlm(), 'm', $cache))->map(self::recipe(), self::BARE, self::schema(), 'record');
        $this->assertSame($before, (string) file_get_contents($cache), 'a record with fewer keys changes nothing');
    }
}
