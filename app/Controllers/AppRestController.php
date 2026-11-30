<?php

namespace App\Controllers;

use App\Lib\Harvester\Domain\WorkspaceContext;
use Taphra\RestController;

class AppRestController extends RestController
{
    /** The live stream, written for nginx and Cloudflare in front (Production\EventStream). */
    protected function sse(\Generator|\Closure $source): never
    {
        \App\Lib\Production\EventStream::send($source);
        exit(0);
    }

    /**
     * Read input from request superglobals.
     *
     * ActionDispatcherMiddleware already populates $_POST from the PSR-7 parsed
     * body before the controller runs, so php://input has been consumed and must
     * not be re-read here. Merging $_GET + $_POST is safe for both test and real
     * HTTP contexts.
     */
    protected function inputData(): array
    {
        return array_merge($_GET, $_POST);
    }

    /**
     * Resolve the WorkspaceContext for this request.
     *
     * An API request: its key's workspace (ApiGate). Hosted: the signed-in session's. Self-hosted: the one
     * default workspace; no request names another (no X-Workspace-Id header is trusted).
     *
     * Named resolveWorkspace() (not workspace()) to avoid collision with route
     * action methods that may legitimately be named workspace() (e.g. CostController).
     */
    protected function resolveWorkspace(): WorkspaceContext
    {
        // An API request: the workspace of its key (ApiGate), never a header or a session.
        if (($apiWorkspace = \App\Lib\Edition\Extensions::api()->workspaceId()) !== null) {
            return new WorkspaceContext($apiWorkspace, 'cloud');
        }
        // Hosted: the signed-in session's workspace, never a header (HostedGate drops it).
        if (\App\Lib\Account\Edition::isHosted()) {
            $ws = \App\Lib\Edition\Extensions::accounts()->workspaceId();
            if ($ws === null) { throw new \Taphra\Exceptions\NotFoundException('Not signed in'); }
            return new WorkspaceContext($ws, 'cloud');
        }
        // Self-hosted: the one default workspace; no request names another (review 13: no X-Workspace-Id is trusted).
        return WorkspaceContext::default();
    }

    /**
     * Emit a 404 Not Found RFC-7807 error.
     */
    protected function notFound(string $detail = 'Not found'): string
    {
        return $this->apiError(404, $detail);
    }

    /**
     * Emit a 422 Unprocessable Entity RFC-7807 error with optional field errors.
     */
    protected function unprocessable(string $detail = 'Validation failed', array $errors = []): string
    {
        $extra = $errors !== [] ? ['errors' => $errors] : [];
        return $this->apiError(422, $detail, $extra);
    }
}
