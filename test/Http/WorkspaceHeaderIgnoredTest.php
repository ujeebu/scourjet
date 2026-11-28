<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\WorkspaceContext;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Harvester\Service\RunServiceProvider;

/**
 * Self-hosted, no request names its workspace (review 13, as the plan said once /v1 went): an
 * X-Workspace-Id header is ignored, and every page and JSON route reads the one default workspace.
 * (Hosted: the session decides and HostedGate drops the header, HostedIsolationTest; an API key's own
 * workspace: the API tests.)
 */
class WorkspaceHeaderIgnoredTest extends ScourjetHttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
    }

    private function searchIn(string $ws, string $objective): string
    {
        return RunServiceProvider::resolve()->createCustomDataset(new WorkspaceContext($ws), $objective,
            [['name' => 'name', 'type' => 'string', 'required' => true]])->id;
    }

    /** @return list<string> the ids the palette lists, the header sent when $ws is given */
    private function palette(?string $ws = null): array
    {
        if ($ws !== null) { $_SERVER['HTTP_X_WORKSPACE_ID'] = $ws; }
        try {
            return array_column($this->get('/searches/palette.json')->assertOk()->json(), 'id');
        } finally {
            unset($_SERVER['HTTP_X_WORKSPACE_ID']);
        }
    }

    public function test_a_workspace_header_is_ignored(): void
    {
        $default = $this->searchIn('default', 'A search of the one workspace');
        $other = $this->searchIn('tenantA', 'A search no request can name');
        $this->assertSame([$default], $this->palette('tenantA'), 'the header names nothing: the default workspace is read');
        $this->assertNotContains($other, $this->palette());
    }

    public function test_cross_origin_requests_may_not_send_the_header(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Static/indexcommon.php');
        $this->assertStringNotContainsString('X-Workspace-Id', $src);
    }
}
