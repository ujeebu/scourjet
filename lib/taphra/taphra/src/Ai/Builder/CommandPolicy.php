<?php
namespace Taphra\Ai\Builder;

/**
 * Decides whether a command from the builder may run, and how.
 *
 * Three outcomes:
 *
 *   allow    the command is on the allow-list and every argument passed
 *            its check: it runs without asking, except a command that
 *            creates files (see below).
 *   confirm  anything else: it only runs after the user approves the
 *            exact argument list.
 *   block    never runs, in any mode: shells and wrappers that run another
 *            program (env, xargs, nohup, flock, tmux, setarch, sudo, ...),
 *            interpreters and tools that run code or scripts they are given
 *            (php scripts, awk, sed, perl, Rscript, composer exec and
 *            scripts, make, npm, database shells, ...), Windows scripts and
 *            shells (.bat, .cmd, .ps1, cmd.exe, ...), archive tools, network
 *            and privilege tools, git (repository config and hooks can run
 *            commands), find with -exec or -delete, programs inside app/
 *            (written by the model), arguments that name secrets (.env,
 *            .git, Windows short names such as ENV~1), and any argument that
 *            points outside the project, including values glued to short
 *            options such as -C.. or -t/.
 *
 * Program names are compared in lower case without a Windows .exe or .com
 * suffix, so PHP.EXE is php and bash.exe is bash. Each result says whether
 * the program is a known one (Taphra commands and plain file tools such as
 * ls, cat, cp, mv, rm); RunCommandTool refuses unknown programs when it
 * runs unattended (--dontaskforpermissions).
 *
 * The allow-list is deliberately small and exact:
 *
 *   php taphra make:<generator> <Name> [--option[=value]]   (app/ generators only; asked like a file write)
 *   php taphra migrate [--dry-run]
 *   php taphra migration status|state
 *   php taphra route:list [--option[=value]]
 *   php taphra list | php taphra help [command]
 *   ls [-flags] [paths inside the project]
 *   php -l <file inside the project>
 *
 * Every make:* generator creates files, so its result says `writes`, and
 * RunCommandTool runs it only after the same approval as a file write, even
 * when it is allow-listed or configured as allowed.
 *
 * Taphra commands may be written with or without the "php taphra" prefix.
 * Commands never run through a shell; see CommandLine.
 */
final class CommandPolicy
{
    public const ALLOW   = 'allow';
    public const CONFIRM = 'confirm';
    public const BLOCK   = 'block';

    /** make:* generators that only write inside app/. */
    private const APP_GENERATORS = [
        'make:api-resource', 'make:auth', 'make:command', 'make:console', 'make:controller',
        'make:crud', 'make:datastore', 'make:factory', 'make:handler', 'make:helper',
        'make:mcp', 'make:middleware', 'make:migration', 'make:model', 'make:policy',
        'make:prompt', 'make:provider', 'make:seeder', 'make:tool',
    ];

    /** Bare words (without "php taphra") that are read as Taphra commands. */
    private const TAPHRA_BARE = [
        'migrate', 'migration', 'list', 'help', 'optimize', 'setup', 'serve', 'tinker',
    ];

