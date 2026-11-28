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

/**
 * `php taphra ai:rollback`
 *
 * Undoes the most recent (or a specific) ai:build session:
 *   - Deletes files that were created
 *   - Restores files that were overwritten or patched
 *   - Rolls back migrations that ran
 *
 * Usage:
 *   php taphra ai:rollback               # undo the latest build
 *   php taphra ai:rollback 20260328143   # undo a specific build by ID
 *   php taphra ai:rollback --list        # list all saved build receipts
 */
#[AsCommand(name: 'ai:rollback')]
class AiRollbackCommand extends Command
{
    protected static $defaultName = 'ai:rollback';

    protected function configure(): void
    {
        $this
            ->setDescription('Undo a previous ai:build session (delete files, restore backups, rollback migrations)')
            ->addArgument('id', InputArgument::OPTIONAL, 'Build receipt ID to roll back (default: latest)')
            ->addOption('list',  'l', InputOption::VALUE_NONE, 'List all saved build receipts')
            ->addOption('yes',   'y', InputOption::VALUE_NONE, 'Skip confirmation prompt');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $projectRoot = defined('ROOT_PATH') ? ROOT_PATH : getcwd();

        if (!is_dir($projectRoot . '/app')) {
            $io->error('No app/ directory found. Run from the root of a Taphra project.');
            return Command::FAILURE;
        }

        // ── List mode ─────────────────────────────────────────────────────────
        if ($input->getOption('list')) {
            return $this->listReceipts($io, $projectRoot);
        }

        // ── Load receipt ──────────────────────────────────────────────────────
        $id      = $input->getArgument('id');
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

        // ── Show what will be undone ──────────────────────────────────────────
        $io->newLine();
        $io->writeln(sprintf(
            '  <options=bold>Build receipt:</> %s  <fg=gray>%s</>',
            $receipt->id,
            $receipt->timestamp
        ));
        $io->writeln('  <fg=yellow>Description:</> ' . $receipt->description);
        $io->newLine();

        if (!empty($receipt->filesCreated)) {
            $io->writeln('  <fg=red>Will delete:</> (' . count($receipt->filesCreated) . ' files)');
            foreach ($receipt->filesCreated as $f) {
                $io->writeln("    <fg=red>✗</> $f");
            }
        }

        if (!empty($receipt->filesOverwritten)) {
            $io->writeln('  <fg=yellow>Will restore:</> (' . count($receipt->filesOverwritten) . ' overwritten files)');
            foreach ($receipt->filesOverwritten as $entry) {
                $io->writeln("    <fg=yellow>↩</> {$entry['path']}");
            }
        }

        if (!empty($receipt->filesPatched)) {
            $io->writeln('  <fg=yellow>Will restore:</> (' . count($receipt->filesPatched) . ' patched files)');
            foreach ($receipt->filesPatched as $entry) {
                $io->writeln("    <fg=yellow>↩</> {$entry['path']}");
            }
        }

        if (!empty($receipt->migrationsRun)) {
            $io->writeln('  <fg=magenta>Will roll back migrations:</> ' . implode(', ', $receipt->migrationsRun));
        }

        if (empty($receipt->filesCreated) && empty($receipt->filesOverwritten)
            && empty($receipt->filesPatched) && empty($receipt->migrationsRun)) {
            $io->writeln('  <fg=gray>Nothing recorded in this receipt — nothing to undo.</>');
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
            $output->writeln("  <fg=gray>  → {$msg}</>");
        });

        $io->newLine();
        $io->writeln('  ' . str_repeat('─', 56));

        foreach ($result['actions'] as $action) {
            $io->writeln("  <fg=green>✓</> $action");
        }

        foreach ($result['errors'] as $err) {
            $io->writeln("  <fg=red>✗</> $err");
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
                '  <fg=cyan>%s</>  <fg=gray>%s</>  %s  <fg=gray>(%s)</>',
                $r->id,
                $r->timestamp,
                $r->description,
                $files
            ));
        }

        $io->newLine();
        $io->writeln('  <fg=gray>Run <options=bold>php taphra ai:rollback {id}</> to undo a specific session.</>');
        $io->newLine();

        return Command::SUCCESS;
    }
}
