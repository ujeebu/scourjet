<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\DatasetStatus;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Planner;
use App\Lib\Harvester\Service\PlannerPlanDrafter;
use PHPUnit\Framework\TestCase;

final class PlannerPlanDrafterTest extends TestCase
{
    /** A jobs objective sees a jobs-capable site search filed under another category, and its job filters reach the inputs. */
    public function test_jobs_dataset_plan_sees_fitting_site_searches_and_keeps_job_params(): void
    {
        \App\Test\Support\FullKnowledge::need();
        $k = UjeebuKnowledge::fromDir(dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu');
        $llm = (new FakeLlm())->pushExtract([
            'seed_queries' => ['remote software engineer jobs'],
            'serp_inputs' => [['query' => 'software engineer', 'search_type' => 'jobs', 'remote' => true, 'date_posted' => 'week']],
            'entity_type' => 'job posting',
            'entity_plural' => 'jobs',
            'entity_synonyms' => ['positions', 'openings'],
        ]);
        $d = new Dataset('d1', 'default', 'Jobs', 'prompt', 'Remote software engineering jobs in the US',
            [['name' => 'job_title', 'type' => 'string', 'role' => 'identity'], ['name' => 'company_name', 'type' => 'string'], ['name' => 'location', 'type' => 'string']],
            [], [], [], [], [], DatasetStatus::Draft, []);

        $body = (new PlannerPlanDrafter(new Planner($llm, 'm', $k), $k))->draft($d);

        $this->assertMatchesRegularExpression('/other categories[^\n]*linkedin\.com\(query, location, posted\)/', $llm->promptText(0));
        $this->assertSame([['query' => 'software engineer', 'params' => ['search_type' => 'jobs', 'remote' => true, 'date_posted' => 'week']]], $body['inputs']);
        $this->assertSame('job posting', $body['entity_type'] ?? null, 'the plan keeps what one row is');
        $this->assertSame(['jobs', 'positions', 'openings'], $body['entity_terms'] ?? null, 'and the words sources use for it');
    }

    public function test_the_planner_reads_what_search_types_resolved_to_and_keeps_the_items_qualifiers(): void
    {
        $dir = sys_get_temp_dir() . '/sj_ppd_' . bin2hex(random_bytes(3));
        $rules = new \App\Lib\Harvester\Knowledge\RulesStore("$dir/rules.json");
        $rules->noteSearchType('videos', 'videos.example', 'video channel', 'entity');
        $llm = (new FakeLlm())->pushExtract(['seed_queries' => ['q'], 'entity_type' => 'offer',
            'item' => ['name' => 'Phone X', 'qualifiers' => [['name' => 'capacity', 'value' => '256 GB']]]]);
        $d = (new Dataset('d1', 'default', 'X', 'prompt', 'Video channels about cooking', [['name' => 'name', 'type' => 'string', 'role' => 'identity']],
            [], [], [], [], [], DatasetStatus::Draft, []))->with(['stats' => ['search_types' => ['videos' => ['entity' => 4]]]]);

        $body = (new PlannerPlanDrafter(new Planner($llm, 'm'), null, $rules))->draft($d);

        $this->assertStringContainsString('search_type videos: results on videos.example were the own pages of a video channel 1 of 1 times', $llm->promptText(0));
        $this->assertStringContainsString('IN THIS DATASET: search_type videos results were the entity\'s own pages 4 times', $llm->promptText(0));
        $this->assertSame(['name' => 'Phone X', 'qualifiers' => ['capacity' => '256 GB']], $body['item'] ?? null);
        @unlink("$dir/rules.json"); @rmdir($dir);
    }

    public function test_the_plan_gives_each_place_the_location_names_a_search_and_searches_unknown_site_searches_on_the_web(): void
    {
        $k = UjeebuKnowledge::fromDir(dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu');
        $llm = (new FakeLlm())->pushExtract([
            'seed_queries' => ['iPhone 17 Pro 256GB price', 'iPhone 17 Pro 256GB US price'],
            'site_searches' => [['site' => 'pubmed.ncbi.nlm.nih.gov', 'search' => ['term' => 'solid-state batteries']], ['site' => 'www.google.com', 'search' => ['q' => 'x']]],
            'entity_type' => 'price listing',
        ]);
        $d = new Dataset('d1', 'default', 'X', 'prompt', 'Collect prices of the iPhone 17 Pro 256 GB from major retailers in the US and the UK',
            [['name' => 'retailer', 'type' => 'string', 'role' => 'identity'], ['name' => 'price', 'type' => 'price']],
            ['serp_location' => 'US,UK', 'site_searches_as_queries' => [['site' => 'arxiv.org', 'query' => 'site:arxiv.org solid-state batteries', 'why' => 'no known site search for arxiv.org']]],
            [], [], [], [], DatasetStatus::Draft, []);

        $body = (new PlannerPlanDrafter(new Planner($llm, 'm', $k), $k))->draft($d);

        $this->assertSame(['iPhone 17 Pro 256GB price', 'iPhone 17 Pro 256GB US price', 'site:pubmed.ncbi.nlm.nih.gov solid-state batteries',
            'iPhone 17 Pro 256GB price UK', 'site:arxiv.org solid-state batteries'], $body['queries'],
            'the UK gets a search of its own; a site search with no known site search is a site: query, never dropped; a web search engine is neither');
        $this->assertSame([], $body['inputs']);
    }
}