    /** Programs that never run: shells, wrappers, interpreters, network and privilege tools. */
    private const BLOCKED_PROGRAMS = [
        'sh', 'bash', 'zsh', 'dash', 'ksh', 'csh', 'tcsh', 'fish', 'ash', 'busybox',
        'env', 'xargs', 'nohup', 'setsid', 'timeout', 'nice', 'ionice', 'stdbuf', 'time',
        'watch', 'script', 'expect', 'strace', 'ltrace', 'gdb',
        'sudo', 'su', 'doas', 'pkexec', 'runuser', 'chroot',
        'curl', 'wget', 'nc', 'ncat', 'netcat', 'socat', 'telnet', 'ssh', 'scp', 'sftp',
        'rsync', 'ftp', 'tftp',
        'python', 'python2', 'python3', 'perl', 'ruby', 'node', 'nodejs', 'deno', 'bun',
        'lua', 'tclsh', 'osascript', 'powershell', 'pwsh', 'cmd',
        'crontab', 'at', 'batch', 'systemctl', 'service', 'launchctl',
        'chmod', 'chown', 'chgrp', 'dd', 'mount', 'umount',
        'eval', 'exec', 'source', '.', 'kill', 'pkill', 'killall', 'shutdown', 'reboot',
        'docker', 'podman', 'kubectl',
        // Wrappers that run another program.
        'flock', 'tmux', 'screen', 'byobu', 'dtach', 'abduco', 'setarch', 'linux32', 'linux64',
        'unshare', 'nsenter', 'firejail', 'bwrap', 'proot', 'fakeroot', 'taskset', 'chrt',
        'numactl', 'prlimit', 'cpulimit', 'systemd-run', 'start-stop-daemon', 'daemonize',
        'parallel', 'entr', 'run-parts', 'unbuffer', 'sg', 'newgrp', 'runcon', 'catchsegv',
        'valgrind', 'xterm', 'open', 'xdg-open', 'start', 'wsl', 'wine', 'cygstart', 'command',
        'builtin', 'exec-with', 'caffeinate', 'nocache', 'chpst', 'su-exec', 'gosu', 'setpriv',
        // Git: repository config (core.fsmonitor, core.pager, hooks, aliases, drivers) runs commands.
        'git', 'gitk', 'git-upload-pack', 'git-receive-pack', 'hg', 'svn', 'bzr',
        // Windows shells and script hosts.
        'cscript', 'wscript', 'mshta', 'rundll32', 'regsvr32', 'certutil', 'bitsadmin', 'msiexec',
        'forfiles', 'schtasks', 'wmic',
        // More interpreters.
        'r', 'rscript', 'julia', 'ocaml', 'guile', 'racket', 'scheme', 'clisp', 'sbcl', 'elixir',
        'erl', 'escript', 'groovy', 'kotlin', 'scala', 'swift', 'irb', 'erb', 'luajit', 'jshell',
        'wish', 'gnuplot', 'octave', 'matlab', 'tcc', 'gcc', 'cc', 'clang', 'rustc', 'php-fpm',
        // Tools that run code or commands they are given.
        'awk', 'gawk', 'mawk', 'nawk', 'sed', 'gsed', 'ed', 'ex', 'vi', 'vim', 'nvim', 'emacs',
        'perl5', 'php-cgi', 'phpdbg', 'jq', 'yq', 'm4', 'bc', 'dc',
        'make', 'gmake', 'cmake', 'ninja', 'rake', 'gradle', 'mvn', 'ant', 'phing',
        'npm', 'npx', 'yarn', 'pnpm', 'pip', 'pip3', 'pipx', 'gem', 'bundle', 'cargo', 'go', 'java',
        'dotnet', 'sqlite3', 'mysql', 'mariadb', 'psql', 'mongo', 'mongosh',
        // Archive tools: they write wherever their members point.
        'tar', 'gtar', 'bsdtar', 'unzip', 'zip', 'cpio', '7z', '7za', '7zr', 'unrar', 'ar', 'pax',
    ];

    /**
     * Plain file tools that read, list or move files without running what
     * those files hold. Together with Taphra commands these are the "known"
     * programs; anything else is refused when RunCommandTool runs unattended.
     */
    private const KNOWN_PROGRAMS = [
        'ls', 'cat', 'head', 'tail', 'wc', 'grep', 'egrep', 'fgrep', 'diff', 'cmp', 'stat', 'file',
        'mkdir', 'rmdir', 'touch', 'cp', 'mv', 'rm', 'ln', 'sort', 'uniq', 'cut', 'tr', 'basename',
        'dirname', 'pwd', 'echo', 'printf', 'true', 'false', 'tree', 'du', 'realpath', 'readlink',
        'md5sum', 'sha1sum', 'sha256sum', 'find', 'php', 'composer',
    ];

