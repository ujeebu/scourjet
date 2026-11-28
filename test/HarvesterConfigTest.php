<?php
namespace App\Test;

use App\Lib\Harvester\HarvesterConfig;
use PHPUnit\Framework\TestCase;

class HarvesterConfigTest extends TestCase
{
    public function testEntityGenericTokensReadFromTheYmlWithDefaults(): void
    {
        $this->assertSame(['share' => 0.05, 'min_rows' => 3], HarvesterConfig::fromArray([])->entityGenericTokens());
        $cfg = HarvesterConfig::fromArray(['entity' => ['generic_token_share' => 0.03, 'generic_token_min_rows' => 5]]);
        $this->assertSame(['share' => 0.03, 'min_rows' => 5], $cfg->entityGenericTokens());
        $file = HarvesterConfig::fromFile(__DIR__ . '/../app/Config/harvester.yml')->entityGenericTokens();
        $this->assertGreaterThan(0.0, $file['share']);
    }

    public function testProviderRequestsInFlightAreCappedPerKind(): void
    {
        $this->assertSame(['search' => 2, 'pages' => 4], HarvesterConfig::defaults()->http()['in_flight']);
        $this->assertSame(['search' => 2, 'pages' => 4], HarvesterConfig::fromFile(__DIR__ . '/../app/Config/harvester.yml')->http()['in_flight']);
        $this->assertSame(['search' => 1, 'pages' => 4], HarvesterConfig::fromArray(['http' => ['in_flight' => ['search' => 1]]])->http()['in_flight']);
    }

    public function testScrapeEscalationReturnsDefaultWhenUnset(): void
    {
        $cfg = HarvesterConfig::fromArray([]);
        $this->assertSame(
            [['auto_proxy' => 1]],
            $cfg->scrapeEscalation(),
            'unset scrape.escalation returns the auto_proxy default (no premium rung)',
        );
    }

    public function testScrapeEscalationReturnsExplicitEmptyList(): void
    {
        $cfg = HarvesterConfig::fromArray(['scrape' => ['escalation' => []]]);
        $this->assertSame([], $cfg->scrapeEscalation(), 'explicit [] disables escalation');
    }

    public function testScrapeEscalationReturnsConfiguredSteps(): void
    {
        $steps = [['auto_proxy' => 1]];
        $cfg = HarvesterConfig::fromArray(['scrape' => ['escalation' => $steps]]);
        $this->assertSame($steps, $cfg->scrapeEscalation());
    }

    public function testFeedbackReturnsDocumentedDefaultsWhenUnset(): void
    {
        $cfg = HarvesterConfig::fromArray([]);
        $this->assertSame(
            ['ai_row_feedback' => 'auto', 'ai_row_threshold' => 300, 'max_ai_rows' => 50],
            $cfg->feedback(),
            'feedback() returns documented defaults when feedback: block is absent',
        );
    }

    public function testFeedbackReadsOverridesFromYmlBlock(): void
    {
        $cfg = HarvesterConfig::fromArray([
            'feedback' => ['ai_row_feedback' => 'on', 'ai_row_threshold' => 100, 'max_ai_rows' => 20],
        ]);
        $this->assertSame(
            ['ai_row_feedback' => 'on', 'ai_row_threshold' => 100, 'max_ai_rows' => 20],
            $cfg->feedback(),
        );
    }

    public function testFeedbackReadsPartialOverride(): void
    {
        $cfg = HarvesterConfig::fromArray(['feedback' => ['max_ai_rows' => 10]]);
        $result = $cfg->feedback();
        $this->assertSame('auto', $result['ai_row_feedback'], 'unoverridden key keeps default');
        $this->assertSame(300, $result['ai_row_threshold'], 'unoverridden key keeps default');
        $this->assertSame(10, $result['max_ai_rows'], 'overridden key is respected');
    }

    public function test_http_settings_default_and_override(): void
    {
        $d = \App\Lib\Harvester\HarvesterConfig::defaults()->http();
        $this->assertSame(['timeout' => 45, 'serp_timeout' => 120, 'min_interval_ms' => 1000, 'rate_limit_cooldown' => 60, 'in_flight' => ['search' => 2, 'pages' => 4]], $d);
        $o = \App\Lib\Harvester\HarvesterConfig::fromArray(['http' => ['serp_timeout' => 200]])->http();
        $this->assertSame(200, $o['serp_timeout']);
        $this->assertSame(45, $o['timeout']);
    }

    public function test_gap_fill_share_and_server_cache_cap(): void
    {
        $d = HarvesterConfig::defaults();
        $this->assertSame([0.33, 2048], [$d->gapFillMaxShare(), $d->cacheMaxTotalMb()]);
        $f = HarvesterConfig::fromFile(dirname(__DIR__) . '/app/Config/harvester.yml');
        $this->assertSame([0.33, 2048], [$f->gapFillMaxShare(), $f->cacheMaxTotalMb()]);
    }
}
