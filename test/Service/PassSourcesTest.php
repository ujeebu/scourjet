<?php
namespace App\Test\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, PlanStatus, PlanVersion};
use App\Lib\Harvester\Service\EngineRunExecutor;
use PHPUnit\Framework\TestCase;

/** A pass reads its sources with what one row is: the dataset's own say, else the plan's. */
final class PassSourcesTest extends TestCase
{
    private static function dataset(array $sources): Dataset
    {
        return new Dataset('d1', 'default', 'x', 'prompt', 'x', [['name' => 'name', 'role' => 'identity']], $sources, [], [], [], [], DatasetStatus::Draft, []);
    }

    private static function plan(array $body): PlanVersion
    {
        return new PlanVersion('p1', 'd1', 1, 1, $body, PlanStatus::Approved, [], [], [], null, null);
    }

    public function test_the_entity_type_comes_from_the_dataset_else_the_plan(): void
    {
        $this->assertSame('channel', EngineRunExecutor::passSources(self::dataset(['mode' => 'search']), self::plan(['entity_type' => 'channel']))['entity_type'] ?? null);
        $this->assertSame('company', EngineRunExecutor::passSources(self::dataset(['entity_type' => 'company']), self::plan(['entity_type' => 'channel']))['entity_type']);
        $this->assertArrayNotHasKey('entity_type', EngineRunExecutor::passSources(self::dataset(['mode' => 'search']), self::plan(['queries' => ['q']])));
    }

    public function test_the_words_sources_use_for_the_entity_come_with_its_type(): void
    {
        $s = EngineRunExecutor::passSources(self::dataset([]), self::plan(['entity_type' => 'position', 'entity_terms' => ['jobs']]));
        $this->assertSame(['position', ['jobs']], [$s['entity_type'], $s['entity_terms'] ?? null]);
        $own = EngineRunExecutor::passSources(self::dataset(['entity_type' => 'company']), self::plan(['entity_type' => 'position', 'entity_terms' => ['jobs']]));
        $this->assertArrayNotHasKey('entity_terms', $own, "the dataset's own type comes without the plan's words");
    }

    public function test_a_search_not_wholly_in_english_gets_each_languages_entity_words_with_the_plans_type(): void
    {
        // The dentists canary's sources as drafted (no entity_type; terms in en, fr and ar), the planner's type and words.
        $draft = (array) json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/drafts/dentists-three-languages-no-entity-type.json'), true)['draft']['sources'];
        $s = EngineRunExecutor::passSources(self::dataset($draft), self::plan(['entity_type' => 'dentist', 'entity_terms' => ['dentists', 'dental clinic']]));
        $this->assertSame(['dentist', ['dentists', 'dental clinic', 'dentist', 'dentiste', 'طبيب أسنان']], [$s['entity_type'] ?? null, $s['entity_terms'] ?? null]);

        // A search wholly in English keeps the plan's words only, as before.
        $en = EngineRunExecutor::passSources(self::dataset(['languages' => ['en'], 'request_language' => 'en', 'terms' => [['language' => 'en', 'subject' => ['x'], 'entity' => ['retailer listing']]]]),
            self::plan(['entity_type' => 'retailer price listing', 'entity_terms' => ['retailers']]));
        $this->assertSame(['retailers'], $en['entity_terms'] ?? null);
    }

    public function test_the_item_a_request_names_comes_from_the_dataset_else_the_plan(): void
    {
        $plan = self::plan(['item' => ['name' => 'Phone X', 'qualifiers' => ['capacity' => '256 GB']]]);
        $this->assertSame(['name' => 'Phone X', 'qualifiers' => ['capacity' => '256 GB']], EngineRunExecutor::passSources(self::dataset(['mode' => 'search']), $plan)['item'] ?? null);
        $this->assertSame('Phone Y', EngineRunExecutor::passSources(self::dataset(['item' => ['name' => 'Phone Y', 'qualifiers' => []]]), $plan)['item']['name'] ?? null);
        $this->assertArrayNotHasKey('item', EngineRunExecutor::passSources(self::dataset(['mode' => 'search']), self::plan(['queries' => ['q']])));
    }

    public function test_a_search_type_whose_results_were_the_entitys_own_pages_is_kept(): void
    {
        $d = self::dataset(['mode' => 'search'])->with(['stats' => ['search_types' => ['videos' => ['entity' => 3, 'other' => 1], 'news' => ['list' => 4]]]]);
        $this->assertSame(['videos'], EngineRunExecutor::passSources($d, self::plan([]))['keep_search_types'] ?? null);
        $own = self::dataset(['serp_search_type' => 'videos'])->with(['stats' => ['search_types' => ['videos' => ['entity' => 3]]]]);
        $this->assertArrayNotHasKey('keep_search_types', EngineRunExecutor::passSources($own, self::plan([])), 'already its own type');
    }
}