    /** Windows suffixes that run a script file: always blocked. */
    private const SCRIPT_SUFFIXES = ['.bat', '.cmd', '.ps1', '.vbs', '.vbe', '.wsf', '.wsh', '.hta', '.scr', '.msi', '.lnk'];

    /** composer subcommands that do not install packages or run scripts given to them. */
    private const COMPOSER_SAFE = [
        'show', 'info', 'validate', 'diagnose', 'outdated', 'licenses', 'depends', 'why',
        'prohibits', 'why-not', 'check-platform-reqs', 'dump-autoload', 'dumpautoload', 'status', 'audit',
    ];

    /** find actions that run programs or change files. */
    private const FIND_ACTIONS = [
        '-exec', '-execdir', '-ok', '-okdir', '-delete',
        '-fprint', '-fprint0', '-fprintf', '-fls',
    ];

    /** php options that run inline code, start a server or change ini settings. */
    private const PHP_INLINE = ['-r', '-a', '-B', '-R', '-E', '-F', '-S', '-d', '-c', '-z', '-t'];

    private ProjectSandbox $sandbox;

    /** @var string[][] extra allow-listed argument prefixes (each a token list) */
    private array $extraAllowed = [];

    /**
     * @param string[] $extraAllowed  Extra command prefixes that may run without
     *                                asking, for example "php taphra cache:clear".
     *                                They are matched token by token and cannot
     *                                unblock a blocked command.
     */
    public function __construct(ProjectSandbox $sandbox, array $extraAllowed = [])
    {
        $this->sandbox = $sandbox;
        foreach ($extraAllowed as $prefix) {
            try {
                $tokens = CommandLine::split((string) $prefix);
            } catch (SandboxViolation) {
                continue;
            }
            if ($tokens !== []) {
                $this->extraAllowed[] = $tokens;
            }
        }
    }

