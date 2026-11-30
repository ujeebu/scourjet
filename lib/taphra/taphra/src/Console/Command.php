<?php
namespace Taphra\Console;

use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Base command for app-level commands dropped in app/Console/.
 *
 * Subclasses override configure() and handle() instead of execute().
 */
abstract class Command extends SymfonyCommand
{
    /** @var InputInterface */
    protected $input;

    /** @var OutputInterface */
    protected $output;

    /**
     * Keep the input and output for the helper methods, then run handle().
     * Final: subclasses put their logic in handle().
     */
    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->input  = $input;
        $this->output = $output;
        return (int) $this->handle();
    }

    /**
     * Command logic. Return 0 for success, non-zero for failure.
     */
    abstract protected function handle(): int;

    /**
     * Write a line as is (console tags such as <info> still apply).
     */
    protected function line(string $text): void
    {
        $this->output->writeln($text);
    }

    /**
     * Write a line in the info style (green by default).
     */
    protected function info(string $text): void
    {
        $this->output->writeln("<info>$text</info>");
    }

    /**
     * Write a line in the comment style (yellow by default).
     */
    protected function comment(string $text): void
    {
        $this->output->writeln("<comment>$text</comment>");
    }

    /**
     * Write a line in the error style, to the normal output (not stderr).
     */
    protected function error(string $text): void
    {
        $this->output->writeln("<error>$text</error>");
    }

    /**
     * Ask a question and return the answer, or $default when the user just presses
     * Enter or the input is not interactive.
     */
    protected function ask(string $question, string $default = ''): string
    {
        /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
        $helper = $this->getHelper('question');
        $q = new \Symfony\Component\Console\Question\Question($question . ' ', $default);
        return (string) $helper->ask($this->input, $this->output, $q);
    }

    /**
     * Ask a yes/no question. $default is the answer when the user just presses
     * Enter or the input is not interactive.
     */
    protected function confirm(string $question, bool $default = false): bool
    {
        /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
        $helper = $this->getHelper('question');
        $q = new \Symfony\Component\Console\Question\ConfirmationQuestion($question . ' ', $default);
        return (bool) $helper->ask($this->input, $this->output, $q);
    }
}
