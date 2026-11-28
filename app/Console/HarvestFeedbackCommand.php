<?php
namespace App\Console;

use App\Lib\Harvester\Feedback\FeedbackCsv;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\Steering\FeedbackInterpreter;
use App\Lib\Harvester\Store\FeedbackStore;
use App\Lib\Harvester\Store\SteeringStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Ai\AI;

#[AsCommand(name: 'harvest:feedback', description: 'Ingest reviewed CSV feedback and update the job steering profile')]
final class HarvestFeedbackCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('config', null, InputOption::VALUE_REQUIRED, 'Job config YAML path')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Reviewed CSV (action,reason columns)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = (string) $input->getOption('config');
        $from = (string) $input->getOption('from');
        if ($path === '' || !is_readable($path) || !is_readable($from)) {
            $output->writeln('<error>--config and --from must be readable</error>');
            return 1;
        }
        $config = JobConfig::fromFile($path);
        $job = pathinfo($path, PATHINFO_FILENAME);
        $items = FeedbackCsv::parse($from);
        (new FeedbackStore($job))->recordMany($items);

        AI::configure(['default_provider' => 'anthropic',
            'providers' => ['anthropic' => ['api_key' => getenv('ANTHROPIC_API_KEY') ?: '', 'model' => \App\Lib\Harvester\Llm\Models::strong()]]]);
        $steering = new SteeringStore($job);
        $models = $config->models();
        $profile = (new FeedbackInterpreter(new TaphraLlm($models['interpreter']), $models['interpreter']))
            ->interpret($config->objective(), $items, $steering->load());
        $steering->save($profile);

        $output->writeln('<info>Recorded ' . count($items) . ' feedback items; steering profile updated.</info>');
        return 0;
    }
}
