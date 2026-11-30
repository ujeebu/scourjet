<?php
namespace Taphra\Ai\Builder;

use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Asks the user before the AI builder writes a file or runs a command.
 *
 * Each question shows exactly what will happen: a new file in full, every
 * changed line of an overwrite or patch, or the exact command. Everything
 * shown goes through TerminalText::clean(), so model-written text cannot
 * move the cursor, erase or hide lines, or reorder characters. Long texts
 * are shown page by page; the question comes only after the last page.
 * The answers are:
 *
 *   y  yes, this one
 *   n  no (the default)
 *   a  yes to all of this kind (file changes, or commands) for the rest
 *      of the session
 *
 * Without an interactive terminal every question is answered no.
 *
 * With $autoApprove (the --dontaskforpermissions option) nothing is asked,
 * and every command outside the allow-list prints a warning before it runs.
 * Blocked commands stay blocked in every mode (see CommandPolicy).
 */
final class ConsoleApprover
{
    public const KIND_WRITE   = 'write';
    public const KIND_COMMAND = 'command';

    /** Lines shown per page before asking to continue. */
    public const PAGE_LINES = 40;

    /** @var array<string,bool> */
    private array $approveAll = [self::KIND_WRITE => false, self::KIND_COMMAND => false];

    /**
     * @param bool $autoApprove  Approve everything without asking (--dontaskforpermissions).
     * @param bool $interactive  False when there is no terminal to ask (answers are no).
     * @param int  $pageLines    Lines per page in long prompts.
     */
    public function __construct(
        private SymfonyStyle $io,
        private bool $autoApprove = false,
        private bool $interactive = true,
        private int $pageLines = self::PAGE_LINES
    ) {
        $this->pageLines = max(5, $pageLines);
    }

    /** @return callable(string):bool */
    public function forWrites(): callable
    {
        return fn(string $message): bool => $this->ask(self::KIND_WRITE, $message);
    }

    /** @return callable(string):bool */
    /**
     * Approval for run_command. In --dontaskforpermissions mode it tells the
     * tool so, and unknown programs are refused instead of auto-approved.
     * Commands that create files (make:* generators) are asked as file
     * changes, so the answers given to file writes apply to them.
     */
    public function forCommands(): CommandApproval
    {
        return new CommandApproval(
            fn(string $message): bool => $this->ask(self::KIND_COMMAND, $message),
            $this->autoApprove,
            fn(string $message): bool => $this->ask(self::KIND_WRITE, $message)
        );
    }

    /** Print the warning shown once when --dontaskforpermissions is used. */
    public function warnAutoApprove(): void
    {
        if (!$this->autoApprove) {
            return;
        }
        foreach (self::autoApproveWarning() as $i => $line) {
            $this->io->writeln($i === 0 ? "  <fg=red;options=bold>{$line}</>" : "  <fg=red>{$line}</>");
        }
        $this->io->newLine();
    }

    /** @return string[] what --dontaskforpermissions allows, in plain words */
    public static function autoApproveWarning(): array
    {
        return [
            'WARNING: --dontaskforpermissions is on.',
            'Every file change is applied without asking. Taphra commands and plain file tools (ls, cat, cp, mv, rm,',
            'mkdir, grep, ...) run without asking, including commands that run the code the builder just wrote',
            '(migrate, route:list, make:*). Any other program is refused.',
            'Always blocked: shells and wrappers that run another program (sh, bash, env, xargs, nohup, flock, tmux,',
            'sudo, ...), interpreters and tools that run code they are given (php scripts, awk, sed, perl, python, node,',
            'Rscript, composer exec and scripts, make, npm, ...), git, archive tools (tar, unzip, ...), network and',
            'privilege tools, files that may hold secrets (.env, .git), and paths outside the project.',
            'Use this only in a throwaway copy of your project.',
        ];
    }

    /**
     * Show $message (its first line as the title, the rest page by page) and return whether the
     * user approves. $kind is KIND_WRITE or KIND_COMMAND, so "a" approves the rest of that kind
     * only. With auto-approve the answer is yes at once (commands are printed as a warning);
     * without an interactive terminal it is no.
     */
    public function ask(string $kind, string $message): bool
    {
        $lines = array_map([TerminalText::class, 'forConsole'], explode("\n", TerminalText::clean($message)));
        $title = $lines[0];
        $body  = array_slice($lines, 1);

        if ($this->autoApprove) {
            if ($kind === self::KIND_COMMAND) {
                $this->io->writeln('  <fg=red;options=bold>WARNING</> <fg=red>running without asking (--dontaskforpermissions):</>');
                $this->io->writeln('  ' . $title);
                foreach ($body as $line) {
                    $this->io->writeln('  ' . $line);
                }
            }
            return true;
        }

        if ($this->approveAll[$kind]) {
            $this->io->writeln("  <fg=gray>approved for this session:</> {$title}");
            return true;
        }

        $this->io->newLine();
        $this->io->writeln("  <fg=yellow>Confirm:</> {$title}");

        if (!$this->interactive) {
            $this->showLines(array_slice($body, 0, $this->pageLines));
            if (count($body) > $this->pageLines) {
                $this->io->writeln('    <fg=gray>(' . (count($body) - $this->pageLines) . ' more lines not shown)</>');
            }
            $this->io->writeln('  <fg=yellow>Not approved (no interactive terminal).</>');
            return false;
        }

        // Page through everything before asking.
        $total = count($body);
        for ($offset = 0; $offset < $total; $offset += $this->pageLines) {
            $this->showLines(array_slice($body, $offset, $this->pageLines));
            $shown = min($offset + $this->pageLines, $total);
            if ($shown >= $total) {
                break;
            }
            $more = strtolower(trim((string) $this->io->ask(
                "  Shown {$shown} of {$total} lines. [Enter] next page, [r] the rest, [n] refuse",
                ''
            )));
            if ($more === 'n' || $more === 'no') {
                return false;
            }
            if ($more === 'r') {
                $this->showLines(array_slice($body, $shown));
                break;
            }
        }

        $all    = $kind === self::KIND_WRITE ? 'all file changes' : 'all commands';
        $answer = $this->io->ask("  Apply? [y]es, [n]o, [a] yes to {$all} this session", 'n');
        $answer = strtolower(trim((string) $answer));

        if ($answer === 'a' || $answer === 'all') {
            $this->approveAll[$kind] = true;
            return true;
        }
        return $answer === 'y' || $answer === 'yes';
    }

    /** @param string[] $lines already cleaned and escaped */
    private function showLines(array $lines): void
    {
        foreach ($lines as $line) {
            $this->io->writeln('    <fg=gray>' . $line . '</>');
        }
    }
}
