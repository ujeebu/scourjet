<?php
namespace App\Console;

use App\Lib\Harvester\Capability\CapabilityStore;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\CsvExporter;
use App\Lib\Harvester\Exploration\RetrospectiveAnalyst;
use App\Lib\Harvester\HarvesterFactory;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\LlmMeter;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Planner;
use App\Lib\Harvester\Provider\ProviderCatalog;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Ai\AI;

#[AsCommand(name: 'harvest:run', description: 'Run a harvest job (plan -> harvest -> CSV)')]
final class HarvestRunCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('config', null, InputOption::VALUE_REQUIRED, 'Job config YAML path')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Skip the plan confirmation (spends credits)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = (string) $input->getOption('config');
        if ($path === '' || !is_readable($path)) {
            $output->writeln('<error>--config must point to a readable job YAML</error>');
            return 1;
        }
        $config = JobConfig::fromFile($path);
        $job = pathinfo($path, PATHINFO_FILENAME);

        AI::configure(['default_provider' => 'anthropic',
            'providers' => ['anthropic' => ['api_key' => getenv('ANTHROPIC_API_KEY') ?: '', 'model' => \App\Lib\Harvester\Llm\Models::strong()]]]);
        $models = $config->models();
        $llm = new LlmMeter();
        $creditMeter = new CostMeter();
        $explStore = HarvesterFactory::explorationStore($job);
        $exploration = $explStore->load();
        $catalog = ProviderCatalog::fromFile(__DIR__ . '/../Config/providers.yml');
        $capStore = CapabilityStore::fromDir(__DIR__ . '/../Config/capabilities');
        $caps = $capStore->promptText($catalog->instances(), \App\Lib\Harvester\Knowledge\UjeebuKnowledge::installed(), $config->objective());
        try {
            $plan = (new Planner(new TaphraLlm($models['planner'], $llm, 'planner'), $models['planner']))->plan($config, [], $exploration, $caps);
        } catch (\Throwable $e) {
            $output->writeln('<comment>Planning failed (' . $e->getMessage() . '); falling back to config seed terms.</comment>');
            $plan = Plan::fromArray([]);
        }

        $output->writeln("<info>Plan</info> (mode={$plan->discoveryMode}, est. {$plan->estimatedCredits} credits):");
        foreach ($plan->steps as $s) {
            $output->writeln('  - ' . ($s['tool'] ?? '?') . ': ' . ($s['purpose'] ?? ''));
        }
        if ($config->planMode() === 'confirm' && !$input->getOption('yes')) {
            $output->writeln('<comment>Re-run with --yes to execute (spends credits).</comment>');
            return 0;
        }

        $orch = HarvesterFactory::orchestrator($config, $job, $creditMeter, $llm);
        $orch->onIteration(function (array $s) use ($output) {
            $output->writeln(sprintf(
                '  iter %d: +%d rows (total %d) | credits +%d = %d (remaining %d) | %s',
                $s['iteration'], $s['new_rows'], $s['total_rows'], $s['credits_iter'],
                $s['credits_cumulative'], $s['remaining'], json_encode($s['by_step'])
            ));
        });
        $summary = $orch->run($plan, $job);

        $output->writeln("<info>Done.</info> rows={$summary->totalRows} credits={$summary->totalCredits} stop={$summary->stopReason}");

        // retrospective -> exploration memory for the next run
        try {
            $newExpl = (new RetrospectiveAnalyst(new TaphraLlm($models['interpreter'], $llm, 'analyst'), $models['interpreter']))
                ->analyze($config->objective(), $summary->retrospective, $exploration);
            $explStore->save($newExpl);
            $output->writeln('<info>Next-run avenues:</info> ' . json_encode($newExpl->untappedAvenues, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            $output->writeln('<comment>Retrospective analysis skipped: ' . $e->getMessage() . '</comment>');
        }
        $output->writeln('<info>Usage</info> — Ujeebu credits by step: ' . json_encode($creditMeter->byStep()));
        foreach ($llm->byRole() as $role => $u) {
            $output->writeln(sprintf('  LLM %-10s %d call(s)  ~%d in / ~%d out tokens [%s]', $role, $u['calls'], $u['in'], $u['out'], $u['model']));
        }
        $out = $config->output()['csv'] ?? null;
        if ($out) {
            $cols = $config->output()['csv_columns'] ?: array_map(static fn($f) => $f->name, $config->schema());
            $n = CsvExporter::exportJob($job, $out, $cols, (bool) ($config->output()['export_partials'] ?? false));
            $output->writeln("<info>Exported</info> $n rows -> $out");
        }
        return 0;
    }
}
