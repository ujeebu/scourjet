<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Discoverer;
use PHPUnit\Framework\TestCase;

/**
 * A read the site answered "not found" (404, 410) for is no refusal: Discoverer::notFound tells it
 * from Ujeebu's error, whatever read paths were tried, and nothing else is taken for it.
 */
final class NotFoundReadTest extends TestCase
{
    public function test_the_site_s_not_found_through_every_read_path_is_not_found(): void
    {
        // What the operator's search met on jobs.lever.co/php (recipe, then markdown).
        $this->assertTrue(Discoverer::notFound('recipe: lever/listing: Ujeebu /scrape returned HTTP 400: {"error_code":404,"errors":[],"message":"Invalid status code from URL: 404","url":"https://jobs.lever.co/php"}; '
            . 'Ujeebu /markdown returned HTTP 400: {"error_code":404,"errors":[],"message":"Invalid status code from URL: 404","url":"https://jobs.lever.co/php"}'));
        $this->assertTrue(Discoverer::notFound('Ujeebu /markdown returned HTTP 400: {"error_code":410,"message":"the site answered 410"}'));
    }

    public function test_a_refusal_a_server_error_a_time_out_or_the_api_s_own_404_is_not(): void
    {
        $this->assertFalse(Discoverer::notFound('recipe: x/listing: Ujeebu /scrape returned HTTP 400: {"error_code":404}; Ujeebu /markdown returned HTTP 400: {"error_code":403,"message":"the site answered 403"}'),
            'one path refused: the site may be blocking us');
        $this->assertFalse(Discoverer::notFound('Ujeebu /markdown returned HTTP 400: {"error_code":404}; Ujeebu /markdown timed out after 60 seconds'));
        $this->assertFalse(Discoverer::notFound('Ujeebu /markdown returned HTTP 502: bad gateway'));
        $this->assertFalse(Discoverer::notFound('Ujeebu /markdown returned HTTP 404: replay: this page was not saved by the run, and a replay sends no request'),
            "the API's own 404 is not the site's answer");
        $this->assertFalse(Discoverer::notFound('Ujeebu /markdown returned HTTP 400: {"error_code":429,"message":"rate limited"}'));
    }
}
