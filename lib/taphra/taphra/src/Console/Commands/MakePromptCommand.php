<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra make:prompt <name>`
 *
 * Generates a .prompt.php stub in app/Prompts/.
 */
#[AsCommand(name: 'make:prompt')]
class MakePromptCommand extends Command
{
    protected static $defaultName = 'make:prompt';

    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new prompt template stub (app/Prompts/)')
            ->addArgument('name', InputArgument::REQUIRED, 'Prompt name (kebab-case recommended, e.g. summarise-article)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name        = $input->getArgument('name');
        $promptPath  = APP_PATH . DIRECTORY_SEPARATOR . 'Prompts';
        $filename    = $promptPath . DIRECTORY_SEPARATOR . "{$name}.prompt.php";

        if (!is_dir($promptPath)) {
            mkdir($promptPath, 0755, true);
        }

        if (file_exists($filename)) {
            $output->writeln("<error>Prompt already exists: $filename</error>");
            return Command::FAILURE;
        }

        $className = str_replace(['-', '_'], '', ucwords($name, '-_'));

        $stub = <<<PHP
<?php
use Taphra\Ai\Prompt;

/**
 * {$className} prompt template.
 *
 * Usage:
 *   \$messages = Prompt::load('{$name}')
 *       ->with(['key' => 'value'])
 *       ->toMessages();
 *   AI::provider()->complete(\$messages);
 */
return new class extends Prompt {

  public function variables(): array {
    return [
      // Declare expected variable names and their descriptions
      // 'topic' => 'The topic to summarise',
    ];
  }

  public function system(): string {
    return 'You are a helpful assistant.';
  }

  public function user(): string {
    return <<<PROMPT
// Write your user prompt here.
// Access variables via: {\$this->get('topic')}
PROMPT;
  }
};
PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Prompt created:</info> $filename");

        return Command::SUCCESS;
    }
}
