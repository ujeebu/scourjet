<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:tool <Name>`
 *
 * Generates an AiTool subclass stub in app/AiTools/.
 */
#[AsCommand(name: 'make:tool')]
class MakeToolCommand extends Command
{
    protected static $defaultName = 'make:tool';

    /**
     * Declare the name argument: the tool class name, without the Tool suffix.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new AI tool stub (app/AiTools/)')
            ->addArgument('name', InputArgument::REQUIRED, 'Tool class name');
    }

    /**
     * Write app/AiTools/<Name>Tool.php, an AiTool whose name() is the snake_case
     * name (WebSearch gives web_search), with an example input schema. Fails when
     * the file exists; an invalid name returns INVALID.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name     = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $toolPath = APP_PATH . DIRECTORY_SEPARATOR . 'AiTools';
        $filename = $toolPath . DIRECTORY_SEPARATOR . "{$name}Tool.php";

        if (!is_dir($toolPath)) {
            mkdir($toolPath, 0755, true);
        }

        if (file_exists($filename)) {
            $output->writeln("<error>AiTool already exists: $filename</error>");
            return Command::FAILURE;
        }

        // Tool names are snake_case (web_search), the form model providers expect.
        $toolName  = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $name));
        $toolName  = (string) preg_replace('/_+/', '_', $toolName);
        $ns        = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl    = $ns ? "namespace {$ns}\\AiTools;\n\n" : '';

        $stub = <<<PHP
<?php
{$nsDecl}use Taphra\Ai\AiTool;

/**
 * {$name}Tool: an AI-callable tool.
 *
 * Register in your controller or agent:
 *   \$agent->registerTool(new {$name}Tool());
 */
class {$name}Tool extends AiTool {

  public function name(): string {
    return '{$toolName}';
  }

  public function description(): string {
    return 'Describe what this tool does for the AI model.';
  }

  public function inputSchema(): array {
    return [
      'type'       => 'object',
      'properties' => [
        'input' => ['type' => 'string', 'description' => 'The input value'],
      ],
      'required'   => ['input'],
    ];
  }

  public function execute(array \$params) {
    \$input = \$params['input'] ?? '';
    // TODO: implement tool logic
    return ['result' => "Processed: \$input"];
  }
}
PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>AiTool created:</info> $filename");

        return Command::SUCCESS;
    }
}