    /**
     * Classify a command string.
     *
     * @return array{
     *   decision: string,
     *   reason: string,
     *   taphra: bool,
     *   args: string[],
     *   known: bool,
     *   writes: bool,
     * }  For Taphra commands `args` are the CLI arguments without the
     *    "php taphra" prefix; otherwise `args` is the full argument list.
     *    `known` is true for Taphra commands and plain file tools.
     *    `writes` is true for make:* generators, which create files.
     */
    public function classify(string $command): array
    {
        try {
            $argv = CommandLine::split($command);
        } catch (SandboxViolation $e) {
            return $this->result(self::BLOCK, $e->getMessage(), false, []);
        }

        if ($argv === []) {
            return $this->result(self::BLOCK, 'Empty command.', false, []);
        }

        // ── Taphra CLI ───────────────────────────────────────────────────────
        $taphraArgs = $this->taphraArgs($argv);
        if ($taphraArgs !== null) {
            if ($taphraArgs === []) {
                return $this->result(self::BLOCK, 'Missing Taphra command name.', true, []);
            }
            foreach ($taphraArgs as $arg) {
                if ($this->argumentEscapes($arg)) {
                    return $this->result(self::BLOCK, "Argument points outside the project: {$arg}", true, $taphraArgs);
                }
                if ($this->argumentNamesSecret($arg)) {
                    return $this->result(self::BLOCK, "Argument names a file that may hold secrets (.env, .git or a Windows short name): {$arg}", true, $taphraArgs);
                }
            }
            if ($this->matchesExtra(array_merge(['php', 'taphra'], $taphraArgs))) {
                return $this->result(self::ALLOW, 'Configured as allowed.', true, $taphraArgs);
            }
            return $this->classifyTaphra($taphraArgs);
        }

        // ── Other programs ───────────────────────────────────────────────────
        $program = self::programName($argv[0]);

        foreach (self::SCRIPT_SUFFIXES as $suffix) {
            if (str_ends_with(strtolower($argv[0]), $suffix)) {
                return $this->result(self::BLOCK, "'{$argv[0]}' is not allowed: Windows scripts run the code they hold.", false, $argv);
            }
        }
        if ($program === 'git' || $program === 'gitk') {
            return $this->result(self::BLOCK, 'git is not run by the builder: repository config and hooks can run commands. Run git yourself.', false, $argv);
        }
        if ($this->isBlockedProgram($program)) {
            return $this->result(self::BLOCK, "'{$program}' is not allowed: it can run code or another program it is given, reach the network, or write outside the project.", false, $argv);
        }

        foreach (array_slice($argv, 1) as $arg) {
            if ($this->argumentEscapes($arg)) {
                return $this->result(self::BLOCK, "Argument points outside the project: {$arg}", false, $argv);
            }
            if ($this->argumentNamesSecret($arg)) {
                return $this->result(self::BLOCK, "Argument names a file that may hold secrets (.env, .git or a Windows short name): {$arg}", false, $argv);
            }
        }
        if (str_contains($argv[0], '/') && $this->sandbox->pathEscapes($argv[0])) {
            return $this->result(self::BLOCK, "Program is outside the project: {$argv[0]}", false, $argv);
        }
        if (str_contains(str_replace('\\', '/', $argv[0]), '/') && $this->insideWritableDir($argv[0])) {
            return $this->result(self::BLOCK, "Programs inside app/ are not run: they may have been written by the model.", false, $argv);
        }

        if ($program === 'find') {
            foreach ($argv as $arg) {
                if (in_array($arg, self::FIND_ACTIONS, true)) {
                    return $this->result(self::BLOCK, "find {$arg} is not allowed.", false, $argv);
                }
            }
        }

        if ($program === 'php' || preg_match('/^php\d/', $program)) {
            foreach (array_slice($argv, 1) as $arg) {
                foreach (self::PHP_INLINE as $flag) {
                    if ($arg === $flag || (str_starts_with($arg, $flag) && strlen($flag) === 2 && !str_starts_with($arg, '--'))) {
                        return $this->result(self::BLOCK, "php {$flag} is not allowed.", false, $argv);
                    }
                }
            }
            if (count($argv) === 3 && $argv[1] === '-l' && $this->isProjectFile($argv[2])) {
                return $this->result(self::ALLOW, 'Syntax check of a project file.', false, $argv);
            }
            // php running a script runs whatever that file holds.
            if (!(count($argv) === 2 && in_array($argv[1], ['-v', '--version', '-m'], true))) {
                return $this->result(self::BLOCK, 'php may only check syntax (php -l) or run the project CLI (php taphra ...).', false, $argv);
            }
        }

        if ($program === 'composer' || $program === 'composer.phar') {
            $sub = $this->firstNonOption(array_slice($argv, 1));
            if ($sub === null || !in_array(strtolower($sub), self::COMPOSER_SAFE, true)) {
                return $this->result(self::BLOCK, 'composer ' . ($sub ?? '') . ' is not allowed: it can install packages or run scripts.', false, $argv);
            }
        }

        if ($this->matchesExtra($argv)) {
            return $this->result(self::ALLOW, 'Configured as allowed.', false, $argv);
        }

        if ($program === 'ls' && $this->isReadOnlyLs($argv)) {
            return $this->result(self::ALLOW, 'Read-only listing inside the project.', false, $argv);
        }

        return $this->result(self::CONFIRM, 'Not on the allow-list.', false, $argv);
    }

    // ── Taphra commands ───────────────────────────────────────────────────────

