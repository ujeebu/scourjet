<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Taphra\Ai\Builder\BuildReceipt;
use Taphra\Ai\Builder\TerminalText;

/**
 * `php taphra ai:rollback`
 *
 * Undoes the most recent (or a specific) ai:build or ai:fix session:
 *   - Deletes files that were created
 *   - Restores files that were overwritten or patched
 *   - Rolls back migrations that ran
 *
 * Files changed after the session are left alone unless --force is given.
 * Only paths under app/ are ever touched, whatever the receipt says.
 *
 * Usage:
 *   php taphra ai:rollback               # undo the latest build
 *   php taphra ai:rollback 20260328143   # undo a specific build by ID
 *   php taphra ai:rollback --list        # list all saved build receipts
 *   php taphra ai:rollback --force       # also undo files edited after the build
 */
#[AsCommand(name: 'ai:rollback')]
class AiRollbackCommand extends Command
{
    protected static $defaultName = 'ai:rollback';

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
     * Declare the optional receipt id and the --list, --yes and --force options.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Undo a previous ai:build session (delete files, restore backups, rollback migrations)')
            ->addArgument('id', InputArgument::OPTIONAL, 'Build receipt ID to roll back (default: latest)')
            ->addOption('list',  'l', InputOption::VALUE_NONE, 'List all saved build receipts')
            ->addOption('yes',   'y', InputOption::VALUE_NONE, 'Skip confirmation prompt')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Also restore or delete files that were edited after the build');
    }

    /**
     * Show what the chosen receipt (the latest one by default) will undo, ask for
     * confirmation unless --yes is given, then undo it and print each action, error
     * and skipped file. Returns FAILURE when the receipt is missing or invalid, or
     * when the rollback had errors; a receipt already rolled back is a success.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $projectRoot = $this->projectRootOverride ?? (defined('ROOT_PATH') ? ROOT_PATH : getcwd());

        if (!is_dir($projectRoot . '/app')) {
            $io->error('No app/ directory found. Run from the root of a Taphra project.');
            return Command::FAILURE;
        }

        // ── List mode ─────────────────────────────────────────────────────────
        if ($input->getOption('list')) {
            return $this->listReceipts($io, $projectRoot);
        }

        // ── Load receipt ──────────────────────────────────────────────────────
        $id = $input->getArgument('id');
        if ($id !== null && !BuildReceipt::isValidId($id)) {
            $io->error("Invalid receipt ID '{$id}'. Run `ai:rollback --list` to see available receipts.");
            return Command::FAILURE;
        }
        $receipt = $id
            ? BuildReceipt::loadById($projectRoot, $id)
            : BuildReceipt::loadLatest($projectRoot);

        if ($receipt === null) {
            $io->error($id
                ? "Build receipt '{$id}' not found. Run `ai:rollback --list` to see available receipts."
                : 'No build receipts found. Nothing to roll back.'
            );
            return Command::FAILURE;
        }

        if ($receipt->status === BuildReceipt::STATUS_ROLLED_BACK) {
            $io->writeln("  Build {$receipt->id} was already rolled back. Nothing to do.");
            return Command::SUCCESS;
        }

        // ── Show what will be undone ──────────────────────────────────────────
        $io->newLine();
        $io->writeln(sprintf(
            '  <options=bold>Build receipt:</> %s  <fg=gray>%s</>',
            $receipt->id,
            TerminalText::forConsole($receipt->timestamp)
        ));
        $io->writeln('  <fg=yellow>Description:</> ' . TerminalText::forConsole($receipt->description));
        $io->newLine();

        if ($receipt->status === BuildReceipt::STATUS_FAILED || $receipt->status === BuildReceipt::STATUS_IN_PROGRESS) {
            $io->writeln('  <fg=yellow>This session did not finish; undoing what it recorded.</>');
        }

        $toDelete = $receipt->pathsToDelete();
        if (!empty($toDelete)) {
            $io->writeln('  <fg=red>Will delete:</> (' . count($toDelete) . ' files)');
            foreach ($toDelete as $f) {
                $io->writeln('    <fg=red>✗</> ' . TerminalText::forConsole($f));
            }
        }

        if (!empty($receipt->filesOverwritten)) {
            $io->writeln('  <fg=yellow>Will restore:</> (' . count($receipt->filesOverwritten) . ' overwritten files)');
            foreach ($receipt->filesOverwritten as $entry) {
                $io->writeln('    <fg=yellow>↩</> ' . TerminalText::forConsole($entry['path']));
            }
        }

        if (!empty($receipt->filesPatched)) {
            $io->writeln('  <fg=yellow>Will restore:</> (' . count($receipt->filesPatched) . ' patched files)');
            foreach ($receipt->filesPatched as $entry) {
                $io->writeln('    <fg=yellow>↩</> ' . TerminalText::forConsole($entry['path']));
            }
        }

        if (!empty($receipt->migrationsRun)) {
            $io->writeln('  <fg=magenta>Will roll back migrations:</> ' . implode(', ', $receipt->migrationsRun));
        }

        if ($receipt->isEmpty()) {
            $io->writeln('  <fg=gray>Nothing recorded in this receipt; nothing to undo.</>');
            return Command::SUCCESS;
        }

        $io->newLine();

        // ── Confirm ───────────────────────────────────────────────────────────
        if (!$input->getOption('yes') && !$io->confirm('  Proceed with rollback?', false)) {
            $io->writeln('  Cancelled.');
            return Command::SUCCESS;
        }

        // ── Execute rollback ──────────────────────────────────────────────────
        $io->newLine();
        $result = $receipt->rollback($projectRoot, function (string $msg) use ($output): void {
            $output->writeln('  <fg=gray>  → ' . TerminalText::forConsole($msg) . '</>');
        }, (bool) $input->getOption('force'));

        $io->newLine();
        $io->writeln('  ' . str_repeat('─', 56));

        foreach ($result['actions'] as $action) {
            $io->writeln('  <fg=green>✓</> ' . TerminalText::forConsole($action));
        }

        foreach ($result['errors'] as $err) {
            $io->writeln('  <fg=red>✗</> ' . TerminalText::forConsole($err));
        }

        foreach ($result['skipped'] ?? [] as $msg) {
            $io->writeln('  <fg=yellow>!</> ' . TerminalText::forConsole($msg));
        }
        if (!empty($result['skipped'])) {
            $io->writeln('  <fg=gray>Run again with --force to undo those files as well.</>');
        }

        $io->newLine();

        if ($result['ok']) {
            $io->writeln('  <fg=green>Rollback complete.</>');
        } else {
            $io->writeln('  <fg=yellow>Rollback completed with errors (see above).</>');
        }

        $io->writeln('  ' . str_repeat('─', 56));
        $io->newLine();

        return $result['ok'] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Print one line per saved receipt: id, time, description, file counts and status.
     */
    private function listReceipts(SymfonyStyle $io, string $projectRoot): int
    {
        $receipts = BuildReceipt::listAll($projectRoot);

        if (empty($receipts)) {
            $io->writeln('No build receipts found.');
            return Command::SUCCESS;
        }

        $io->newLine();
        $io->writeln('  <options=bold>Saved build sessions:</>');
        $io->newLine();

        foreach ($receipts as $r) {
            $files = count($r->filesCreated) . ' created';
            if ($r->filesOverwritten) {
                $files .= ', ' . count($r->filesOverwritten) . ' overwritten';
            }
            if ($r->filesPatched) {
                $files .= ', ' . count($r->filesPatched) . ' patched';
            }
            $io->writeln(sprintf(
                '  <fg=cyan>%s</>  <fg=gray>%s</>  %s  <fg=gray>(%s; %s)</>',
                $r->id,
                TerminalText::forConsole($r->timestamp),
                TerminalText::forConsole($r->description),
                $files,
                TerminalText::forConsole(str_replace('_', ' ', $r->status))
            ));
        }

        $io->newLine();
        $io->writeln('  <fg=gray>Run <options=bold>php taphra ai:rollback {id}</> to undo a specific session.</>');
        $io->newLine();

        return Command::SUCCESS;
    }
}
