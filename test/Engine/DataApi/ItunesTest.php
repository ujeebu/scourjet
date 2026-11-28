<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, DataApis, DataApiTool, Filters, RecordMapper};
use App\Lib\Harvester\Frontier\Cursor;
use App\Test\Engine\Run\LoopRig;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * Apple's iTunes Search described as data, for podcasts and App Store apps (app/Config/data_apis/itunes_podcasts.json,
 * itunes_apps.json), on their tapes (free anonymous calls of 2026-11-26, 3.5 seconds apart): each request is built from the
 * planner's filters exactly as recorded (one store's country, the United States when none is said); a podcast maps to its feed,
 * host, episode count and latest episode, an app to its developer, price with its currency, rating and website, never artwork
 * nor a preview; one call holds the answer (the API has no paging); offered for podcasts and Apple's apps, not for another
 * store's apps. No network.
 */
final class ItunesTest extends TestCase
{
    use CommittedSwitches;

    protected function setUp(): void
    {
        $this->clearSwitches();
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    private static function api(string $id): ApiDescription
    {
        return DataApis::installed()->get($id) ?? throw new \LogicException($id);
    }

    /** @param array<string, mixed> $given */
    private static function filters(string $id, array $given): array
    {
        [$f, $notes] = Filters::check(self::api($id), $given);
        self::assertSame([], $notes);
        return $f;
    }

    public function test_each_request_is_built_from_the_planner_s_filters_exactly_as_recorded(): void
    {
        $p = self::api('itunes_podcasts');
        $this->assertSame(['none', 200, 3500, 'podcasts.apple.com', 0], [$p->pagingStyle(), $p->pageSize(), $p->minIntervalMs(), $p->pageHost(), $p->creditsPerCall()]);
        $us = $p->request(self::filters('itunes_podcasts', ['text' => 'technology']), 1);
        $this->assertSame(TapeTransport::url('technology-us', 'itunes_podcasts'), $us['url']);
        $this->assertSame(['term' => 'technology', 'media' => 'podcast', 'entity' => 'podcast', 'limit' => '200'], $us['params'], 'no country said: Apple\'s United States store');
        $this->assertSame('ScourJet/1.0 (+https://scourjet.com; support@ujeebu.com)', $us['headers']['User-Agent']);
        $this->assertSame(TapeTransport::url('economie-fr', 'itunes_podcasts'), $p->request(self::filters('itunes_podcasts', ['text' => 'économie', 'country' => 'France', 'explicit' => 'clean']), 1)['url']);
        [$f, $notes] = Filters::check($p, ['text' => 'jazz', 'country' => ['France', 'Belgium']]);
        $this->assertSame(['BE'], $f['country']);
        $this->assertSame(['Apple Podcasts: country: kept BE of 2 countries (at most 1)'], $notes, 'one store a call');

        $a = self::api('itunes_apps');
        $this->assertSame(['none', 'apps.apple.com'], [$a->pagingStyle(), $a->pageHost()]);
        $r = $a->request(self::filters('itunes_apps', ['text' => 'budget']), 1);
        $this->assertSame(TapeTransport::url('budget-us', 'itunes_apps'), $r['url']);
        $this->assertArrayNotHasKey('entity', $r['params'], 'none said: iPhone apps, Apple\'s default');
        $this->assertSame(TapeTransport::url('haushaltsbuch-de', 'itunes_apps'), $a->request(self::filters('itunes_apps', ['text' => 'Haushaltsbuch', 'country' => 'Deutschland', 'device' => 'iphone']), 1)['url']);
        $this->assertSame('iPadSoftware', $a->request(self::filters('itunes_apps', ['text' => 'drawing', 'device' => 'ipad']), 1)['params']['entity']);
        $this->assertFalse(Filters::enough($a, self::filters('itunes_apps', ['country' => 'US'])), 'a store alone is no search');
        $answer = TapeTransport::answer('technology-us', 'itunes_podcasts');
        $this->assertSame([100, 40], [$p->total($answer), count($p->records($answer))]);
    }

    public function test_a_podcast_and_an_app_fill_the_columns_from_their_records_alone(): void
    {
        $schema = [['name' => 'Podcast', 'type' => 'string', 'role' => 'identity'], ['name' => 'Host', 'type' => 'string'], ['name' => 'Episodes', 'type' => 'number'],
            ['name' => 'RSS feed', 'type' => 'url'], ['name' => 'Apple Podcasts link', 'type' => 'url'], ['name' => 'Genre', 'type' => 'string'], ['name' => 'Latest episode', 'type' => 'date'], ['name' => 'Country', 'type' => 'string']];
        $p = self::api('itunes_podcasts');
        $m = new RecordMapper($p, $schema);
        $this->assertSame(['Podcast' => 'name', 'Host' => 'host', 'Episodes' => 'episodes', 'RSS feed' => 'feed', 'Apple Podcasts link' => 'link', 'Genre' => 'genre',
            'Latest episode' => 'latest_episode', 'Country' => 'country'], $m->columns());
        $c = $m->candidate($p->records(TapeTransport::answer('technology-us', 'itunes_podcasts'))[0], 'q', 1);
        $this->assertSame(['Podcast' => 'TED Tech', 'Host' => 'TED Tech', 'Episodes' => '317', 'RSS feed' => 'https://feeds.acast.com/public/shows/67585c62102e6d4448d44969',
            'Apple Podcasts link' => 'https://podcasts.apple.com/us/podcast/ted-tech/id470624027?uo=4', 'Genre' => 'Technology', 'Latest episode' => '2026-11-23', 'Country' => 'United States'], $c['data']);
        $this->assertSame(['itunes:470624027', 'https://podcasts.apple.com/podcast/id470624027', ['US'], 'USA'], [$c['provenance']['record']['keys'][0], $c['provenance']['url'],
            $c['provenance']['page_countries'], $c['provenance']['raw']['Country']]);
        $fr = (new RecordMapper($p, $schema, 'fr'))->candidate($p->records(TapeTransport::answer('economie-fr', 'itunes_podcasts'))[0], 'q', 1);
        $this->assertSame(['Choses à Savoir ÉCONOMIE', '1285', 'France'], [$fr['data']['Podcast'], $fr['data']['Episodes'], $fr['data']['Country']]);

        $a = self::api('itunes_apps');
        $am = new RecordMapper($a, [['name' => 'App', 'type' => 'string', 'role' => 'identity'], ['name' => 'Developer', 'type' => 'string'], ['name' => 'Price', 'type' => 'price'],
            ['name' => 'Rating', 'type' => 'number'], ['name' => 'Reviews', 'type' => 'number'], ['name' => 'App Store link', 'type' => 'url'], ['name' => 'Website', 'type' => 'url'], ['name' => 'Last updated', 'type' => 'date']]);
        $this->assertSame(['App' => 'name', 'Developer' => 'developer', 'Price' => 'price', 'Rating' => 'rating', 'Reviews' => 'ratings', 'App Store link' => 'link', 'Website' => 'website',
            'Last updated' => 'updated'], $am->columns());
        $app = $am->candidate($a->records(TapeTransport::answer('budget-us', 'itunes_apps'))[0], 'q', 1);
        $this->assertSame(['App' => 'Budget app - spending tracker', 'Developer' => 'Inner Grow Limited', 'Price' => '0 USD', 'Rating' => '4.72047', 'Reviews' => '16431',
            'App Store link' => 'https://apps.apple.com/us/app/budget-app-spending-tracker/id1525179720?uo=4', 'Website' => 'https://intuitive.studio/budget/', 'Last updated' => '2026-11-18'], $app['data']);
        $this->assertSame(['itunes-app:1525179720'], $app['provenance']['record']['keys']);
        $de = $am->candidate($a->records(TapeTransport::answer('haushaltsbuch-de', 'itunes_apps'))[1], 'q', 1);
        $this->assertSame(['Haushaltsbuch MoneyStats', '0 EUR'], [$de['data']['App'], $de['data']['Price']], 'the store\'s own currency');
        foreach (['itunes_podcasts', 'itunes_apps'] as $id) {
            $fields = json_encode(self::api($id)->fields());
            $this->assertStringNotContainsString('artwork', (string) $fields, "$id maps no artwork");
            $this->assertStringNotContainsString('preview', (string) $fields, "$id maps no preview");
        }
    }

    public function test_one_call_holds_the_answer_no_page_is_asked_after_it(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $schema = [['name' => 'Podcast', 'type' => 'string', 'role' => 'identity'], ['name' => 'Episodes', 'type' => 'number']];
        $body = ['data_apis' => [['api' => 'itunes_podcasts', 'filters' => ['text' => 'technology'], 'label' => 'x', 'why' => 'w']]];
        $http = new TapeTransport('itunes_podcasts');
        $tool = DataApiTool::forPass($body, $http, $schema, ['serp_lang' => 'en'], null, null, static function (float $s): void {});
        $this->assertNotNull($tool);
        $rig = LoopRig::make([], [], [], null, ['objective' => 'x', 'schema' => $schema, 'dedup_key' => []]);
        $c = $tool->roots()[0];
        $kept = 0;
        $tool->step($c, 3, static function (array $candidates) use (&$kept): int { $kept += count($candidates); return count($candidates); }, $rig->events);
        $this->assertSame([Cursor::EXHAUSTED, 1, 40, 100], [$c->state, count($http->requests), $kept, $tool->trace()['itunes_podcasts']['total']]);
    }

    public function test_they_are_offered_for_podcasts_and_apple_s_apps_not_for_another_store_s_apps(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $ids = static fn(string $request): array => array_map(static fn(ApiDescription $a): string => $a->id(), DataApis::installed()->relevant(CasePass::dataset($request, [], []), 3));
        $this->assertContains('itunes_podcasts', $ids('Technology podcasts with podcast name, host names, episode count and website'));
        $this->assertContains('itunes_podcasts', $ids('Podcasts français sur l\'économie avec leur flux RSS'));
        $this->assertContains('itunes_podcasts', $ids('Podcasts sobre finanzas personales en español'));
        $this->assertContains('itunes_apps', $ids('Budgeting apps on the App Store with price and rating'));
        $this->assertContains('itunes_apps', $ids('Applications mobiles de méditation avec leur note'));
        $this->assertNotContains('itunes_apps', $ids('Email marketing apps in the Shopify App Store with app name, developer, rating, review count and pricing'));
        $this->assertNotContains('itunes_apps', $ids('Alternatives to Airtable with their starting price per user per month'));
        // The battery's espresso-youtube-channels request (test/regression/battery.json is private: written out here, as the public tree runs this test).
        $espresso = 'YouTube channels about home espresso and coffee brewing with more than 100,000 subscribers, with channel link, subscriber count and country';
        $this->assertSame([], array_values(array_intersect($ids($espresso), ['itunes_podcasts', 'itunes_apps'])), 'YouTube channels are no podcasts');
    }
}
