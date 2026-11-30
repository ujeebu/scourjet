<?php
namespace Taphra\Ai\Builder;

/**
 * The approval callback ConsoleApprover hands to run_command.
 *
 * It is called like any fn(string $message): bool, and also says whether
 * approvals are given without a person looking (--dontaskforpermissions),
 * so RunCommandTool can refuse unknown programs in that mode. It carries
 * the file-write approval too, which run_command asks before a command
 * that creates files (make:* generators).
 */
final class CommandApproval
{
    /**
     * @param callable(string):bool      $ask       Asked before a command
     * @param callable(string):bool|null $askWrite  Asked before a command that creates files;
     *                                              null asks $ask instead
     */
    public function __construct(
        private $ask,
        private readonly bool $unattended,
        private $askWrite = null
    ) {}

    /**
     * Ask for approval of what $message describes.
     */
    public function __invoke(string $message): bool
    {
        return (bool) ($this->ask)($message);
    }

    /**
     * Whether approvals are given without a person looking (--dontaskforpermissions).
     */
    public function unattended(): bool
    {
        return $this->unattended;
    }

    /**
     * The approval asked before a command that creates files: the file-write approval when
     * there is one, else this command approval.
     *
     * @return callable(string):bool
     */
    public function forWrites(): callable
    {
        return $this->askWrite ?? $this;
    }
}