    /**
     * Strip a "php taphra" / "taphra" prefix, or recognise a bare Taphra
     * command name. Returns null when the command is not a Taphra command.
     *
     * @param  string[] $argv
     * @return string[]|null
     */
    private function taphraArgs(array $argv): ?array
    {
        $first = $argv[0];

        if (($first === 'php' || $first === PHP_BINARY) && isset($argv[1]) && $this->isCliName($argv[1])) {
            return array_slice($argv, 2);
        }
        if ($this->isCliName($first) && !str_contains($first, '/')) {
            return array_slice($argv, 1);
        }
        if (str_contains($first, ':') || in_array($first, self::TAPHRA_BARE, true)) {
            return $argv;
        }
        return null;
    }

    /**
     * Whether $arg names the project's CLI script (taphra or app/taphra), ignoring leading dots
     * and slashes and Windows separators. The script that runs is always the project's own
     * (see ProjectCli), whatever path the model wrote.
     */
    private function isCliName(string $arg): bool
    {
        $normalised = ltrim(str_replace('\\', '/', $arg), './');
        return in_array($normalised, ProjectCli::CANDIDATES, true);
    }

    /** @param string[] $args */
    private function classifyTaphra(array $args): array
    {
        $name = $args[0];
        $rest = array_slice($args, 1);

        if (in_array($name, self::APP_GENERATORS, true)) {
            foreach ($rest as $arg) {
                if (!$this->isPlainName($arg) && !$this->isSafeOption($arg)) {
                    return $this->result(self::CONFIRM, "Argument needs review: {$arg}", true, $args);
                }
            }
            return $this->result(self::ALLOW, 'Taphra generator writing under app/.', true, $args);
        }

        if (($name === 'migrate' || $name === 'migrate:up') && ($rest === [] || $rest === ['--dry-run'])) {
            return $this->result(self::ALLOW, 'Run pending migrations.', true, $args);
        }

        if ($name === 'migration' && in_array($rest, [['status'], ['state']], true)) {
            return $this->result(self::ALLOW, 'Show migration state.', true, $args);
        }

        if ($name === 'route:list') {
            foreach ($rest as $arg) {
                if (!$this->isSafeOption($arg)) {
                    return $this->result(self::CONFIRM, "Argument needs review: {$arg}", true, $args);
                }
            }
            return $this->result(self::ALLOW, 'List routes.', true, $args);
        }

        if ($name === 'list' && $rest === []) {
            return $this->result(self::ALLOW, 'List commands.', true, $args);
        }

        if ($name === 'help' && (count($rest) === 0 || (count($rest) === 1 && preg_match('/^[a-z][a-z0-9:-]*$/', $rest[0])))) {
            return $this->result(self::ALLOW, 'Show help.', true, $args);
        }

        return $this->result(self::CONFIRM, 'Not on the allow-list.', true, $args);
    }

    /** A class-like or snake_case name: no paths, no dots. */
    private function isPlainName(string $arg): bool
    {
        return (bool) preg_match('/^[A-Za-z][A-Za-z0-9_]{0,99}$/', $arg);
    }

    /** --flag or --option=value with a plain value (no paths). */
    private function isSafeOption(string $arg): bool
    {
        return (bool) preg_match('/^--?[A-Za-z][A-Za-z0-9-]{0,49}(=[A-Za-z0-9_,:-]{0,100})?$/', $arg);
    }

    // ── Other helpers ─────────────────────────────────────────────────────────

    private function isBlockedProgram(string $program): bool
    {
        if (in_array($program, self::BLOCKED_PROGRAMS, true)) {
            return true;
        }
        // Versioned interpreters such as python3.12, perl5.36, ruby3.2, lua5.4
        return (bool) preg_match('/^(python|perl|ruby|lua|node|pip)[0-9.]*$/', $program);
    }

