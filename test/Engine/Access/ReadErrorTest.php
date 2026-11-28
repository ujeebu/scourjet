<?php

declare(strict_types=1);

namespace App\Test\Engine\Access;

use App\Lib\Engine\Access\ReadError;
use PHPUnit\Framework\TestCase;

/** The errors battery run 1 left on its cursors, read as plain facts: the reason, the tool, the access context. */
final class ReadErrorTest extends TestCase
{
    public function test_the_hosts_403_behind_the_providers_400_is_a_block_on_markdown(): void
    {
        $e = ReadError::of('Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 403","success":false}');
        $this->assertSame([ReadError::BLOCKED, 'markdown', 'default', 403], [$e->reason, $e->tool, $e->access, $e->status]);
        $this->assertTrue($e->hostFact());
    }

    public function test_a_block_on_the_higher_proxy_tier_too_says_the_access_it_tried(): void
    {
        $e = ReadError::of('www.host.test blocked the read, also on the higher proxy tier: Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 403","success":false}');
        $this->assertSame([ReadError::BLOCKED, 'advanced'], [$e->reason, $e->access]);
    }

    public function test_not_found_rate_limits_and_server_errors(): void
    {
        $this->assertSame(ReadError::NOT_FOUND, ReadError::of('not found: Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 404","success":false}')->reason);
        $r = ReadError::of('recipe: board: Ujeebu /scrape returned HTTP 429: {"message":"API rate limit exceeded"}; Ujeebu /markdown returned HTTP 500: {"error":"Failed to fetch the URL"}');
        $this->assertSame([ReadError::RATE_LIMITED, 'recipe'], [$r->reason, $r->tool]);
        $this->assertSame(ReadError::SERVER_ERROR, ReadError::of('Ujeebu /markdown returned HTTP 500: {"error":"Failed to fetch the URL","success":false}')->reason);
        $this->assertSame(ReadError::TIMEOUT, ReadError::of('the read timed out after 60 s')->reason);
    }

    public function test_a_recipes_403_a_bot_check_a_silent_fetch_failure_and_no_answer(): void
    {
        $r = ReadError::of('recipe: listings: Ujeebu /scrape returned HTTP 400: {"error_code":403,"errors":[],"message":"Invalid status code from URL"}');
        $this->assertSame([ReadError::BLOCKED, 'recipe', 403], [$r->reason, $r->tool, $r->status]);
        $this->assertSame(ReadError::BLOCKED, ReadError::of('recipe: board: Ujeebu /scrape returned HTTP 400: {"message":"Target returned a bot verification page"}')->reason);
        $this->assertSame(ReadError::UNFETCHABLE, ReadError::of('Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched","success":false}')->reason);
        $this->assertSame(ReadError::TIMEOUT, ReadError::of('Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site did not answer"}')->reason);
        $this->assertNull(ReadError::of('pages added nothing new'), 'a walk that ended on repeated pages read them');
        $this->assertFalse(ReadError::of("site search board.test: missing required search param 'company'")->hostFact());
    }

    public function test_a_javascript_app_that_did_not_show_its_content_is_its_own_kind_and_the_hosts(): void
    {
        $e = ReadError::of('app shell: the page is a JavaScript app that did not show its content in its /markdown read, also after waiting 5 s');
        $this->assertSame([ReadError::APP_SHELL, 'markdown', 'default', null], [$e->reason, $e->tool, $e->access, $e->status]);
        $this->assertTrue($e->hostFact(), 'a fact about how that host\'s page type renders');
        $this->assertSame('a JavaScript app that did not show its content', ReadError::label(ReadError::APP_SHELL));
        $this->assertSame('rate limited', ReadError::label(ReadError::RATE_LIMITED), 'the others in their words, as before');
    }

    public function test_our_own_failures_are_no_fact_about_the_host(): void
    {
        $x = ReadError::of("LLM extraction failed after a retry: AI provider error: tools.0.custom.input_schema.properties: Property keys should match pattern '^[a-zA-Z0-9_.-]{1,64}$'");
        $c = ReadError::of("The pass's credit cap: a /markdown request's worst cost (10 credits) does not fit the 5 credits it leaves");
        $this->assertSame([ReadError::EXTRACTION_FAILED, ReadError::CREDIT_CAP], [$x->reason, $c->reason]);
        $this->assertFalse($x->hostFact());
        $this->assertFalse($c->hostFact());
        $this->assertNull(ReadError::of(''));
        $this->assertNull(ReadError::of(null));
    }
}
