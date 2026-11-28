<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\HarvesterConfig;

/** Read-side questions about searches: the templates, and where the harvester config is read from. What a pass will take: Estimates. */
final class RunQueries
{
    public function __construct(
        private readonly TemplateStore $templates,
    ) {}

    /** harvester.yml (defaults when it can't be read). */
    public static function loadConfig(): HarvesterConfig
    {
        try {
            return HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml');
        } catch (\Throwable) {
            return HarvesterConfig::defaults();
        }
    }

    public function templates(): array { return $this->templates->all(); }
}
