<?php
namespace App\Console;

use App\Lib\Harvester\Capability\CapabilityStore;
use App\Lib\Harvester\ConfigSynthesizer;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Llm\TaphraLlm;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;
use Taphra\Ai\AI;

#[AsCommand(name: 'harvest:init', description: 'Synthesize a job config YAML from a natural-language prompt')]
final class HarvestInitCommand extends Command
{
    public function __construct(private ?Llm $llm = null)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('prompt', null, InputOption::VALUE_REQUIRED, 'What to harvest')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Output YAML path');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $prompt = (string) $input->getOption('prompt');
        $out = (string) ($input->getOption('out') ?: 'app/Config/jobs/generated.yml');
        if ($prompt === '') {
            $output->writeln('<error>--prompt is required</error>');
            return 1;
        }
        $llm = $this->llm;
        if ($llm === null) {
            AI::configure(['default_provider' => 'anthropic',
                'providers' => ['anthropic' => ['api_key' => getenv('ANTHROPIC_API_KEY') ?: '', 'model' => \App\Lib\Harvester\Llm\Models::strong()]]]);
            $llm = new TaphraLlm(\App\Lib\Harvester\Llm\Models::strong());
        }
        $catalog = \App\Lib\Harvester\Provider\ProviderCatalog::fromFile(__DIR__ . '/../Config/providers.yml');
        $available = [
            'serp' => $catalog->availableFor('serp'),
            'scrape' => $catalog->availableFor('scrape'),
        ];
        $capStore = CapabilityStore::fromDir(__DIR__ . '/../Config/capabilities');
        $caps = $capStore->promptText($catalog->instances(), \App\Lib\Harvester\Knowledge\UjeebuKnowledge::installed(), $prompt);
        $config = (new ConfigSynthesizer($llm, \App\Lib\Harvester\Llm\Models::strong()))->synthesize($prompt, $available, $caps);
        @mkdir(dirname($out), 0775, true);
        file_put_contents($out, Yaml::dump($config, 6, 2));
        $output->writeln("<info>Wrote job config:</info> $out");
        $output->writeln('Review/edit it, then run: php taphra harvest:run --config=' . $out);
        return 0;
    }
}
