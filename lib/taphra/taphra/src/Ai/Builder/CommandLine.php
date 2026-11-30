<?php
namespace Taphra\Ai\Builder;

/**
 * Splits a command string into an argument array without using a shell,
 * and formats an argument array for display.
 *
 * Quoting follows the familiar POSIX rules (single quotes, double quotes,
 * backslash escapes), but shell features are rejected instead of being
 * interpreted: pipes, redirections, command separators, substitutions,
 * variables, globs and line breaks. Commands always run directly, so
 * rejecting these keeps what the user approves equal to what runs.
 */
final class CommandLine
{
    /** Characters that only mean something to a shell. */
    private const SHELL_ONLY = ['|', '&', ';', '<', '>', '`', '$', '(', ')', '*', '?', "\n", "\r"];

    /**
     * @return string[]
     * @throws SandboxViolation when the string uses shell syntax or has unbalanced quotes
     */
    public static function split(string $command): array
    {
        // Terminal control characters (escape sequences, bidi overrides, ...)
        // would let a command look different in the approval prompt than
        // what runs. Line breaks get the shell syntax message below.
        if (!str_contains($command, "\n") && !str_contains($command, "\r")
            && TerminalText::hasControlCharacters(str_replace("\t", ' ', $command))) {
            throw new SandboxViolation('Command contains control characters, which are not allowed.');
        }

        $args  = [];
        $cur   = '';
        $inArg = false;
        $len   = strlen($command);

        for ($i = 0; $i < $len; $i++) {
            $c = $command[$i];

            if ($c === "\0") {
                throw new SandboxViolation('Command contains a NUL byte.');
            }

            if ($c === "'") {
                $end = strpos($command, "'", $i + 1);
                if ($end === false) {
                    throw new SandboxViolation('Command has an unbalanced single quote.');
                }
                $cur  .= substr($command, $i + 1, $end - $i - 1);
                $i     = $end;
                $inArg = true;
                continue;
            }

            if ($c === '"') {
                $closed = false;
                for ($i++; $i < $len; $i++) {
                    $d = $command[$i];
                    if ($d === '\\' && $i + 1 < $len && in_array($command[$i + 1], ['"', '\\', '$', '`'], true)) {
                        $cur .= $command[++$i];
                        continue;
                    }
                    if ($d === '"') {
                        $closed = true;
                        break;
                    }
                    if ($d === '$' || $d === '`') {
                        throw self::shellSyntax($d);
                    }
                    $cur .= $d;
                }
                if (!$closed) {
                    throw new SandboxViolation('Command has an unbalanced double quote.');
                }
                $inArg = true;
                continue;
            }

            if ($c === '\\') {
                if ($i + 1 < $len) {
                    $cur  .= $command[++$i];
                    $inArg = true;
                }
                continue;
            }

            if ($c === ' ' || $c === "\t") {
                if ($inArg) {
                    $args[] = $cur;
                    $cur    = '';
                    $inArg  = false;
                }
                continue;
            }

            if (in_array($c, self::SHELL_ONLY, true) || ($c === '~' && !$inArg)) {
                throw self::shellSyntax($c);
            }

            $cur  .= $c;
            $inArg = true;
        }

        if ($inArg) {
            $args[] = $cur;
        }

        return $args;
    }

    /**
     * Format an argument array so it can be read (and pasted) exactly.
     *
     * @param string[] $argv
     */
    public static function display(array $argv): string
    {
        return implode(' ', array_map(static function (string $arg): string {
            if ($arg !== '' && preg_match('#^[A-Za-z0-9_@%+=:,./-]+$#', $arg)) {
                return $arg;
            }
            return "'" . str_replace("'", "'\\''", TerminalText::clean($arg)) . "'";
        }, $argv));
    }

    /**
     * The error for a shell-only character found in a command, telling the model to run one
     * plain command at a time.
     */
    private static function shellSyntax(string $char): SandboxViolation
    {
        $shown = match ($char) {
            "\n", "\r" => 'a line break',
            default    => "'{$char}'",
        };
        return new SandboxViolation(
            "Shell syntax is not supported (found {$shown}). Commands run directly, without a shell: "
            . 'run one command at a time, with plain arguments, no pipes, redirections, variables or wildcards.'
        );
    }
}
