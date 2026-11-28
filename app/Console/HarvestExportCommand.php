<?php
namespace App\Console;

use App\Lib\Harvester\CsvExporter;
use App\Lib\Harvester\JobConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'harvest:export', description: 'Export a job\'s rows to CSV')]
final class HarvestExportCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('config', null, InputOption::VALUE_REQUIRED, 'Job config YAML path')
            ->addOption('csv', null, InputOption::VALUE_REQUIRED, 'Output CSV path (overrides config)')
            ->addOption('partials', null, InputOption::VALUE_NONE, 'Include partial rows');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = (string) $input->getOption('config');
        if ($path === '' || !is_readable($path)) {
            $output->writeln('<error>--config required</error>');
            return 1;
        }
        $config = JobConfig::fromFile($path);
        $job = pathinfo($path, PATHINFO_FILENAME);
        $csv = (string) ($input->getOption('csv') ?: ($config->output()['csv'] ?? "storage/out/$job.csv"));
        $cols = $config->output()['csv_columns'] ?: array_map(static fn($f) => $f->name, $config->schema());
        $n = CsvExporter::exportJob($job, $csv, $cols, (bool) $input->getOption('partials'));
        $output->writeln("<info>Exported</info> $n rows -> $csv");
        return 0;
    }
}
