<?php
namespace App\Test\Read;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\RulesStore;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\LayoutRecipes;
use App\Lib\Harvester\Read\PageCache;
use App\Lib\Harvester\Read\RecipeFieldMapper;
use App\Lib\Harvester\Read\UjeebuPageReader;
use PHPUnit\Framework\TestCase;

/** The page reader reads a detail page with its layout's learned recipe, with no LLM call, once the LLM read the layout's first pages. */
final class LearnedRecipeReadTest extends TestCase
{
    private const NAMES = ['Dr Amina Benali', 'Dr Karim Idrissi', 'Cabinet Nour Dental', 'Dr Sara Alaoui'];

    private static function page(int $i): string
    {
        return '<html><head><title>' . self::NAMES[$i] . '</title></head><body><nav><a href="/">Home</a></nav><div class="profile"><h1>' . self::NAMES[$i] . '</h1>'
            . '<p>' . str_repeat('A dental practice with a long history of care. ', 20) . '</p>'
            . '<div class="contact"><span class="tel">05 37 ' . sprintf('%02d %02d %02d', $i + 10, $i + 20, $i + 30) . '</span></div></div></body></html>';
    }

    public function test_the_fourth_detail_page_of_a_layout_is_read_by_the_recipe_the_first_three_taught(): void
    {
        $http = new ArrayHttpTransport();
        $meter = new CostMeter();
        foreach ([0, 1, 2, 3] as $i) {
            $http->on('/scrape', new HttpResponse(200, self::page($i)));
        }
        $llm = new FakeLlm();
        foreach ([0, 1, 2] as $i) {
            $llm->pushExtract(['name' => self::NAMES[$i], 'phone' => sprintf('+21253%d%d%d', $i + 710, $i + 20, $i + 30)]);
        }
        $uj = new UjeebuProvider($http, $meter, 'ujeebu-prod', 'https://api.test', 'ApiKey', 'K', 0.0);
        $reader = new UjeebuPageReader($uj, UjeebuKnowledge::load(sys_get_temp_dir() . '/sj_no_sync_' . bin2hex(random_bytes(3)), __DIR__ . '/../fixtures/knowledge/read'),
            new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null), $uj, $meter);
        $cache = new PageCache(sys_get_temp_dir() . '/sj_learned_' . bin2hex(random_bytes(4)));
        $cache->rememberHost('dir.example', ['html_record']);   // the host's detail pages are read from their HTML
        $reader->useCache($cache);
        $store = new RulesStore(null);
        $reader->useRecipes(new LayoutRecipes($store));
        $schema = [new Field('name', 'string', role: 'identity'), new Field('phone', 'phone')];

        foreach ([0, 1, 2] as $i) {
            $out = $reader->read('https://dir.example/dentist/p-' . ($i + 1), $schema, 'record', ['want' => ['phone']]);
            $this->assertSame('html-llm', $out['via']);
        }
        $out = $reader->read('https://dir.example/dentist/p-4', $schema, 'record', ['want' => ['phone']]);

        $this->assertSame('learned-recipe', $out['via']);
        $this->assertSame([['name' => 'Dr Sara Alaoui', 'phone' => '05 37 13 23 33']], $out['entries']);
        $this->assertCount(3, $llm->calls, 'no LLM call for the fourth page');
        $this->assertNotNull($out['html'], 'the page is handed on for the trace and attribution checks');
        $this->assertNotNull($store->recipe('dir.example', '/dentist/{id}', 'record'));
    }

    public function test_the_recipes_are_on_with_three_pages_to_learn_from_and_a_spot_check_every_tenth_page(): void
    {
        $cfg = \App\Lib\Harvester\HarvesterConfig::fromFile(dirname(__DIR__, 2) . '/app/Config/harvester.yml');
        $this->assertTrue($cfg->recipesEnabled());
        $this->assertSame([3, 10, 3, 30, 1], [$cfg->recipesLearnPages(), $cfg->recipesSpotEvery(), $cfg->recipesMaxFailures(), $cfg->recipesExpiryDays(), $cfg->recipesDropAfterMarks()]);
        $this->assertFalse(\App\Lib\Harvester\HarvesterConfig::fromArray(['recipes' => ['enabled' => false]])->recipesEnabled());
    }
}
