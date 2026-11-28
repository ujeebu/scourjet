<?php
namespace App\Test\Http;

use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use PHPUnit\Framework\TestCase;

class HttpTransportPostTest extends TestCase
{
    public function test_array_transport_serves_and_records_post(): void
    {
        $http = (new ArrayHttpTransport())->on('/search', new HttpResponse(200, '{"ok":true}'));
        $resp = $http->post('https://google.serper.dev/search', ['X-API-KEY' => 'K'], '{"q":"x"}');
        $this->assertSame(200, $resp->status);
        $this->assertSame('https://google.serper.dev/search', $http->requested[0]);
        $this->assertSame('{"q":"x"}', $http->postedBodies[0]);
    }
}
