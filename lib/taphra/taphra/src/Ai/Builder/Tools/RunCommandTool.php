<?php
namespace Taphra\Ai\Builder\Tools;

use Taphra\Ai\AiTool;
use Symfony\Component\Process\Process;

/**
 * Runs shell commands within the project directory.
 *
 * Commands are divided into three categories:
 *
 *   SAFE    — always run without asking (read-only / versioning / Taphra commands)
 *   CONFIRM — need user approval unless --dontaskforpermissions is set
 *   BLOCKED — never allowed
 *
 * File-system commands (ls, cat, rm, mv, cp, find, grep, …) must resolve
 * their target paths within the project root.
 *
 * Constructor accepts:
 *   $projectRoot   — absolute path to the Taphra project
 *   $confirmFn     — callable(string $message): bool  — ask user to confirm
 *                    pass null to auto-deny all CONFIRM commands
 *   $extraSafe     — additional safe command prefixes (configurable via ai.yml etc.)
 *   $extraConfirm  — additional confirm command prefixes
 */
class RunCommandTool extends AiTool
{
    private string   $projectRoot;
    private          $confirmFn;
    private array    $extraSafe;
    private array    $extraConfirm;

    // ── Taphra CLI safe commands ────────────────────────────────────────────
    private const WEBALGO_SAFE = [
        'migrate',
        'route:list',
        'route:openapi',
        'optimize',
        'optimize:clear',
        'cache:clear',
        'make:',           // all make:* generators
        'db:seed',
        'launch',
        'tinker',
        'list',
        'help',
        'queue:work',
        'mcp:serve',
        'schedule:run',
    ];

    // ── Shell safe commands (read-only / meta) ───────────────────────────────
    private const SHELL_SAFE = [
        // Filesystem inspection (paths checked against project root)
        'ls',
        'cat',
        'find',
        'grep',
        'head',
        'tail',
        'wc',
        'diff',
        'stat',
        // PHP
        'php -l',          // lint only
        'php --version',
        // Composer
        'composer dump-autoload',
        'composer install',
        'composer update',
        'composer show',
        'composer require',
        'composer remove',
        'composer validate',
        'composer check-platform-reqs',
        // Git (read-only)
        'git status',
        'git log',
        'git diff',
        'git branch',
        'git show',
        'git fetch',
        'git remote',
        'git stash list',
        'git tag',
        // Git (write — safe enough, no destructive data loss)
        'git add',
        'git commit',
        'git stash',
        'git stash pop',
        'git stash apply',
        'git pull',
        'git push',
        // SVN
        'svn status',
        'svn log',
        'svn diff',
        'svn info',
        'svn update',
        'svn add',
        'svn commit',
        'svn revert',
        'svn list',
    ];

    // ── Commands that need confirmation ─────────────────────────────────────
    private const SHELL_CONFIRM = [
        // Destructive filesystem
        'rm',
        'rmdir',
        'mv',
        'cp',
        // Migrations — destructive DB changes
        'migrate:rollback',
        'migrate:reset',
        'migrate:fresh',
        'db:wipe',
        // Git destructive
        'git checkout',
        'git reset',
        'git clean',
        'git rm',
        'git rebase',
        'git merge',
        // SVN destructive
        'svn delete',
        'svn merge',
    ];

    // ── Always blocked — never allowed ───────────────────────────────────────
    private const BLOCKED = [
        'curl',
        'wget',
        'ssh',
        'scp',
        'rsync',
        'nc',
        'ncat',
        'netcat',
        'telnet',
        'chmod',
        'chown',
        'sudo',
        'su ',
        'passwd',
        'crontab',
        'at ',
        'bash',
        'sh ',
        '/bin/sh',
        '/bin/bash',
        'eval',
        'exec',
        'python',
        'ruby',
        'node',
        'perl',
        'pip',
        'npm',
        'yarn',
        'apt',
        'yum',
        'brew',
        'docker',
        'kubectl',
        'terraform',
    ];

    // ── Commands that operate on file-system paths (need root containment) ──
    private const PATH_COMMANDS = [
        'ls', 'cat', 'find', 'grep', 'head', 'tail', 'wc', 'diff', 'stat',
        'rm', 'rmdir', 'mv', 'cp',
    ];

    public function __construct(
        string   $projectRoot,
        ?callable $confirmFn    = null,
        array    $extraSafe    = [],
        array    $extraConfirm = []
    ) {
        $this->projectRoot  = rtrim(realpath($projectRoot) ?: $projectRoot, '/\\');
        $this->confirmFn    = $confirmFn;
        $this->extraSafe    = $extraSafe;
        $this->extraConfirm = $extraConfirm;
    }

    public function name(): string { return 'run_command'; }

    public function description(): string
    {
        return 'Run a shell command or php taphra command within the project directory. '
             . 'Safe commands run immediately; destructive commands require confirmation. '
             . 'File operations are restricted to the project folder.';
    }

