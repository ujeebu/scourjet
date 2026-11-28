<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\Template;

interface TemplateStore
{
    public function all(): array; /* Template[] */
    public function get(string $key): ?Template;
}
