<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Taphra\Ai\AI;
use Taphra\Ai\Builder\AppBuilder;
use Taphra\Ai\Builder\BuildPlan;
use Taphra\Ai\Builder\BuildReceipt;
use Taphra\Ai\Builder\TokenTracker;

/**
 * `php taphra ai:build`
 *
 * Iterative AI-powered app scaffolding. Describe what you want to build
 * in plain English; the agent generates all Taphra files, runs migrations,
 * and shows the URL to test against when done.
 *
 * In-session slash commands (type at the iterate prompt):
 *   /rollback   — undo everything built in this session
 *   /receipt    — show what this session has created so far
 *
 * Usage:
 *   php taphra ai:build
 *   php taphra ai:build "a blog with posts, tags, and comments"
 *   php taphra ai:build --provider=openai
 *   php taphra ai:build --continue
 */
#[AsCommand(name: 'ai:build')]
class AiBuildCommand extends Command
{
    use AiBootstrapTrait;

    protected static $defaultName = 'ai:build';

    protected function configure(): void
    {
        $this
            ->setDescription('Build a Taphra app from a natural language description using AI')
            ->addArgument('description', InputArgument::OPTIONAL, 'What to build')
            ->addOption('provider',              'p', InputOption::VALUE_REQUIRED, 'AI provider to use (anthropic, openai, ollama)')
            ->addOption('model',                 'm', InputOption::VALUE_REQUIRED, 'Model override')
            ->addOption('port',                  null, InputOption::VALUE_REQUIRED, 'Dev server port for URL display', '8080')
            ->addOption('dontaskforpermissions', null, InputOption::VALUE_NONE,     'Skip all confirmation prompts for destructive commands and overwrites')
            ->addOption('continue',              null, InputOption::VALUE_NONE,     'Continue the most recent build session');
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

        // ── Permission mode ───────────────────────────────────────────────────
        $skipConfirm = (bool) $input->getOption('dontaskforpermissions');
        $confirmFn   = $skipConfirm
            ? fn(string $msg): bool => true
            : fn(string $msg): bool => $io->confirm("  <fg=yellow>Confirm:</> $msg", false);

        // ── Token tracker ─────────────────────────────────────────────────────
        $tracker = new TokenTracker();
        $tracker->onAdd(function (int $in, int $out, int $totalIn, int $totalOut, float $callSec) use ($output): void {
            $output->writeln(sprintf(
                '  <fg=gray>  ↳ %s in / %s out  │  total %s tokens  │  %s</>',
                number_format($in), number_format($out),
                number_format($totalIn + $totalOut),
                TokenTracker::formatDuration($callSec)
            ));
        });

        // ── Header ────────────────────────────────────────────────────────────
        $io->newLine();
        $io->writeln('  <fg=blue;options=bold>Taphra AI Builder</>  <fg=gray>powered by ' . $provider->getName() . '</>');
        $io->writeln('  <fg=gray>Type your description, then press Enter. Slash commands: /rollback /receipt /exit</>');
        $io->newLine();

        // ── Builder ───────────────────────────────────────────────────────────
        $builder = new AppBuilder($provider, $tracker, $projectRoot, $confirmFn);

        // Streaming: show each tool call as it fires
        $builder->onToolCall(function (string $name, array $params) use ($output): void {
            $label = match ($name) {
                'create_file'  => '<fg=green>create</>  ' . ($params['path'] ?? ''),
                'update_file'  => '<fg=yellow>patch</>   ' . ($params['path'] ?? ''),
                'read_file'    => '<fg=gray>read</>    ' . ($params['path'] ?? ''),
                'list_files'   => '<fg=gray>ls</>      ' . ($params['directory'] ?? '.'),
                'run_command'  => '<fg=cyan>run</>     ' . ($params['command'] ?? ''),
                default        => "<fg=gray>{$name}</>",
            };
            $output->writeln("    <fg=gray>→</> {$label}");
        });

        // Validation errors callback
        $builder->onValidationError(function (array $errors) use ($output): void {
            $output->writeln('  <fg=yellow>Validation errors — auto-fixing…</>');
            foreach ($errors as $err) {
                $output->writeln('    <fg=red>✗</> ' . explode("\n", $err)[0]);
            }
        });

        // ── --continue mode ───────────────────────────────────────────────────
        $isContinue = (bool) $input->getOption('continue');
        $iteration  = 0;
        $description = $input->getArgument('description') ?? '';

        if ($isContinue) {
            $prevReceipt = BuildReceipt::loadLatest($projectRoot);
            if ($prevReceipt === null) {
                $io->error('No previous build session found. Run without --continue to start a new build.');
                return Command::FAILURE;
            }
            $io->writeln(sprintf(
                '  <fg=yellow>Continuing:</> %s  <fg=gray>(%d files, %s)</>',
                $prevReceipt->description,
                count($prevReceipt->filesCreated),
                $prevReceipt->timestamp
            ));
            $io->newLine();
            $builder->continueFromReceipt($prevReceipt);
            $iteration   = 1;        // skip planning, go straight to iterate
            $description = $description ?: $io->ask('  What would you like to add?') ?? '';
            if (empty($description) || strtolower(trim($description)) === 'exit') {
                return Command::SUCCESS;
            }
        }

        // ── Get initial description ───────────────────────────────────────────
        if (!$isContinue && empty($description)) {
            $description = $io->ask('What would you like to build?') ?? '';
        }

        if (!$isContinue && empty($description)) {
            $io->error('No description provided.');
            return Command::FAILURE;
        }

        // ── Build / iterate loop ──────────────────────────────────────────────
        while (true) {
            $iteration++;
            $io->newLine();

            if ($iteration === 1 && !$isContinue) {
                // ── Phase 1: Plan ─────────────────────────────────────────────
                $io->writeln('  <options=bold>Planning…</>');
                try {
                    $plan = $builder->plan($description);
                } catch (\Throwable $e) {
                    $io->error('Planning failed: ' . $e->getMessage());
                    return Command::FAILURE;
                }

                $this->displayPlan($io, $plan);

                if (!$io->confirm('  Proceed with this plan?', true)) {
                    $description = $io->ask('Revise your description') ?? '';
                    if (empty($description) || strtolower(trim($description)) === 'exit') {
                        break;
                    }
                    $iteration = 0;
                    continue;
                }

                // ── Phase 2: Execute ──────────────────────────────────────────
                $io->newLine();
                $io->writeln('  <options=bold>Building…</>');

                try {
                    $result = $builder->execute($plan, $description);
                } catch (\Throwable $e) {
                    $io->error('Build failed: ' . $e->getMessage());
                    return Command::FAILURE;
                }
            } else {
                // ── Subsequent / continue iterations ──────────────────────────
                $io->writeln('  <options=bold>Working…</>');
                try {
                    $result = $builder->iterate($description);
                } catch (\Throwable $e) {
                    $io->error('Failed: ' . $e->getMessage());
                    return Command::FAILURE;
                }
            }

            // ── Show agent summary ────────────────────────────────────────────
            if (!empty($result['content'])) {
                $io->newLine();
                $io->writeln('  ' . str_replace("\n", "\n  ", trim($result['content'])));
            }

            $this->displaySummary($io, $builder, $tracker, $projectRoot, (int) $input->getOption('port'));

            // ── Next iteration prompt ─────────────────────────────────────────
            $io->newLine();
            $next = $io->ask('  What would you like to add? <fg=gray>(/rollback /receipt /exit)</>', null);

            if ($next === null || trim($next) === '' || strtolower(trim($next)) === '/exit' || strtolower(trim($next)) === 'exit') {
                break;
            }

            // Slash commands
            if (strtolower(trim($next)) === '/rollback') {
                $this->handleRollback($io, $builder, $projectRoot, $skipConfirm);
                break;
            }

            if (strtolower(trim($next)) === '/receipt') {
                $this->handleReceipt($io, $builder);
                // Don't break — let the user continue
                $next = $io->ask('  What would you like to add? <fg=gray>(/rollback /receipt /exit)</>', null);
                if ($next === null || trim($next) === '' || strtolower(trim($next)) === '/exit') {
                    break;
                }
            }

            $description = $next;
        }

        $io->newLine();
        $io->writeln('  <fg=green>Done!</>  Total tokens used: <options=bold>' . $tracker->summary() . '</>');
        $io->newLine();

        return Command::SUCCESS;
    }

