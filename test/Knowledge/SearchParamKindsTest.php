<?php
namespace App\Test\Knowledge;

use App\Lib\Harvester\Knowledge\{SearchParamKinds, SearchRecipe, UjeebuKnowledge};
use PHPUnit\Framework\TestCase;

/**
 * A site search parameter that names one specific entity (a company's board name, a ticker) is
 * told from the guide's own description of it, never from a list of sites.
 */
final class SearchParamKindsTest extends TestCase
{
    /** Over every site search of the bundled guides: the company boards and the filings' company, nothing else. */
    public function test_the_guides_entity_parameters_are_the_company_boards_and_tickers_only(): void
    {
        $k = UjeebuKnowledge::fromDir(UjeebuKnowledge::defaultBundleDir());
        $found = [];
        foreach ($k->searchRecipes() as $sr) {
            foreach ($sr->entityParams() as $p) { $found[] = $sr->domain . ':' . $p; }
        }
        sort($found);
        $this->assertSame(['greenhouse.io:company', 'lever.co:company', 'sec.gov:company', 'smartrecruiters.com:company'], $found);
    }

    public function test_search_words_places_languages_and_categories_are_not_entity_parameters(): void
    {
        $param = static fn(array $p): array => $p + ['name' => 'x', 'type' => 'string', 'enum' => null, 'pattern' => null, 'pattern_hint' => null, 'description' => ''];
        $this->assertTrue(SearchParamKinds::isEntity($param(['name' => 'company', 'pattern' => '^[a-z0-9-]+$', 'description' => 'Board name: the part after boards.example/.'])));
        $this->assertTrue(SearchParamKinds::isEntity($param(['name' => 'user_id', 'type' => 'int', 'description' => 'The account id from its profile URL.'])));
        $this->assertTrue(SearchParamKinds::isEntity($param(['name' => 'handle', 'pattern_hint' => 'must be the username from its profile URL'])), 'a format hint alone is a set format');
        // A free-text parameter, even one whose description names a company among other things, is search words.
        $this->assertFalse(SearchParamKinds::isEntity($param(['name' => 'query', 'description' => 'Job title, skill or company.'])));
        $this->assertFalse(SearchParamKinds::isEntity($param(['name' => 'tag', 'pattern' => '^[a-z-]+$', 'description' => 'Job tag: role or skill.'])), 'a topic written in a set format is still a topic');
        $this->assertFalse(SearchParamKinds::isEntity($param(['name' => 'city', 'pattern' => '^[a-z]+$', 'description' => 'Marketplace city slug.'])));
        $this->assertFalse(SearchParamKinds::isEntity($param(['name' => 'geo_id', 'type' => 'int', 'description' => 'Place id: the number after -g in its URLs.'])));
        $this->assertFalse(SearchParamKinds::isEntity($param(['name' => 'category', 'pattern' => '^[a-z_]+$', 'description' => 'Category slug from its URLs.'])));
        $this->assertFalse(SearchParamKinds::isEntity($param(['name' => 'language', 'pattern' => '^[a-z]{2}$', 'description' => 'Language of the store page.'])));
        // Without a set format a name is free text (a community named after its topic): not an entity parameter.
        $this->assertFalse(SearchParamKinds::isEntity($param(['name' => 'subreddit', 'description' => 'The name of a subreddit community.'])));
        $this->assertFalse(SearchParamKinds::isEntity($param(['name' => 'adults', 'type' => 'int', 'description' => 'Number of adult guests.'])));
        $this->assertFalse(SearchParamKinds::isEntity($param(['name' => 'posted', 'enum' => ['day', 'week'], 'description' => 'Posted in the last day or week.'])));
    }

    public function test_the_feed_s_description_is_kept_on_each_parameter(): void
    {
        $s = SearchRecipe::fromFeed(['domain' => 'x.test', 'category' => 'jobs', 'search' => ['recipe' => 'x/search', 'result_recipe' => 'x/listing',
            'url_template' => 'https://x.test/{company}', 'params' => [['name' => 'company', 'type' => 'string', 'required' => true, 'pattern' => '^[a-z]+$',
                'description' => 'Board name: the part after x.test/.']]]]);
        $this->assertSame('Board name: the part after x.test/.', $s->params[0]['description']);
        $this->assertSame(['company'], $s->entityParams());
    }
}
