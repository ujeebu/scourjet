<?php
namespace App\Test\Entity;

use App\Lib\Harvester\Entity\EntityType;
use PHPUnit\Framework\TestCase;

/** What one row is, told apart from what a source's items are, by their words alone. */
final class EntityTypeTest extends TestCase
{
    public function test_items_are_the_entity_when_they_share_a_word_of_it_in_any_number(): void
    {
        $this->assertTrue(EntityType::same('jobs', 'job posting'));
        $this->assertTrue(EntityType::same('companies', 'company'));
        $this->assertTrue(EntityType::same('listings', 'Listing of a home'));
        $this->assertFalse(EntityType::same('videos', 'YouTube channel'));
        $this->assertFalse(EntityType::same('reviews', 'restaurant'));
    }

    public function test_an_unknown_side_never_tells_them_apart(): void
    {
        $this->assertTrue(EntityType::same('', 'channel'));
        $this->assertTrue(EntityType::same('videos', ''));
        $this->assertTrue(EntityType::same('results', 'channel'), 'a generic list name says nothing of its items');
    }

    public function test_the_words_the_sources_use_for_the_entity_count_as_its_own(): void
    {
        // Data from the planner: the list noun and the synonyms sources use.
        $this->assertFalse(EntityType::same('jobs', 'position'));
        $this->assertTrue(EntityType::same('jobs', 'position', ['positions', 'jobs', 'openings']));
        $this->assertFalse(EntityType::same('videos', 'channel', ['channels', 'creators']));
    }

    public function test_an_entity_named_in_another_language_meets_a_list_name_through_its_terms_in_each_language(): void
    {
        // The drafter's entity terms per language (sources.terms) reach the entity terms of a search not in English.
        $this->assertFalse(EntityType::same('channels', 'chaîne YouTube'), 'French words alone never meet an English list name');
        $this->assertTrue(EntityType::same('channels', 'chaîne YouTube', ['chaînes YouTube', 'channel', 'channels']));
        $this->assertFalse(EntityType::same('videos', 'chaîne YouTube', ['chaînes YouTube', 'channel', 'channels']));
        $this->assertTrue(EntityType::same('チャンネル', 'チャンネル', []), 'a list name and an entity in Japanese');
        $this->assertTrue(EntityType::same('求人', '求人情報', ['求人']), 'a two-character word is a word in a script written with no spaces');
        $this->assertFalse(EntityType::same('動画', '求人', ['求人']), 'videos are not job posts, though both are written in two characters');
        $this->assertTrue(EntityType::same('jobs', 'وظيفة', ['وظائف', 'job', 'jobs']));
    }
}

