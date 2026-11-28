<?php
namespace App\Lib\Edition\SelfHosted;

use App\Lib\Edition\ApiSurface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;

/** Self-hosted: no API surface yet; its paths are not found like any other. */
final class NoApi implements ApiSurface
{
    public function handles(string $path): bool { return false; }
    public function handling(): bool { return false; }
    public function workspaceId(): ?string { return null; }

    public function problem(string $code, ?string $detail = null): ResponseInterface
    {
        $f = new Psr17Factory();
        return $f->createResponse(404)->withHeader('Content-Type', 'text/plain; charset=utf-8')->withBody($f->createStream('Not found'));
    }

    public function errorTitle(string $code): string { return ''; }
    public function requestEnd(): void {}
    public function isOpen(): bool { return false; }
    public function mcpOpen(): bool { return false; }
}
