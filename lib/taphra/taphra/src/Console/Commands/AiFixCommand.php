<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;
use Taphra\Ai\AI;
use Taphra\Ai\AgentLoop;
use Taphra\Ai\Builder\TokenTracker;
use Taphra\Ai\Builder\TokenTrackingProvider;
use Taphra\Ai\Builder\TaphraSkill;
use Taphra\Ai\Builder\Tools\CreateFileTool;
use Taphra\Ai\Builder\Tools\ReadFileTool;
use Taphra\Ai\Builder\Tools\ListFilesTool;
use Taphra\Ai\Builder\Tools\RunCommandTool;

/**
 * `php taphra ai:fix`
 *
 * Paste an error message or stack trace; the agent reads the relevant files,
 * diagnoses the root cause, and applies the minimal fix.
 *
 * Usage:
 *   php taphra ai:fix
 *   php taphra ai:fix "Undefined variable $post in PostController.class.php on line 42"
 *   php taphra ai:fix --provider=openai
 *   cat error.log | php taphra ai:fix
 */
#[AsCommand(name: 'ai:fix')]
class AiFixCommand extends Command
{
    use AiBootstrapTrait;

    protected static $defaultName = 'ai:fix';

    protected function configure(): void
    {
        $this
            ->setDescription('Diagnose and fix errors in your Taphra app using AI')
            ->addArgument('error', InputArgument::OPTIONAL, 'Error message or stack trace to fix')
            ->addOption('provider',              'p', InputOption::VALUE_REQUIRED, 'AI provider to use (anthropic, openai, ollama)')
            ->addOption('model',                 'm', InputOption::VALUE_REQUIRED, 'Model override')
            ->addOption('dontaskforpermissions', null, InputOption::VALUE_NONE,    'Skip all confirmation prompts');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // ── Project root ──────────────────────────────────────────────────────
        $projectRoot = defined('ROOT_PATH') ? ROOT_PATH : getcwd();

        if (!is_dir($projectRoot . '/app')) {
            $io->error('No app/ directory found. Run this command from the root of a Taphra project.');
            return Command::FAILURE;
        }

        // ── AI config bootstrap (creates ai.yml on first run) ─────────────────
        if (!$this->ensureAiConfig($io, $projectRoot)) {
            return Command::FAILURE;
        }

        // ── Provider ──────────────────────────────────────────────────────────
        try {
            $providerName = $input->getOption('provider');
            $provider     = $providerName ? AI::provider($providerName) : AI::provider();
        } catch (\Throwable $e) {
            $io->error('AI provider not available: ' . $e->getMessage());
            $io->comment('Configure your provider in app/Config/ai.yml');
            return Command::FAILURE;
        }

        // ── Get error text ────────────────────────────────────────────────────
        $errorText = $input->getArgument('error');

        // Piped stdin (cat error.log | php taphra ai:fix)
        if (empty($errorText) && !$input->isInteractive()) {
            $errorText = trim(stream_get_contents(STDIN));
        }

        // Interactive prompt
        if (empty($errorText)) {
            $io->newLine();
            $io->writeln('  <fg=blue;options=bold>Taphra AI Fix</>  <fg=gray>powered by ' . $provider->getName() . '</>');
            $io->writeln('  <fg=gray>Paste your error message or stack trace below.</>');
            $io->newLine();
            $errorText = $io->ask('Error message');
        }

        if (empty($errorText)) {
            $io->error('No error provided.');
            return Command::FAILURE;
        }

        // ── Setup ─────────────────────────────────────────────────────────────
        $skipConfirm = (bool) $input->getOption('dontaskforpermissions');
        $confirmFn   = $skipConfirm
            ? fn(string $msg): bool => true
            : fn(string $msg): bool => $io->confirm("  <fg=yellow>Confirm:</> $msg", false);

        $tracker  = new TokenTracker();
        $tracker->onAdd(function (int $in, int $out, int $totalIn, int $totalOut, float $callSec) use ($output): void {
            $output->writeln(sprintf(
                '  <fg=gray>  ↳ %s in / %s out  │  total %s tokens  │  %s</>',
                number_format($in), number_format($out),
                number_format($totalIn + $totalOut),
                TokenTracker::formatDuration($callSec)
            ));
        });

        $trackingProvider = new TokenTrackingProvider($provider, $tracker);
        $createTool       = new CreateFileTool($projectRoot, $confirmFn);

        $agent = new AgentLoop($trackingProvider, maxIterations: 20);
        $agent->registerTool($createTool);
        $agent->registerTool(new ReadFileTool($projectRoot));
        $agent->registerTool(new ListFilesTool($projectRoot));
        $agent->registerTool(new RunCommandTool($projectRoot, $confirmFn));

        // ── Pre-read files referenced in the error ────────────────────────────
        $referencedFiles = $this->extractFileReferences($errorText, $projectRoot);
        $fileContext     = $this->buildFileContext($referencedFiles, $projectRoot);

        // ── Build messages ────────────────────────────────────────────────────
        $userPrompt = $this->buildUserPrompt($errorText, $fileContext);

        $messages = [
            ['role' => 'system', 'content' => TaphraSkill::fixPrompt($projectRoot)],
            ['role' => 'user',   'content' => $userPrompt],
        ];

        // ── Header ────────────────────────────────────────────────────────────
        $io->newLine();
        $io->writeln('  <fg=blue;options=bold>Taphra AI Fix</>  <fg=gray>powered by ' . $provider->getName() . '</>');
        $io->newLine();

        if (!empty($referencedFiles)) {
            $io->writeln('  <fg=yellow>Files referenced in error:</>');
            foreach ($referencedFiles as $f) {
                $io->writeln("    <fg=gray>→</> $f");
            }
            $io->newLine();
        }

        $io->writeln('  <options=bold>Diagnosing…</>');

        // ── Run agent ─────────────────────────────────────────────────────────
        try {
            $result = $agent->run($messages);
        } catch (\Throwable $e) {
            $io->error('Fix failed: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $fixed = $createTool->createdFiles();

        // ── Post-fix validation ───────────────────────────────────────────────
        $syntaxErrors = $this->validateFiles($fixed, $projectRoot);

        // If syntax errors remain, one more self-correction attempt
        if (!empty($syntaxErrors)) {
            $io->writeln('  <fg=yellow>Syntax errors remain — attempting auto-correction…</>');
            $fixMsg = "The files you wrote still have syntax errors:\n\n"
                    . implode("\n\n", $syntaxErrors)
                    . "\n\nFix the syntax only — no other changes.";
            try {
                $result = $agent->run($fixMsg);
                $fixed  = array_unique(array_merge($fixed, $createTool->createdFiles()));
                $syntaxErrors = $this->validateFiles($fixed, $projectRoot);
            } catch (\Throwable $e) {
                // Best-effort; show whatever was done
            }
        }

        // ── Output ────────────────────────────────────────────────────────────
        $io->newLine();
        if (!empty($result['content'])) {
            $io->writeln('  ' . str_replace("\n", "\n  ", trim($result['content'])));
        }

        $io->newLine();
        $io->writeln('  ' . str_repeat('─', 56));

        if (!empty($fixed)) {
            $io->writeln('  <fg=green>Files modified:</>');
            foreach ($fixed as $f) {
                $icon = in_array($f, array_column($syntaxErrors, 0) ?: [], true) ? '<fg=red>✗</>' : '<fg=green>✓</>';
                $io->writeln("    {$icon} $f");
            }
        } else {
            $io->writeln('  <fg=gray>No files were modified.</> The agent may have found a config or environment issue.');
        }

        if (!empty($syntaxErrors)) {
            $io->newLine();
            $io->writeln('  <fg=red>Syntax errors remain — manual fix needed:</>');
            foreach ($syntaxErrors as $err) {
                $io->writeln('    <fg=red>✗</> ' . explode("\n", $err)[0]);
            }
        }

        $io->newLine();
        $io->writeln('  <fg=yellow>Tokens:</> ' . $tracker->summary());
        $io->writeln('  ' . str_repeat('─', 56));
        $io->newLine();

        return empty($syntaxErrors) ? Command::SUCCESS : Command::FAILURE;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Extract relative app/ file paths referenced in a PHP error or stack trace.
     * Handles:
     *   - "in /abs/path/to/app/Foo.php on line N"
     *   - "app/Controllers/Foo.class.php:42"
     *   - "#N /abs/path/to/app/Foo.php(42)"  — stack frame format
     */
    private function extractFileReferences(string $error, string $projectRoot): array
    {
        $root  = rtrim(realpath($projectRoot) ?: $projectRoot, '/\\');
        $found = [];

        // Absolute paths
        if (preg_match_all('/([\/\w\-\.]+\.php)(?:\((\d+)\)|:\d+| on line \d+)?/', $error, $m)) {
            foreach ($m[1] as $path) {
                $real = realpath($path) ?: $path;
                if (str_starts_with($real, $root . '/')) {
                    $rel = substr($real, strlen($root) + 1);
                    if (file_exists($root . '/' . $rel)) {
                        $found[$rel] = true;
                    }
                }
            }
        }

        // Relative app/ paths
        if (preg_match_all('/\b(app\/[\w\/\-\.]+\.php)/', $error, $m)) {
            foreach ($m[1] as $rel) {
                if (file_exists($root . '/' . $rel)) {
                    $found[$rel] = true;
                }
            }
        }

        // Limit to 5 files to avoid flooding the prompt
        return array_slice(array_keys($found), 0, 5);
    }

    /**
     * Read file contents and format them as a code-fenced context block.
     */
    private function buildFileContext(array $files, string $projectRoot): string
    {
        if (empty($files)) {
            return '';
        }

        $parts = [];
        foreach ($files as $rel) {
            $content = file_get_contents($projectRoot . '/' . $rel);
            $parts[] = "### {$rel}\n```php\n{$content}\n```";
        }

        return "\n\n## Files referenced in the error\n\n" . implode("\n\n", $parts);
    }

    private function buildUserPrompt(string $errorText, string $fileContext): string
    {
        return "Fix this error in my Taphra application:\n\n"
             . "```\n{$errorText}\n```"
             . $fileContext
             . "\n\nDiagnose the root cause, fix the relevant file(s) using create_file, "
             . "and explain what was wrong and what you changed.";
    }

    /**
     * Run php -l on an array of relative file paths.
     * Returns error strings for any that fail.
     */
    private function validateFiles(array $relativePaths, string $projectRoot): array
    {
        $errors = [];
        foreach ($relativePaths as $rel) {
            $full = $projectRoot . '/' . $rel;
            if (!file_exists($full) || pathinfo($full, PATHINFO_EXTENSION) !== 'php') {
                continue;
            }
            $p = new Process([PHP_BINARY, '-l', $full], $projectRoot, null, null, 15);
            $p->run();
            if ($p->getExitCode() !== 0) {
                $out    = trim($p->getOutput() . "\n" . $p->getErrorOutput());
                $errors[] = "Syntax error in {$rel}:\n{$out}";
            }
        }
        return $errors;
    }
}
