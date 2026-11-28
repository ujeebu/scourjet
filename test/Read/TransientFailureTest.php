<?php

declare(strict_types=1);

namespace App\Test\Read;

use App\Lib\Harvester\Read\TransientFailure;
use PHPUnit\Framework\TestCase;

/** A read that failed for a passing reason gets one retry (Read\TransientFailure); budget, limits, payment, a gone page and our own errors never. */
final class TransientFailureTest extends TestCase
{
    public function test_a_site_that_did_not_answer_a_bare_could_not_be_fetched_timeouts_and_resets_pass(): void
    {
        foreach ([
            'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site did not answer","success":false}',
            'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched","success":false}',
            'Ujeebu /markdown returned HTTP 400: The URL could not be fetched',
            'HTTP GET failed for https://api.test/markdown?url=x: Operation timed out after 120001 milliseconds with 0 bytes received',
            'HTTP GET failed for https://api.test/markdown?url=x: Recv failure: Connection reset by peer',
            'HTTP GET failed for https://api.test/markdown?url=x: Empty reply from server',
            'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 504","success":false}',
            'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 408","success":false}',
            'the read timed out after 60 s',
            // The addresses a message names never decide: a page about payments that timed out is a timeout.
            'HTTP GET failed for https://api.test/markdown?url=https%3A%2F%2Fpayment-not-found.example%2F: Operation timed out after 1001 milliseconds',
        ] as $msg) {
            $this->assertTrue(TransientFailure::is($msg), $msg);
        }
    }

    public function test_budget_limits_payment_a_gone_page_a_block_and_our_own_errors_never(): void
    {
        foreach ([
            "The pass's credit cap: a /markdown request's worst cost (10 credits) does not fit the 5 credits it leaves",
            'Ujeebu /markdown returned HTTP 429: {"message":"API rate limit exceeded"}',
            'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 429","success":false}',
            'Ujeebu /markdown returned HTTP 402: {"message":"Payment required: not enough credits"}',
            'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 404","success":false}',
            'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 410","success":false}',
            'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 403","success":false}',
            'Ujeebu /markdown returned HTTP 400: {"success": false, "error": "Invalid URL"}',
            'Ujeebu /markdown returned HTTP 401: {"message":"Invalid API key"}',
            'LLM extraction failed after a retry: AI provider error',
            'no spend guard allowance: no worst price for /markdown',
            'ArrayHttpTransport: no queued response for https://api.test/markdown',
            '',
        ] as $msg) {
            $this->assertFalse(TransientFailure::is($msg), $msg);
        }
    }

    public function test_what_it_was_in_plain_words(): void
    {
        $this->assertSame('the site did not answer', TransientFailure::said('{"error":"The URL could not be fetched: the site did not answer"}'));
        $this->assertSame('the page could not be fetched', TransientFailure::said('{"error":"The URL could not be fetched"}'));
        $this->assertSame('the read timed out', TransientFailure::said('Operation timed out after 120001 milliseconds'));
        $this->assertSame('the connection was reset', TransientFailure::said('Recv failure: Connection reset by peer'));
    }
}
