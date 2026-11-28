<?php
namespace App\Console;

use App\Lib\Clock;
use App\Lib\Harvester\Campaign;
use App\Lib\Harvester\Capability\CapabilityStore;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\CsvExporter;
use App\Lib\Harvester\Exploration\ExplorationProfile;
use App\Lib\Harvester\Exploration\RetrospectiveAnalyst;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\HarvesterFactory;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\LlmMeter;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Planner;
use App\Lib\Harvester\Pricing;
use App\Lib\Harvester\Provider\ProviderCatalog;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Ai\AI;

/**
 * Autonomous campaign: keeps re-planning + re-running (cumulative via the DB RowStore),
 * feeding each cycle's retrospective into the ExplorationProfile, until exhausted or a
 * hard guard (cycles / cumulative credits) is hit. Zero human intervention.
 */
#[AsCommand(name: 'harvest:campaign', description: 'Run a job autonomously: re-plan + re-run on plateau until exhausted or budget')]
final class HarvestCampaignCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('config', null, InputOption::VALUE_REQUIRED, 'Job config YAML path')
            ->addOption('max-cycles', null, InputOption::VALUE_REQUIRED, 'Max harvest cycles', '30')
            ->addOption('max-credits', null, InputOption::VALUE_REQUIRED, 'Cumulative Ujeebu credit ceiling', '60000')
            ->addOption('dry-streak', null, InputOption::VALUE_REQUIRED, 'Stop after this many cycles adding 0 new rows', '3')
            ->addOption('max-seconds', null, InputOption::VALUE_REQUIRED, 'Wall-clock ceiling in seconds (0 = none)', '14400')
            ->addOption('max-llm-usd', null, InputOption::VALUE_REQUIRED, 'Cumulative LLM $ ceiling (0 = none)', '2.0')
            ->addOption('max-ujeebu-usd', null, InputOption::VALUE_REQUIRED, 'Cumulative data-provider $ ceiling (all SERP/scrape/extract vendors)', '10.0');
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
        $models = $config->models();
        AI::configure(['default_provider' => 'anthropic',
            'providers' => ['anthropic' => ['api_key' => getenv('ANTHROPIC_API_KEY') ?: '', 'model' => \App\Lib\Harvester\Llm\Models::strong()]]]);

        $explStore = HarvesterFactory::explorationStore($job);
        $global = HarvesterConfig::fromFile(__DIR__ . '/../../Config/harvester.yml');
        $pricing = Pricing::fromArray($global->pricing());
        $catalog = ProviderCatalog::fromFile(__DIR__ . '/../Config/providers.yml');
        $capStore = CapabilityStore::fromDir(__DIR__ . '/../Config/capabilities');
        $caps = $capStore->promptText($catalog->instances(), \App\Lib\Harvester\Knowledge\UjeebuKnowledge::installed(), $config->objective());

        $maxSeconds = (int) $input->getOption('max-seconds');
        $deadline = $maxSeconds > 0 ? Clock::now() + $maxSeconds : null;

        $runCycle = function (int $cycle, ExplorationProfile $exploration) use ($config, $job, $models, $explStore, $output, $pricing, $deadline, $caps): array {
            $output->writeln("<info>— cycle {$cycle} —</info>");
            $llm = new LlmMeter();
            $creditMeter = new CostMeter();
            try {
                $plan = (new Planner(new TaphraLlm($models['planner'], $llm, 'planner'), $models['planner']))->plan($config, [], $exploration, $caps);
            } catch (\Throwable $e) {
                $plan = Plan::fromArray([]);
            }
            $orch = HarvesterFactory::orchestrator($config, $job, $creditMeter, $llm);
            $summary = $orch->run($plan, $job, $deadline);

            $next = $exploration;
            try {
                $next = (new RetrospectiveAnalyst(new TaphraLlm($models['interpreter'], $llm, 'analyst'), $models['interpreter']))
                    ->analyze($config->objective(), $summary->retrospective, $exploration);
                $explStore->save($next);
            } catch (\Throwable $e) {
                // keep prior exploration
            }
            $output->writeln("  cycle {$cycle}: +{$summary->totalRows} new, {$summary->totalCredits} credits, stop={$summary->stopReason}");
            return [
                'rows' => $summary->totalRows,
                'credits' => $summary->totalCredits,
                'llm_usd' => $pricing->llmUsd($llm->byRole()),
                'ujeebu_usd' => $creditMeter->totalUsd(),
                'exploration' => $next,
            ];
        };

        $campaign = new Campaign(
            maxCycles: (int) $input->getOption('max-cycles'),
            maxCredits: (int) $input->getOption('max-credits'),
            dryStreakLimit: (int) $input->getOption('dry-streak'),
            maxSeconds: $maxSeconds,
            maxLlmUsd: (float) $input->getOption('max-llm-usd'),
            maxUjeebuUsd: (float) $input->getOption('max-ujeebu-usd'),
        );
        $res = $campaign->run($explStore->load(), $runCycle);

        $output->writeln(sprintf('<info>Campaign done.</info> %d cycle(s), %d new rows, %d credits, LLM ~$%.4f, Ujeebu ~$%.4f, %ds, stop=%s',
            $res['cycles'], $res['total_new'], $res['total_credits'], $res['llm_usd'], $res['ujeebu_usd'], $res['seconds'], $res['stop']));

        $csv = $config->output()['csv'] ?? "storage/out/{$job}.csv";
        $cols = $config->output()['csv_columns'] ?: array_map(static fn($f) => $f->name, $config->schema());
        $n = CsvExporter::exportJob($job, $csv, $cols, (bool) ($config->output()['export_partials'] ?? false));
        $output->writeln("<info>Exported</info> {$n} rows -> {$csv}");
        return 0;
    }
}
