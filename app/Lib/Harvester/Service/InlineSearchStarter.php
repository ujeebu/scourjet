<?php
namespace App\Lib\Harvester\Service;

/**
 * Plans and begins the search in this process (tests, inline mode, and the no-LLM web case
 * where planning fails fast). The failure is recorded on the search state by planAndBegin,
 * so it is not rethrown to the caller that created the dataset.
 */
final class InlineSearchStarter implements SearchStarter
{
    /** @param \Closure():RunService $service the service that plans (a resolver: it is built with this starter) */
    public function __construct(private readonly \Closure $service) {}

    public function dispatch(string $datasetId): void
    {
        try {
            ($this->service)()->planAndBegin($datasetId);
        } catch (\Throwable) {
            // Already recorded as search.status = stopped (planning_failed / start_failed).
        }
    }
}
