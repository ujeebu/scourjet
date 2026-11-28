<?php
namespace App\Lib\Harvester\Domain;

final class WorkspaceContext
{
    public function __construct(public readonly string $id, public readonly string $plan = 'community') {}
    public static function default(): self { return new self('default', 'community'); }
}
