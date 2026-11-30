<?php
namespace Taphra\Ai\Builder\Tools;

use Symfony\Component\Process\Process;
use Taphra\Ai\AiTool;
use Taphra\Ai\Builder\BuildReceipt;
use Taphra\Ai\Builder\CommandApproval;
use Taphra\Ai\Builder\CommandLine;
use Taphra\Ai\Builder\CommandPolicy;
use Taphra\Ai\Builder\ProjectCli;
use Taphra\Ai\Builder\ProjectSandbox;

/**
 * Runs a command for the AI builder, inside the project, without a shell.
 *
 * Every command string is split into an argument array (see CommandLine)
 * and classified by CommandPolicy:
 *
 *   allow    a small, argument-checked allow-list (Taphra generators that
 *            write under app/, migrate, route:list, read-only ls, php -l)
 *            runs without the command approval, until create_file or
 *            update_file has written a file in the session: from then on
 *            every command asks, because it may run the code that was
 *            written. Generators still need the file-write approval below;
 *   confirm  everything else runs only after $confirmFn approves the exact
 *            argument list, which is shown to the user;
 *   block    shells, interpreters running inline code, network and
 *            privilege tools, find -exec, and arguments that point outside
 *            the project never run.
 *
 * make:* generators create files, so they also need the file-write
 * approval ($writeConfirmFn), allow-listed or not: a refused approval runs
 * nothing, so nothing is written. Which files a generator creates is up to
 * the generator, so the prompt cannot list them; the result lists the files
 * it created under app/.
 *
 * Taphra commands run through the project's own CLI script (`taphra` at
 * the project root, or `app/taphra`) with PHP_BINARY. Other programs run
 * with the project root as working directory. Every command has a timeout.
 *
 * When a BuildReceipt is attached, files a command creates under app/ and
 * migrations it runs are recorded, so ai:rollback can undo them.
 */
class RunCommandTool extends AiTool
{
    /** Default timeout in seconds. */
    public const DEFAULT_TIMEOUT = 120;

    /** Output kept for the model, in bytes. */
    private const MAX_OUTPUT = 20000;

    private string         $projectRoot;
    private ProjectSandbox $sandbox;
    private CommandPolicy  $policy;
    /** @var callable|null */
    private $confirmFn;
    /** @var callable|null */
    private $writeConfirmFn;
    private float          $timeout;
    private ?BuildReceipt  $receipt = null;
    private bool           $unattended = false;

    /**
     * @param string        $projectRoot   Absolute path to the project.
     * @param callable|null $confirmFn     fn(string $message): bool. Asked before any command
     *                                     that is not on the allow-list. Null denies them all.
     * @param string[]      $extraSafe     Extra command prefixes that may run without asking
     *                                     (matched token by token; cannot unblock a blocked command).
     * @param string[]      $extraConfirm  Kept for backward compatibility. Every command that is
     *                                     not allow-listed already needs confirmation.
     * @param float         $timeout       Seconds before a command is stopped.
     * @param callable|null $writeConfirmFn fn(string $message): bool. Asked before a command
     *                                     that creates files (make:* generators), like a file
     *                                     write. Null: the file-write approval of a
     *                                     CommandApproval $confirmFn, else $confirmFn itself.
     */
    public function __construct(
        string    $projectRoot,
        ?callable $confirmFn    = null,
        array     $extraSafe    = [],
        array     $extraConfirm = [],
        float     $timeout      = self::DEFAULT_TIMEOUT,
        ?callable $writeConfirmFn = null
    ) {
        $this->sandbox        = new ProjectSandbox($projectRoot);
        $this->projectRoot    = $this->sandbox->root();
        $this->policy         = new CommandPolicy($this->sandbox, $extraSafe);
        $this->confirmFn      = $confirmFn;
        $this->timeout        = $timeout;
        $this->writeConfirmFn = $writeConfirmFn;
    }

    /**
     * Unattended mode (--dontaskforpermissions): approvals come back yes
     * without a person looking, so commands that are not known programs
     * (Taphra commands and plain file tools, see CommandPolicy) are refused
     * instead of being offered for approval.
     */
    public function unattended(bool $on = true): void
    {
        $this->unattended = $on;
    }

    /**
     * Record files and migrations created by commands in this receipt.
     */
    public function trackWith(?BuildReceipt $receipt): void
    {
        $this->receipt = $receipt;
    }

    /**
     * The tool name the model calls: run_command.
     */
    public function name(): string { return 'run_command'; }

    /**
     * What the model is told the tool does and which commands run without approval.
     */
    public function description(): string
    {
        return 'Run one command inside the project, without a shell. '
             . 'Taphra commands: give the command name, for example "migrate", "route:list" or '
             . '"make:controller Post". Other programs: give the full command, for example "ls app/Controllers". '
             . 'migrate, route:list, ls and php -l run straight away; generators (make:*) create files, '
             . 'so the user approves them like a file write; anything else needs the user\'s approval. '
             . 'Pipes, redirections, variables, wildcards, shells and network tools are not available.';
    }

