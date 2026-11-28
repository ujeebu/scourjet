<?php
namespace App\Test\Capability;
use App\Lib\Harvester\Capability\CapabilityUpdater;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use PHPUnit\Framework\TestCase;
class CapabilityUpdaterTest extends TestCase {
    public function test_fetches_openapi_and_writes_capability_json(): void {
        // a minimal OpenAPI doc describing GET /serp with a search_type enum param
        $openapi = json_encode(['paths' => ['/serp' => ['get' => ['parameters' => [
            ['name' => 'search_type', 'in' => 'query', 'schema' => ['enum' => ['text','news','shopping']]],
            ['name' => 'location', 'in' => 'query', 'schema' => ['type' => 'string']],
        ]]]]]);
        $http = (new ArrayHttpTransport())->on('spec.test', new HttpResponse(200, $openapi));
        $dir = sys_get_temp_dir() . '/caps_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $summary = (new CapabilityUpdater($http))->update(['ujeebu' => 'https://spec.test/openapi.json'], $dir);

        $this->assertSame('ok', $summary['ujeebu']['status']);
        $written = json_decode(file_get_contents("$dir/ujeebu.json"), true);
        $this->assertArrayHasKey('serp', $written);
        $this->assertContains('shopping', $written['serp']['params']['search_type']);
    }
    public function test_fetch_failure_is_reported_and_does_not_throw(): void {
        $http = new ArrayHttpTransport();   // nothing queued -> get() throws
        $dir = sys_get_temp_dir() . '/caps_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $summary = (new CapabilityUpdater($http))->update(['ujeebu' => 'https://spec.test/x'], $dir);
        $this->assertSame('error', $summary['ujeebu']['status']);
    }
}