    // ── Slash command handlers ────────────────────────────────────────────────

    private function handleRollback(SymfonyStyle $io, AppBuilder $builder, string $projectRoot, bool $skipConfirm): void
    {
        $receipt = $builder->receipt();

        if ($receipt === null) {
            $io->writeln('  <fg=yellow>Nothing to roll back — no build receipt for this session.</>');
            return;
        }

        $io->newLine();
        $io->writeln('  <fg=red;options=bold>Rolling back this session:</>');
        foreach ($receipt->filesCreated as $f) {
            $io->writeln("    <fg=red>✗ delete</>  $f");
        }
        foreach ($receipt->filesOverwritten as $e) {
            $io->writeln("    <fg=yellow>↩ restore</> {$e['path']}");
        }
        foreach ($receipt->filesPatched as $e) {
            $io->writeln("    <fg=yellow>↩ restore</> {$e['path']}");
        }
        if ($receipt->migrationsRun) {
            $io->writeln('    <fg=magenta>↩ migrations:</> ' . implode(', ', $receipt->migrationsRun));
        }
        $io->newLine();

        if (!$skipConfirm && !$io->confirm('  Proceed with rollback?', false)) {
            $io->writeln('  Cancelled.');
            return;
        }

        $result = $receipt->rollback($projectRoot, function (string $msg) use ($io): void {
            $io->writeln("  <fg=gray>  → {$msg}</>");
        });

        $io->newLine();
        if ($result['ok']) {
            $io->writeln('  <fg=green>Rollback complete.</>');
        } else {
            $io->writeln('  <fg=yellow>Rollback completed with errors:</>');
            foreach ($result['errors'] as $err) {
                $io->writeln("    <fg=red>✗</> $err");
            }
        }
    }

