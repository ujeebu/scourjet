<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:prompt <name>`
 *
 * Generates a .prompt.php stub in app/Prompts/.
 */
#[AsCommand(name: 'make:prompt')]
class MakePromptCommand extends Command
{
    protected static $defaultName = 'make:prompt';

    /**
     * Declare the name argument: the prompt name, kebab-case recommended.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new prompt template stub (app/Prompts/)')
            ->addArgument('name', InputArgument::REQUIRED, 'Prompt name (kebab-case recommended, e.g. summarise-article)');
    }

    /**
     * Write app/Prompts/<name>.prompt.php, a file that returns a Prompt with an
     * example variable, system and user message. Returns INVALID for a name that
     * is not a slug, and fails when the file exists.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name        = (string) $input->getArgument('name');
        if (!GeneratorInput::isSlug($name)) {
            $output->writeln(GeneratorInput::valueError('prompt name', $name, 'summarise-article (letters, digits, - and _; paths are not allowed)'));
            return Command::INVALID;
        }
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
 *       ->with(['topic' => 'tides'])
 *       ->toMessages();
 *   AI::provider()->complete(\$messages);
 */
return new class extends Prompt {

  public function variables(): array {
    return [
      // Declare expected variable names and their descriptions
      'topic' => 'The topic to write about',
    ];
  }

  public function system(): string {
    return 'You are a helpful assistant.';
  }

  public function user(): string {
    // {name} placeholders are filled from ->with(['name' => ...]).
    return 'Write your user prompt here, for example: tell me about {topic}.';
  }
};

PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Prompt created:</info> $filename");

        return Command::SUCCESS;
    }
}
