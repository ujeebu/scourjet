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

    protected function line(string $text): void
    {
        $this->output->writeln($text);
    }

    protected function info(string $text): void
    {
        $this->output->writeln("<info>$text</info>");
    }

    protected function comment(string $text): void
    {
        $this->output->writeln("<comment>$text</comment>");
    }

    protected function error(string $text): void
    {
        $this->output->writeln("<error>$text</error>");
    }

    protected function ask(string $question, string $default = ''): string
    {
        /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
        $helper = $this->getHelper('question');
        $q = new \Symfony\Component\Console\Question\Question($question . ' ', $default);
        return (string) $helper->ask($this->input, $this->output, $q);
    }

    protected function confirm(string $question, bool $default = false): bool
    {
        /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
        $helper = $this->getHelper('question');
        $q = new \Symfony\Component\Console\Question\ConfirmationQuestion($question . ' ', $default);
        return (bool) $helper->ask($this->input, $this->output, $q);
    }
}