    private function handleReceipt(SymfonyStyle $io, AppBuilder $builder): void
    {
        $receipt = $builder->receipt();
        if ($receipt === null) {
            $io->writeln('  <fg=gray>No receipt yet (build not started).</>');
            return;
        }
        $io->newLine();
        $io->writeln('  <fg=yellow>Session receipt:</> ' . $receipt->id);
        if ($receipt->filesCreated) {
            $io->writeln('  Files created: ' . count($receipt->filesCreated));
            foreach ($receipt->filesCreated as $f) {
                $io->writeln("    <fg=green>✓</> $f");
            }
        }
        if ($receipt->migrationsRun) {
            $io->writeln('  Migrations run: ' . implode(', ', $receipt->migrationsRun));
        }
        $io->newLine();
    }

    // ── Display helpers ───────────────────────────────────────────────────────

    private function displayPlan(SymfonyStyle $io, BuildPlan $plan): void
    {
        $io->newLine();
        $io->writeln('  <options=bold>' . $plan->summary . '</>');
        $io->newLine();
        $io->writeln('  <fg=yellow>Files to create:</>');
        foreach ($plan->files as $f) {
            $io->writeln(sprintf('    <fg=gray>%-50s</> %s', $f['path'], $f['description'] ?? ''));
        }

        if (!empty($plan->routes)) {
            $io->newLine();
            $io->writeln('  <fg=yellow>Routes:</>');
            foreach ($plan->routes as $r) {
                $io->writeln(sprintf('    <fg=cyan>%-7s</> %s', $r['method'] ?? 'GET', $r['path'] ?? ''));
            }
        }

        if (!empty($plan->outOfScope)) {
            $io->newLine();
            $io->writeln('  <fg=yellow>Out of scope (manual steps):</>');
            foreach ($plan->outOfScope as $item) {
                $io->writeln("    <fg=gray>•</> $item");
            }
        }

        $io->newLine();
    }

    private function displaySummary(
        SymfonyStyle $io,
        AppBuilder   $builder,
        TokenTracker $tracker,
        string       $projectRoot,
        int          $port
    ): void {
        $created = $builder->filesCreated();
        $receipt = $builder->receipt();

        $io->newLine();
        $io->writeln('  ' . str_repeat('─', 56));

        if (!empty($created)) {
            $io->writeln('  <fg=green>Files written:</>');
            foreach ($created as $f) {
                $io->writeln("    <fg=green>✓</> $f");
            }
        }

        $io->newLine();
        $io->writeln('  <fg=yellow>Tokens:</> ' . $tracker->summary());

        if ($receipt) {
            $io->writeln(sprintf(
                '  <fg=gray>Receipt:</> %s  <fg=gray>(php taphra ai:rollback to undo)</>',
                $receipt->id
            ));
        }

        // Detect primary route for URL suggestion
        $routesFile = $projectRoot . '/app/Config/routes.yml';
        $url        = 'http://localhost:' . $port;
        if (file_exists($routesFile)) {
            $routesYaml = file_get_contents($routesFile);
            if (preg_match('/GET\s+([a-z][a-z0-9_\\\\\/\-]+)/m', $routesYaml, $m)) {
                $path = str_replace('\\/', '/', $m[1]);
                $url  = 'http://localhost:' . $port . '/' . ltrim($path, '/');
            }
        }

        $io->newLine();
        $io->writeln("  <fg=cyan>Test at:</> <options=bold>$url</>");
        $io->writeln('  <fg=gray>Run <options=bold>php taphra serve</> to start the dev server</>');
        $io->writeln('  ' . str_repeat('─', 56));
    }
}
