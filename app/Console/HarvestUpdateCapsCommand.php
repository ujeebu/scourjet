<?php
namespace App\Console;

use App\Lib\Harvester\Capability\CapabilityUpdater;
use App\Lib\Harvester\Http\CurlHttpTransport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fetches each provider's API spec and refreshes app/Config/capabilities/<type>.json.
 *
 * Source URLs are declared in app/Config/providers.yml (or its dev overlay, providers.dev.yml) under the
 * `capability_sources:` key, e.g.:
 *
 *   capability_sources:
 *     ujeebu: "https://ujeebu.com/swagger.json"
 *
 * Notes already present in a capability file are preserved across updates.
 */
#[AsCommand(name: 'harvest:update-caps', description: 'Fetch provider API specs and refresh capabilities/*.json')]
final class HarvestUpdateCapsCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $providersYml = __DIR__ . '/../../Config/providers.yml';
        $capsDir      = __DIR__ . '/../../Config/capabilities';

        if (!is_readable($providersYml)) {
            $output->writeln('<error>providers.yml not found or not readable</error>');
            return 1;
        }

        $config  = \App\Lib\Harvester\Provider\ProviderCatalog::configOf($providersYml);
        $sources = $config['capability_sources'] ?? [];

        if (empty($sources)) {
            $output->writeln('<comment>No capability_sources defined in providers.yml — nothing to do.</comment>');
            return 0;
        }

        $output->writeln('<info>Fetching provider capability specs...</info>');

        $updater = new CapabilityUpdater(new CurlHttpTransport());
        $summary = $updater->update($sources, $capsDir);

        foreach ($summary as $type => $result) {
            if ($result['status'] === 'ok') {
                $endpoints = implode(', ', $result['endpoints'] ?? []);
                $output->writeln("  <info>ok</info>  {$type}: endpoints=[{$endpoints}]");
            } else {
                $output->writeln("  <error>err</error> {$type}: " . ($result['error'] ?? 'unknown error'));
            }
        }

        return 0;
    }
}
