<?php

declare(strict_types=1);

namespace App\Test\Engine\Integrity;

use App\Lib\Clock;
use App\Lib\Engine\Integrity\ProviderPolicy;
use App\Lib\Engine\Thresholds;
use PHPUnit\Framework\TestCase;

final class ProviderPolicyTest extends TestCase
{
    /**
     * @covers-rule R7
     */
    public function test_a_sites_own_404_is_final(): void
    {
        $this->assertSame('final', ProviderPolicy::afterError(404, ''));
        $this->assertSame('final', ProviderPolicy::afterError(400, 'bad request'));
    }

    /**
     * @covers-rule R7
     */
    public function test_a_5xx_is_retried(): void
    {
        $this->assertSame('retry', ProviderPolicy::afterError(503, ''));
    }

    /**
     * @covers-rule R7
     */
    public function test_blocking_statuses_step_up(): void
    {
        foreach ([401, 403, 407, 451] as $s) {
            $this->assertSame('step_up', ProviderPolicy::afterError($s, ''));
        }
    }

    /**
     * @covers-rule R7
     */
    public function test_a_bot_verification_400_is_stepped_up_once(): void
    {
        $this->assertSame('step_up', ProviderPolicy::afterError(400, 'This is a bot verification page'));
        $this->assertSame('step_up', ProviderPolicy::afterError(400, '{"error_code": 403}'));
        $p = new ProviderPolicy();
        $url = 'https://x.example/a';
        $this->assertTrue($p->takeStepUp($url));
        $this->assertFalse($p->takeStepUp('https://www.x.example/a/'), 'the same URL, once per search');
        $this->assertTrue((new ProviderPolicy())->takeStepUp($url), 'another search');
    }

    /**
     * @covers-rule R7
     */
    public function test_the_body_markers_match_whatever_their_case_and_a_quoted_code(): void
    {
        $this->assertSame('step_up', ProviderPolicy::afterError(400, 'BOT Verification Page served'));
        $this->assertSame('step_up', ProviderPolicy::afterError(400, '{"error_code":"403","message":"x"}'));
        $this->assertSame('step_up', ProviderPolicy::afterError(400, '{"ERROR_CODE" : 403}'));
        $this->assertSame('final', ProviderPolicy::afterError(400, '{"error_code": 4031}'));
    }

    /**
     * @covers-rule R7
     */
    public function test_a_throttle_a_timeout_or_no_answer_is_tried_again_later_not_final(): void
    {
        $this->assertSame('later', ProviderPolicy::afterError(429, ''));
        $this->assertSame('later', ProviderPolicy::afterError(408, ''));
        $this->assertSame('later', ProviderPolicy::afterError(0, ''));
        $this->assertSame('later', ProviderPolicy::afterError(429, 'This is a bot verification page'), 'a throttle is a throttle');
        $p = new ProviderPolicy();
        $p->remember('https://x.example/a');
        $this->assertTrue($p->takeLater('https://x.example/a'), 'a later retry runs after remember()');
        $this->assertFalse($p->takeLater('https://www.x.example/a/'), 'once per URL per search');
        $this->assertTrue($p->takeStepUp('https://x.example/a'), 'a step-up after remember() is its own once');
    }

    /**
     * @covers-rule R7
     */
    public function test_a_status_below_400_means_nothing_here(): void
    {
        foreach ([200, 204, 301, 304, 399] as $s) {
            $this->assertSame('none', ProviderPolicy::afterError($s, 'This is a bot verification page {"error_code": 403}'), (string) $s);
        }
        $this->expectException(\InvalidArgumentException::class);
        ProviderPolicy::afterError(600, '');
    }

    /**
     * @covers-rule R7
     */
    public function test_retry_after_is_honoured_in_seconds_or_as_a_date_and_capped(): void
    {
        $cap = (int) Thresholds::get('provider.retry_after_cap_seconds');
        $default = (int) Thresholds::get('provider.retry_after_default_seconds');
        $this->assertGreaterThan(0, $cap);
        $this->assertSame(30, ProviderPolicy::laterDelay('30'));
        $this->assertSame(5, ProviderPolicy::laterDelay(' 5 '));
        $this->assertSame(0, ProviderPolicy::laterDelay('0'));
        $this->assertSame($cap, ProviderPolicy::laterDelay((string) $cap));
        $this->assertNull(ProviderPolicy::laterDelay((string) ($cap + 1)), 'a wait past the cap is not retried: retrying sooner than asked would disrespect the site');
        $this->assertSame($default, ProviderPolicy::laterDelay(null));
        $this->assertSame($default, ProviderPolicy::laterDelay('soon'));
        $date = gmdate('D, d M Y H:i:s', Clock::now() + 20) . ' GMT';
        $this->assertEqualsWithDelta(20, ProviderPolicy::laterDelay($date), 1);
        $this->assertSame(0, ProviderPolicy::laterDelay(gmdate('D, d M Y H:i:s', Clock::now() - 100) . ' GMT'));
        $this->assertNull(ProviderPolicy::laterDelay(gmdate('D, d M Y H:i:s', Clock::now() + $cap + 50) . ' GMT'));
    }

    /**
     * @covers-rule R7
     */
    public function test_a_site_query_gets_the_web_tab(): void
    {
        $o = ProviderPolicy::serpParams('site:x.example a', ['search_type' => 'search']);
        $this->assertStringContainsString('udm=14', $o['extra_params']);
        $this->assertArrayNotHasKey('extra_params', ProviderPolicy::serpParams('plain words', ['search_type' => 'search']));
    }

    /**
     * @covers-rule R7
     */
    public function test_a_url_is_fetched_once_per_search(): void
    {
        $p = new ProviderPolicy();
        $this->assertFalse($p->seen('https://x.example/a'));
        $p->remember('https://x.example/a');
        $this->assertTrue($p->seen('https://www.x.example/a/'));
        $this->assertFalse((new ProviderPolicy())->seen('https://x.example/a'));
    }
}