    /** @param string[] $argv */
    private function isReadOnlyLs(array $argv): bool
    {
        foreach (array_slice($argv, 1) as $arg) {
            if (str_starts_with($arg, '-')) {
                if (!preg_match('/^-{1,2}[A-Za-z1][A-Za-z0-9-]*$/', $arg)) {
                    return false;
                }
                continue;
            }
            try {
                $this->sandbox->resolveForRead($arg);
            } catch (SandboxViolation) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether $arg is an existing file inside the project that may be read (not a secret), as
     * php -l needs.
     */
    private function isProjectFile(string $arg): bool
    {
        try {
            [, $abs] = $this->sandbox->resolveForRead($arg);
        } catch (SandboxViolation) {
            return false;
        }
        return is_file($abs);
    }

    /**
     * True when an argument, or the value of --option=value, or a value glued
     * to a short option (-C.., -t/tmp), points outside the project.
     */
    private function argumentEscapes(string $arg): bool
    {
        if ($this->sandbox->pathEscapes($this->optionValue($arg))) {
            return true;
        }
        if (strlen($arg) > 2 && $arg[0] === '-' && $arg[1] !== '-') {
            $glued = substr($arg, 2);
            if (str_starts_with($glued, '=')) {
                $glued = substr($glued, 1);
            }
            return $this->sandbox->pathEscapes($glued);
        }
        return false;
    }

    /** True when a program path lies under the model-writable app/ directory. */
    private function insideWritableDir(string $program): bool
    {
        $p    = str_replace('\\', '/', $program);
        $root = $this->sandbox->root();
        $abs  = str_starts_with($p, '/') ? $p : $root . '/' . $p;

        $real    = realpath($abs);
        $appReal = realpath($root . DIRECTORY_SEPARATOR . ProjectSandbox::WRITABLE_DIR);
        if ($real !== false && $appReal !== false && ProjectSandbox::isInside($real, $appReal)) {
            return true;
        }

        $rel = str_starts_with($p, '/') ? $this->sandbox->relative($abs) : $p;
        try {
            $rel = $this->sandbox->normalise($rel);
        } catch (SandboxViolation) {
            return true;
        }
        return ProjectSandbox::canonical(explode('/', $rel)[0]) === ProjectSandbox::WRITABLE_DIR;
    }

    /** @param string[] $args */
    private function firstNonOption(array $args): ?string
    {
        foreach ($args as $arg) {
            if (!str_starts_with($arg, '-')) {
                return $arg;
            }
        }
        return null;
    }

    /** Program name in lower case, without directories or a Windows .exe/.com suffix. */
    public static function programName(string $program): string
    {
        $name = strtolower(basename(str_replace('\\', '/', $program)));
        return (string) preg_replace('/\.(exe|com)$/', '', $name);
    }

    /** Secret names in the argument, its --option=value, or a value glued to a short option. */
    private function argumentNamesSecret(string $arg): bool
    {
        $values = [$arg, $this->optionValue($arg)];
        if (strlen($arg) > 2 && $arg[0] === '-' && $arg[1] !== '-') {
            $values[] = ltrim(substr($arg, 2), '=');
        }
        foreach ($values as $value) {
            if ($value !== '' && $this->sandbox->argumentNamesSecret($value)) {
                return true;
            }
        }
        return false;
    }

    /** The value part of --option=value, or the argument itself. */
    private function optionValue(string $arg): string
    {
        if (str_starts_with($arg, '-')) {
            $eq = strpos($arg, '=');
            return $eq === false ? '' : substr($arg, $eq + 1);
        }
        return $arg;
    }

    /** @param string[] $argv */
    private function matchesExtra(array $argv): bool
    {
        foreach ($this->extraAllowed as $prefix) {
            if (array_slice($argv, 0, count($prefix)) === $prefix) {
                return true;
            }
        }
        return false;
    }

    /** @param string[] $args */
    private function result(string $decision, string $reason, bool $taphra, array $args): array
    {
        $known  = $taphra || ($args !== [] && in_array(self::programName($args[0]), self::KNOWN_PROGRAMS, true));
        $writes = $taphra && $args !== [] && str_starts_with($args[0], 'make:');
        return ['decision' => $decision, 'reason' => $reason, 'taphra' => $taphra, 'args' => $args, 'known' => $known, 'writes' => $writes];
    }
}