    public function inputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'command' => [
                    'type'        => 'string',
                    'description' => 'The command to run. For Taphra commands omit the "php taphra" prefix (e.g. "migrate"). '
                                   . 'For shell commands use the full command (e.g. "ls app/Controllers", "git status").',
                ],
            ],
            'required' => ['command'],
        ];
    }

    public function execute(array $params): mixed
    {
        $raw = trim($params['command']);

        // ── Classify ─────────────────────────────────────────────────────────
        [$category, $normalized] = $this->classify($raw);

        if ($category === 'blocked') {
            return ['error' => "Command is not allowed for security reasons: $normalized"];
        }

        // ── Confirmation for destructive commands ─────────────────────────────
        if ($category === 'confirm') {
            if ($this->confirmFn === null || !($this->confirmFn)("Run: $normalized")) {
                return ['error' => "Command requires confirmation and was denied: $normalized"];
            }
        }

        // ── Path containment for filesystem commands ─────────────────────────
        $pathError = $this->checkPathContainment($normalized);
        if ($pathError !== null) {
            return ['error' => $pathError];
        }

        // ── Build process ─────────────────────────────────────────────────────
        $cmd   = $this->buildCmd($normalized);
        $start = microtime(true);

        $process = new Process($cmd, $this->projectRoot, null, null, 120);
        $process->run();

        $duration = round(microtime(true) - $start, 2);

        return [
            'command'   => $normalized,
            'exit_code' => $process->getExitCode(),
            'output'    => trim($process->getOutput() . "\n" . $process->getErrorOutput()),
            'duration'  => $duration . 's',
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Returns [category, normalizedCommand]
     * category: 'safe' | 'confirm' | 'blocked'
     */
    private function classify(string $raw): array
    {
        // Normalise "php taphra <cmd>" → "<cmd>" for matching
        $cmd = preg_replace('/^php\s+taphra\s+/', '', $raw);

        // Check BLOCKED first (highest priority)
        foreach (self::BLOCKED as $b) {
            if ($cmd === $b || str_starts_with($cmd, $b . ' ') || str_starts_with($cmd, $b . '/')) {
                return ['blocked', $cmd];
            }
        }

        // Check user-supplied extra-blocked (empty by default)
        // Extra-safe (configurable)
        foreach ($this->extraSafe as $prefix) {
            if ($this->matchesPrefix($cmd, $prefix)) {
                return ['safe', $cmd];
            }
        }

        // Extra-confirm (configurable)
        foreach ($this->extraConfirm as $prefix) {
            if ($this->matchesPrefix($cmd, $prefix)) {
                return ['confirm', $cmd];
            }
        }

        // Taphra safe
        foreach (self::WEBALGO_SAFE as $prefix) {
            if ($this->matchesPrefix($cmd, $prefix)) {
                return ['safe', $cmd];
            }
        }

        // CONFIRM before SAFE (more-specific destructive overrides safe read prefix)
        foreach (self::SHELL_CONFIRM as $prefix) {
            if ($this->matchesPrefix($cmd, $prefix)) {
                return ['confirm', $cmd];
            }
        }

        // Shell safe
        foreach (self::SHELL_SAFE as $prefix) {
            if ($this->matchesPrefix($cmd, $prefix)) {
                return ['safe', $cmd];
            }
        }

        return ['blocked', $cmd];
    }

    private function matchesPrefix(string $cmd, string $prefix): bool
    {
        return $cmd === $prefix
            || str_starts_with($cmd, $prefix . ' ')
            || str_starts_with($cmd, $prefix . ':');
    }

    /**
     * For PATH_COMMANDS, ensure every non-flag argument resolves within project root.
     */
    private function checkPathContainment(string $cmd): ?string
    {
        $parts = $this->splitCommand($cmd);
        if (empty($parts)) {
            return null;
        }

        $binary = basename($parts[0]);
        if (!in_array($binary, self::PATH_COMMANDS, true)) {
            return null;
        }

        foreach (array_slice($parts, 1) as $arg) {
            // Skip flags
            if (str_starts_with($arg, '-')) {
                continue;
            }

            // Resolve relative to project root
            $abs = str_starts_with($arg, '/')
                ? $arg
                : $this->projectRoot . '/' . $arg;

            $real = realpath($abs) ?: $abs;

            if (!str_starts_with($real, $this->projectRoot)) {
                return "Path '$arg' is outside the project root. File operations are restricted to the project folder.";
            }
        }

        return null;
    }

    /**
     * Build the Process command array.
     * Taphra commands get "php /path/to/taphra" prepended.
     * Shell commands are split and passed directly.
     */
    private function buildCmd(string $cmd): array
    {
        // Is it a Taphra command? (no slash, not a known shell binary)
        $isWebalgo = $this->isWebalgoCommand($cmd);

        if ($isWebalgo) {
            $taphra = $this->projectRoot . DIRECTORY_SEPARATOR . 'taphra';
            $binary  = file_exists($taphra) ? [PHP_BINARY, $taphra] : ['php', 'taphra'];
            return array_merge($binary, $this->splitCommand($cmd));
        }

        return $this->splitCommand($cmd);
    }

    private function isWebalgoCommand(string $cmd): bool
    {
        $parts  = $this->splitCommand($cmd);
        $binary = $parts[0] ?? '';

        // If the first token looks like a known shell binary, it's a shell command
        $shellBinaries = [
            'ls', 'cat', 'find', 'grep', 'head', 'tail', 'wc', 'diff', 'stat',
            'rm', 'rmdir', 'mv', 'cp', 'php', 'composer', 'git', 'svn',
        ];

        return !in_array($binary, $shellBinaries, true)
            && !str_contains($binary, '/');
    }

    /** Naive shell-word split (handles simple quoted strings) */
    private function splitCommand(string $cmd): array
    {
        preg_match_all('/\'[^\']*\'|"[^"]*"|\S+/', $cmd, $m);
        return array_map(
            fn($t) => trim($t, '"\''),
            $m[0]
        );
    }
}
