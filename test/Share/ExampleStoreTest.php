<?php

namespace App\Test\Share;

use App\Lib\Share\ExampleStore;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The public examples' files (design sections 5 and 6): one file per slug, a slug checked before any path is built, and the
 * review-by date: past it, a live example leaves the gallery and the sitemap (it stays reachable, noindex).
 */
class ExampleStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_examples_');
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_examples_');
    }

    /** @return array<string, mixed> */
    private static function example(string $slug, string $status, string $reviewBy, string $updated = '2026-11-23T10:00:00Z'): array
    {
        return ['v' => 1, 'slug' => $slug, 'title' => 'T ' . $slug, 'intro' => '', 'review_by' => $reviewBy, 'status' => $status,
            'dataset' => 'ds1', 'workspace' => 'ws', 'created' => $updated, 'updated' => $updated, 'published' => null, 'sites_checked' => null, 'copy' => []];
    }

    public function test_slugs_are_checked_and_made_from_titles(): void
    {
        foreach (['tech-conferences-2027', 'a', 'x1-y2'] as $ok) { $this->assertTrue(ExampleStore::validSlug($ok), $ok); }
        foreach (['', 'Upper', 'two--dashes', '-lead', 'trail-', '../x', 'a/b', 'a.json', str_repeat('a', 65)] as $bad) {
            $this->assertFalse(ExampleStore::validSlug($bad), $bad);
        }
        $this->assertSame('climate-tech-startups-in-germany', ExampleStore::slugOf('Climate tech startups in Germany'));
        $this->assertSame('cafes-in-paris-2027', ExampleStore::slugOf('Cafés in Paris, 2027'));
        $this->assertSame('', ExampleStore::slugOf('مقاهي'), 'nothing to spell in ASCII: the admin types one');
        $this->assertLessThanOrEqual(64, strlen(ExampleStore::slugOf(str_repeat('word ', 40))));
        $this->assertSame('bakeries-in-the-old-town-of-the-city-with-their-name-street-and', ExampleStore::slugOf('Bakeries in the old town of the city with their name, street and opening hours'),
            'cut between two words');
    }

    public function test_examples_are_kept_one_file_each_and_the_listed_ones_are_live_and_not_past_review(): void
    {
        $store = ExampleStore::in($this->dir);
        $now = strtotime('2026-11-23T12:00:00Z');
        $store->put(self::example('live-one', ExampleStore::LIVE, '2027-02-21', '2026-11-22T10:00:00Z'));
        $store->put(self::example('live-two', ExampleStore::LIVE, '2026-11-23', '2026-11-23T09:00:00Z'));
        $store->put(self::example('draft-one', ExampleStore::DRAFT, '2027-02-21'));
        $store->put(self::example('stale-one', ExampleStore::LIVE, '2026-11-22'));
        $this->assertFileExists($this->dir . '/examples/live-one.json');
        $this->assertSame(['live-two', 'live-one'], array_column($store->listed($now), 'slug'), 'the review day itself still lists it');
        $this->assertTrue(ExampleStore::needsReview($store->get('stale-one'), $now));
        $this->assertFalse(ExampleStore::needsReview($store->get('live-two'), $now));
        $this->assertCount(4, $store->all());
        $this->assertNull($store->get('../examples/live-one'));
        $this->assertNull($store->get('missing'));
    }
}
