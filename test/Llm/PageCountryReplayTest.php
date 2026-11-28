<?php
namespace App\Test\Llm;

use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Llm\{LlmRecorder, LlmReplay, SearchCall};
use App\Lib\Harvester\Service\EngineRunExecutor;
use PHPUnit\Framework\TestCase;

/**
 * Replays stay exact with page countries (Read\PageCountry): a pass sends them live, and says so in its recorded start
 * state; a replay sends them only when the recording's passes did, so a run recorded before replays with none, as it ran.
 * A read the run recorded without a country still answers the same read asked with one.
 */
final class PageCountryReplayTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_pagecountry_replay_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/*') ?: [] as $f) { @unlink($f); }
        foreach (glob($this->dir . '/*') ?: [] as $d) { @rmdir($d); }
        @rmdir($this->dir);
    }

    /** A run's recording: its start state, and a /markdown read the site refused (kept: its saved pages will not hold it). */
    private function recording(string $run, array $state, array $params): LlmReplay
    {
        $rec = LlmRecorder::open($this->dir, 'ds1', $run, 10_000_000, 90, 100_000_000);
        $rec->state($state);
        $rec->page(new SearchCall('ujeebu-prod', 'GET', '/markdown', $params), static fn(): HttpResponse => new HttpResponse(403, 'the site answered 403', ['Ujb-credits' => '5']));
        return LlmReplay::fromFiles([LlmRecorder::file($this->dir, 'ds1', $run)]);
    }

    public function test_a_live_pass_sends_page_countries_and_a_replay_as_its_recording_did(): void
    {
        $this->assertTrue(EngineRunExecutor::pageCountryOn(null, true), 'live');
        $this->assertFalse(EngineRunExecutor::pageCountryOn(null, false), 'no network: an offline replay of saved pages, the suite');
        $this->assertFalse(EngineRunExecutor::pageCountryOn(null), 'the suite runs with the network guard on');

        $before = $this->recording('r1', ['clock' => 1_800_000_000], ['url' => 'https://shop.example.co.uk/', 'js' => 1]);
        $this->assertFalse(EngineRunExecutor::pageCountryOn($before, true), 'recorded before page countries: none, as the run');
        $after = $this->recording('r2', ['clock' => 1_800_000_000, 'page_country' => true], ['url' => 'https://shop.example.co.uk/', 'js' => 1, 'proxy_country' => 'GB']);
        $this->assertTrue(EngineRunExecutor::pageCountryOn($after, false), 'its recording says so, network or not');
    }

    public function test_a_read_recorded_without_a_country_answers_it_asked_with_one(): void
    {
        $replay = $this->recording('r1', ['clock' => 1_800_000_000], ['url' => 'https://shop.example.co.uk/', 'js' => 1]);
        $live = static function (): HttpResponse { throw new \RuntimeException('the replay must not go live'); };

        $r = $replay->page(new SearchCall('ujeebu-prod', 'GET', '/markdown', ['url' => 'https://shop.example.co.uk/', 'js' => 1, 'proxy_country' => 'GB']), $live);
        $this->assertSame(403, $r->status);
        $this->assertSame('5', $r->header('Ujb-credits'), 'its credits as the run paid them');

        // The exact request first: a recording made with the country answers it as recorded.
        $exact = $this->recording('r2', ['page_country' => true], ['url' => 'https://shop.example.co.uk/', 'js' => 1, 'proxy_country' => 'GB']);
        $this->assertSame(403, $exact->page(new SearchCall('ujeebu-prod', 'GET', '/markdown', ['url' => 'https://shop.example.co.uk/', 'js' => 1, 'proxy_country' => 'GB']), $live)->status);

        // Another page, or the same with other options, is not that read.
        $served = false;
        $other = function () use (&$served): HttpResponse { $served = true; return new HttpResponse(200, '{"markdown":"saved page"}'); };
        $replay->page(new SearchCall('ujeebu-prod', 'GET', '/markdown', ['url' => 'https://shop.example.co.uk/', 'proxy_country' => 'GB']), $other);
        $this->assertTrue($served, 'without js it is another read: the saved pages answer it');
    }

    public function test_a_reveal_body_recorded_without_a_country_answers_it_asked_with_one(): void
    {
        $rec = LlmRecorder::open($this->dir, 'ds1', 'r3', 10_000_000, 90, 100_000_000);
        $rec->state([]);
        $rec->page(new SearchCall('ujeebu-prod', 'POST', '/scrape', [], (string) json_encode(['url' => 'https://dir.example.com/a', 'js' => 1, 'custom_js' => 'x'])),
            static fn(): HttpResponse => new HttpResponse(502, 'upstream'));
        $replay = LlmReplay::fromFiles([LlmRecorder::file($this->dir, 'ds1', 'r3')]);
        $r = $replay->page(new SearchCall('ujeebu-prod', 'POST', '/scrape', [], (string) json_encode(['url' => 'https://dir.example.com/a', 'js' => 1, 'custom_js' => 'x', 'proxy_country' => 'MA'])),
            static function (): HttpResponse { throw new \RuntimeException('the replay must not go live'); });
        $this->assertSame(502, $r->status);
    }
}
