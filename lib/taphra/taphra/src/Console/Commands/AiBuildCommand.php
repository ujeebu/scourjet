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
use Taphra\Ai\Builder\ConsoleApprover;
use Taphra\Ai\Builder\TerminalText;
use Taphra\Ai\Builder\TokenTracker;

/**
 * `php taphra ai:build`
 *
 * Iterative AI-powered app scaffolding. Describe what you want to build
 * in plain English; the agent generates all Taphra files, runs migrations,
 * and shows the URL to test against when done.
 *
 * Every file change and every command outside the allow-list is shown and
 * needs approval ([y]es, [n]o, [a]ll for the session). The receipt is saved
 * after every change, so even a failed build can be undone with ai:rollback.
 *
 * In-session slash commands (type at the iterate prompt):
 *   /rollback   undo everything built in this session
 *   /receipt    show what this session has created so far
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

    /** Project root override (tests); null uses ROOT_PATH or the working directory. */
    private ?string $projectRootOverride;

    /**
     * Create the command. Tests pass $projectRoot to use instead of ROOT_PATH or
     * the working directory.
     */
    public function __construct(?string $projectRoot = null)
    {
        $this->projectRootOverride = $projectRoot;
        parent::__construct();
    }

    /**
     * Declare the optional description and the --provider, --model, --port,
     * --dontaskforpermissions and --continue options.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Build a Taphra app from a natural language description using AI')
            ->addArgument('description', InputArgument::OPTIONAL, 'What to build')
            ->addOption('provider',              'p', InputOption::VALUE_REQUIRED, 'AI provider to use (anthropic, openai, ollama)')
            ->addOption('model',                 'm', InputOption::VALUE_REQUIRED, 'Model override')
            ->addOption('port',                  null, InputOption::VALUE_REQUIRED, 'Dev server port for URL display', '8080')
            ->addOption('dontaskforpermissions', null, InputOption::VALUE_NONE,     'Apply every file change and run every command outside the allow-list without asking (prints a warning; blocked commands stay blocked)')
            ->addOption('continue',              null, InputOption::VALUE_NONE,     'Continue the most recent build session');
    }

    /**
     * Run a build session: plan from the description and ask to go ahead, build,
     * then take follow-up requests until the user exits or types /rollback. With
     * --continue the latest receipt is resumed and planning is skipped. Every
     * change goes into a receipt, so ai:rollback can undo it. Returns FAILURE when
     * there is no app/ folder, no AI config or provider, no description, or a
     * step fails.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // ── Project root ──────────────────────────────────────────────────────
        $projectRoot = $this->projectRootOverride ?? (defined('ROOT_PATH') ? ROOT_PATH : getcwd());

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
        $approver    = new ConsoleApprover($io, $skipConfirm, $input->isInteractive());

        // ── Model override ────────────────────────────────────────────────────
        $model           = $input->getOption('model');
        $providerOptions = is_string($model) && $model !== '' ? ['model' => $model] : [];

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
        $io->writeln('  <fg=blue;options=bold>Taphra AI Builder</>  <fg=gray>powered by ' . $provider->getName()
            . ($providerOptions ? ' (' . $providerOptions['model'] . ')' : '') . '</>');
        $io->writeln('  <fg=gray>Type your description, then press Enter. Slash commands: /rollback /receipt /exit</>');
        $io->newLine();
        $approver->warnAutoApprove();

        // ── Builder ───────────────────────────────────────────────────────────
        $builder = new AppBuilder(
            $provider,
            $tracker,
            $projectRoot,
            $approver->forWrites(),
            [],
            [],
            $providerOptions,
            $approver->forCommands()
        );

        // Streaming: show each tool call as it fires
        $builder->onToolCall(function (string $name, array $params) use ($output): void {
            $label = match ($name) {
                'create_file'  => '<fg=green>create</>  ' . TerminalText::forConsole((string) ($params['path'] ?? '')),
                'update_file'  => '<fg=yellow>patch</>   ' . TerminalText::forConsole((string) ($params['path'] ?? '')),
                'read_file'    => '<fg=gray>read</>    ' . TerminalText::forConsole((string) ($params['path'] ?? '')),
                'list_files'   => '<fg=gray>ls</>      ' . TerminalText::forConsole((string) ($params['directory'] ?? '.')),
                'run_command'  => '<fg=cyan>run</>     ' . TerminalText::forConsole((string) ($params['command'] ?? '')),
                default        => '<fg=gray>' . TerminalText::forConsole($name) . '</>',
            };
            $output->writeln("    <fg=gray>→</> {$label}");
        });

        // Validation errors callback
        $builder->onValidationError(function (array $errors) use ($output): void {
            $output->writeln('  <fg=yellow>Validation errors, fixing them…</>');
            foreach ($errors as $err) {
                $output->writeln('    <fg=red>✗</> ' . TerminalText::forConsole(explode("\n", $err)[0]));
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
                TerminalText::forConsole($prevReceipt->description),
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
                    $this->printUndoHint($io, $builder);
                    return Command::FAILURE;
                }
            } else {
                // ── Subsequent / continue iterations ──────────────────────────
                $io->writeln('  <options=bold>Working…</>');
                try {
                    $result = $builder->iterate($description);
                } catch (\Throwable $e) {
                    $io->error('Failed: ' . $e->getMessage());
                    $this->printUndoHint($io, $builder);
                    return Command::FAILURE;
                }
            }

            // ── Show agent summary ────────────────────────────────────────────
            if (!empty($result['content'])) {
                $io->newLine();
                $io->writeln('  ' . str_replace("\n", "\n  ", TerminalText::forConsole(trim((string) $result['content']))));
            }

            $this->displaySummary($io, $builder, $tracker, $projectRoot, (int) $input->getOption('port'));

            // ── Next iteration prompt ─────────────────────────────────────────
            $io->newLine();
            $next = $io->ask('  What would you like to add? <fg=gray>(/rollback /receipt /exit)</>', null);

            // /receipt shows the receipt and asks again, so the answer after it is
            // read like any other (a request, /rollback, /exit or exit).
            while ($next !== null && strtolower(trim($next)) === '/receipt') {
                $this->handleReceipt($io, $builder);
                $next = $io->ask('  What would you like to add? <fg=gray>(/rollback /receipt /exit)</>', null);
            }

            if ($next === null || trim($next) === '' || strtolower(trim($next)) === '/exit' || strtolower(trim($next)) === 'exit') {
                break;
            }

            // Slash commands
            if (strtolower(trim($next)) === '/rollback') {
                $builder->close();
                $this->handleRollback($io, $builder, $projectRoot, $skipConfirm);
                break;
            }

            $description = $next;
        }

        $builder->close();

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
            $io->writeln('  <fg=yellow>Nothing to roll back; no build receipt for this session.</>');
            return;
        }

        if ($receipt->isEmpty()) {
            $io->writeln('  <fg=yellow>Nothing to roll back: this session has not changed anything.</>');
            return;
        }

        $io->newLine();
        $io->writeln('  <fg=red;options=bold>Rolling back this session:</>');
        foreach ($receipt->pathsToDelete() as $f) {
            $io->writeln('    <fg=red>✗ delete</>  ' . TerminalText::forConsole($f));
        }
        foreach ($receipt->filesOverwritten as $e) {
            $io->writeln('    <fg=yellow>↩ restore</> ' . TerminalText::forConsole($e['path']));
        }
        foreach ($receipt->filesPatched as $e) {
            $io->writeln('    <fg=yellow>↩ restore</> ' . TerminalText::forConsole($e['path']));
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
            $io->writeln('  <fg=gray>  → ' . TerminalText::forConsole($msg) . '</>');
        });

        foreach ($result['skipped'] ?? [] as $msg) {
            $io->writeln('  <fg=yellow>!</> ' . TerminalText::forConsole($msg));
        }

        $io->newLine();
        if ($result['ok']) {
            $io->writeln('  <fg=green>Rollback complete.</>');
        } else {
            $io->writeln('  <fg=yellow>Rollback completed with errors:</>');
            foreach ($result['errors'] as $err) {
                $io->writeln('    <fg=red>✗</> ' . TerminalText::forConsole($err));
            }
        }
    }

    /**
     * Print what this session has changed so far (files created, overwritten and
     * patched, migrations run), for the /receipt slash command.
     */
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
                $io->writeln('    <fg=green>✓</> ' . TerminalText::forConsole($f));
            }
        }
        if ($receipt->filesOverwritten) {
            $io->writeln('  Files overwritten (backup kept): ' . count($receipt->filesOverwritten));
            foreach ($receipt->filesOverwritten as $e) {
                $io->writeln('    <fg=yellow>↺</> ' . TerminalText::forConsole($e['path']));
            }
        }
        if ($receipt->filesPatched) {
            $io->writeln('  Files patched (original kept): ' . count($receipt->filesPatched));
            foreach ($receipt->filesPatched as $e) {
                $io->writeln('    <fg=yellow>↺</> ' . TerminalText::forConsole($e['path']));
            }
        }
        if ($receipt->migrationsRun) {
            $io->writeln('  Migrations run: ' . implode(', ', $receipt->migrationsRun));
        }
        $io->newLine();
    }

    /**
     * After a failed step, name the receipt that holds the changes made so far and
     * the ai:rollback command that undoes them. Prints nothing when nothing changed.
     */
    private function printUndoHint(SymfonyStyle $io, AppBuilder $builder): void
    {
        $receipt = $builder->receipt();
        if ($receipt !== null && !$receipt->isEmpty()) {
            $io->writeln(sprintf(
                '  <fg=yellow>Changes made before the failure are recorded in receipt %s.</> Run <options=bold>php taphra ai:rollback %s</> to undo them.',
                $receipt->id,
                $receipt->id
            ));
        }
    }

    /**
     * First plain (non-regex) path from the GET: section of routes.yml, or
     * from all: when there is no GET: section. Null when there is none.
     */
    public static function firstStaticGetRoute(string $routesFile): ?string
    {
        if (!is_file($routesFile)) {
            return null;
        }
        try {
            $routes = \Symfony\Component\Yaml\Yaml::parseFile($routesFile);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($routes)) {
            return null;
        }
        foreach (['GET', 'get', 'all', 'ALL'] as $section) {
            foreach ((array) ($routes[$section] ?? []) as $pattern => $target) {
                $pattern = str_replace('\\/', '/', (string) $pattern);
                if ($pattern !== '' && !preg_match('/[()\[\]+*?^$\\\\{\s]/', $pattern)) {
                    return $pattern;
                }
            }
        }
        return null;
    }

    // ── Display helpers ───────────────────────────────────────────────────────

    private function displayPlan(SymfonyStyle $io, BuildPlan $plan): void
    {
        $io->newLine();
        $io->writeln('  <options=bold>' . TerminalText::forConsole((string) $plan->summary) . '</>');
        $io->newLine();
        $io->writeln('  <fg=yellow>Files to create:</>');
        foreach ($plan->files as $f) {
            $io->writeln(sprintf('    <fg=gray>%-50s</> %s', TerminalText::forConsole((string) ($f['path'] ?? '')), TerminalText::forConsole((string) ($f['description'] ?? ''))));
        }

        if (!empty($plan->routes)) {
            $io->newLine();
            $io->writeln('  <fg=yellow>Routes:</>');
            foreach ($plan->routes as $r) {
                $io->writeln(sprintf('    <fg=cyan>%-7s</> %s', TerminalText::forConsole((string) ($r['method'] ?? 'GET')), TerminalText::forConsole((string) ($r['path'] ?? ''))));
            }
        }

        if (!empty($plan->outOfScope)) {
            $io->newLine();
            $io->writeln('  <fg=yellow>Out of scope (manual steps):</>');
            foreach ($plan->outOfScope as $item) {
                $io->writeln('    <fg=gray>•</> ' . TerminalText::forConsole((string) $item));
            }
        }

        $io->newLine();
    }

    /**
     * Print the files written in this session, the token use, the receipt id and a
     * URL to try on localhost:$port: the first plain GET route in routes.yml, or
     * the site root when there is none.
     */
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
                $io->writeln('    <fg=green>✓</> ' . TerminalText::forConsole($f));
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
        $path = self::firstStaticGetRoute($routesFile);
        if ($path !== null) {
            $url = 'http://localhost:' . $port . '/' . ltrim($path, '/');
        }

        $io->newLine();
        $io->writeln("  <fg=cyan>Test at:</> <options=bold>" . TerminalText::forConsole($url) . "</>");
        $io->writeln('  <fg=gray>Run <options=bold>php taphra serve</> to start the dev server</>');
        $io->writeln('  ' . str_repeat('─', 56));
    }
}
