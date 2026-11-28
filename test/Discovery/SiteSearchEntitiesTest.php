<?php
namespace App\Test\Discovery;

use App\Lib\Harvester\Discovery\SiteSearchEntities;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use PHPUnit\Framework\TestCase;

/**
 * The operator's search "Remote PHP jobs that require a master's degree" called greenhouse.io,
 * lever.co and smartrecruiters.com with company=php: boards that do not exist (404). A site search
 * for one entity runs only with a name the request states, never with a word of its subject.
 */
final class SiteSearchEntitiesTest extends TestCase
{
    private const SOURCES = ['entity_type' => 'remote PHP job', 'entity_terms' => ['remote PHP jobs', 'PHP position'],
        'terms' => [['language' => 'en', 'subject' => [], 'entity' => ['remote PHP job', 'remote PHP jobs']]]];

    public function test_a_word_of_the_subject_is_never_a_board_name(): void
    {
        \App\Test\Support\FullKnowledge::need();
        $k = UjeebuKnowledge::fromDir(UjeebuKnowledge::defaultBundleDir());
        $topic = SiteSearchEntities::topicWords(self::SOURCES);
        $request = "Find remote PHP jobs that require or prefer a master's degree";
        foreach (['greenhouse.io', 'lever.co', 'smartrecruiters.com'] as $site) {
            $this->assertSame(['company' => 'php'], SiteSearchEntities::unnamed($k->searchRecipeFor($site), ['company' => 'php'], $request, $topic), $site);
        }
        // A board the request does not name at all is not run either (the planner's guess).
        $this->assertSame(['company' => 'gitlab'], SiteSearchEntities::unnamed($k->searchRecipeFor('greenhouse.io'), ['company' => 'gitlab'], $request, $topic));
        // A topic parameter takes the subject's words as it always did.
        $this->assertSame([], SiteSearchEntities::unnamed($k->searchRecipeFor('remoteok.com'), ['tag' => 'php'], $request, $topic));
        $this->assertSame([], SiteSearchEntities::unnamed($k->searchRecipeFor('linkedin.com'), ['query' => 'remote PHP jobs'], $request, $topic));
    }

    public function test_a_company_the_request_names_is_searched_on_its_board(): void
    {
        $k = UjeebuKnowledge::fromDir(UjeebuKnowledge::defaultBundleDir());
        $topic = SiteSearchEntities::topicWords(self::SOURCES);
        $request = 'Remote PHP jobs at Northwind Labs and GitLab';
        $this->assertSame([], SiteSearchEntities::unnamed($k->searchRecipeFor('lever.co'), ['company' => 'northwindlabs', 'team' => 'Engineering'], $request, $topic));
        $this->assertSame([], SiteSearchEntities::unnamed($k->searchRecipeFor('greenhouse.io'), ['company' => 'GitLab'], $request, $topic));
        $this->assertSame(['company' => 'php'], SiteSearchEntities::unnamed($k->searchRecipeFor('greenhouse.io'), ['company' => 'php'], $request, $topic), 'named, but as the subject');
    }

    public function test_names_are_runs_of_the_text_s_words_in_any_case(): void
    {
        $this->assertTrue(SiteSearchEntities::names('northwind-labs', 'Jobs at Northwind Labs, remote'));
        $this->assertTrue(SiteSearchEntities::names('NorthwindLabs', 'Jobs at Northwind Labs'));
        $this->assertFalse(SiteSearchEntities::names('northwind', 'Jobs at Northwinds'));
        $this->assertFalse(SiteSearchEntities::names('labsremote', 'Jobs at Northwind Labs, remote'), 'a punctuation mark ends a run');
        $this->assertFalse(SiteSearchEntities::names('', 'anything'));
        $this->assertSame(['remote PHP job', 'remote PHP jobs', 'PHP position'], SiteSearchEntities::topicWords(self::SOURCES));
    }
}