    /**
     * Takes one command string, without the "php taphra" prefix for Taphra commands.
     */
    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'command' => [
                    'type'        => 'string',
                    'description' => 'The command to run. For Taphra commands omit the "php taphra" prefix (e.g. "migrate"). '
                                   . 'For other programs use the full command (e.g. "ls app/Controllers").',
                ],
            ],
            'required' => ['command'],
        ];
    }

    /**
     * Classify the command, ask for approval when the policy (or a file written earlier in the
     * session) requires it, ask the file-write approval before a make:* generator, and run it
     * without a shell. A blocked or refused command, a missing project CLI script and a command
     * that cannot start come back as ['error' => ...]. A run gives the command, exit_code (null
     * after a timeout), output (stdout then stderr, cut to 20000 bytes) and duration, plus
     * files_created (new files under app/) for a generator.
     *
     * @return array<string, mixed>
     */
    public function execute(array $params): mixed
    {
        $raw = trim((string) ($params['command'] ?? ''));
        $c   = $this->policy->classify($raw);

        if ($c['decision'] === CommandPolicy::BLOCK) {
            return ['error' => 'Command is not allowed: ' . $c['reason']];
        }
        $unattended = $this->unattended
            || ($this->confirmFn instanceof CommandApproval && $this->confirmFn->unattended());
        if ($unattended && $c['decision'] === CommandPolicy::CONFIRM && !$c['known']) {
            return ['error' => 'Command is not allowed: ' . CommandPolicy::programName($c['args'][0] ?? '')
                . ' is not a known program, and unknown programs never run without asking (--dontaskforpermissions).'];
        }

        // ── Build the argument array ─────────────────────────────────────────
        if ($c['taphra']) {
            $cli = ProjectCli::command($this->projectRoot, $c['args']);
            if ($cli === null) {
                return ['error' => 'Could not find the project CLI script (looked for '
                    . implode(' and ', ProjectCli::CANDIDATES) . ').'];
            }
            $argv = $cli['argv'];
            $cwd  = $cli['cwd'];
        } else {
            $argv = $c['args'];
            $cwd  = $this->projectRoot;
        }

        $display = CommandLine::display($argv);

        // Once the model has written files, even allow-listed commands may run
        // that code (migrate loads migrations, every Taphra command loads the
        // app), so from then on every command asks.
        $afterWrites = $c['decision'] === CommandPolicy::ALLOW && $this->receipt?->modelWroteFiles === true;

        // ── Confirmation for anything outside the allow-list ─────────────────
        if ($c['decision'] === CommandPolicy::CONFIRM || $afterWrites) {
            $message = ($afterWrites
                    ? "Run a command (files were written in this session, so it may run code from them):\n"
                    : "Run a command that is not on the allow-list:\n")
                     . "  {$display}\n"
                     . '  in ' . $cwd;
            if ($this->confirmFn === null || !($this->confirmFn)($message)) {
                return ['error' => "Command needs the user's approval and was not approved: {$display}"];
            }
        }

        // ── Generators create files: the same approval as a file write ───────
        if ($c['writes']) {
            $message = "Create files with a Taphra generator: {$display}\n"
                     . '  in ' . $cwd . "\n"
                     . '  The generator decides which files it creates under app/; they are listed after it runs.';
            $approve = $this->writeApproval();
            if ($approve === null || !$approve($message)) {
                return ['error' => "Creating files needs the user's approval and was not approved: {$display}"];
            }
        }

        // ── Run (argument array: no shell) ───────────────────────────────────
        $tracked = $this->receipt !== null || $c['writes'];
        $before  = $tracked ? $this->snapshotApp() : [];
        $start   = microtime(true);

        $process = new Process($argv, $cwd, null, null, $this->timeout);
        $timedOut = false;
        try {
            $process->run();
        } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException) {
            $timedOut = true;
        } catch (\Throwable $e) {
            return ['error' => 'Command could not start: ' . $e->getMessage(), 'command' => $display];
        }

        $duration = round(microtime(true) - $start, 2);

        $created = $tracked ? array_keys(array_diff_key($this->snapshotApp(), $before)) : [];
        if ($this->receipt !== null) {
            $this->recordCommandEffects($created);
        }

        $output = trim($process->getOutput() . "\n" . $process->getErrorOutput());
        if (strlen($output) > self::MAX_OUTPUT) {
            $output = substr($output, 0, self::MAX_OUTPUT) . "\n[output truncated]";
        }

        $result = [
            'command'   => $display,
            'exit_code' => $timedOut ? null : $process->getExitCode(),
            'output'    => $output,
            'duration'  => $duration . 's',
        ];
        if ($c['writes']) {
            sort($created);
            $result['files_created'] = $created;
        }
        if ($timedOut) {
            $result['error'] = "Command stopped after {$this->timeout} seconds.";
        }
        return $result;
    }

    /**
     * The approval asked before a command that creates files: $writeConfirmFn, else the
     * file-write approval of a CommandApproval $confirmFn, else $confirmFn. Null refuses.
     */
    private function writeApproval(): ?callable
    {
        if ($this->writeConfirmFn !== null) {
            return $this->writeConfirmFn;
        }
        if ($this->confirmFn instanceof CommandApproval) {
            return $this->confirmFn->forWrites();
        }
        return $this->confirmFn;
    }

    // ── Receipt tracking ─────────────────────────────────────────────────────

    /** @return array<string,bool> relative paths of files under app/ */
    private function snapshotApp(): array
    {
        $app = $this->projectRoot . DIRECTORY_SEPARATOR . ProjectSandbox::WRITABLE_DIR;
        if (!is_dir($app)) {
            return [];
        }

        $files = [];
        $iter  = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($app, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iter as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && !$file->isLink()) {
                $rel = $this->sandbox->relative($file->getPathname());
                if (!str_starts_with($rel, 'app/tmp/')) {
                    $files[$rel] = true;
                }
            }
        }
        return $files;
    }

    /** @param string[] $created relative paths of the files the command created under app/ */
    private function recordCommandEffects(array $created): void
    {
        foreach ($created as $rel) {
            $this->receipt->recordCreatedByCommand($rel, $this->projectRoot . DIRECTORY_SEPARATOR . $rel);
        }
        $this->receipt->refreshMigrations($this->projectRoot);
    }
}
