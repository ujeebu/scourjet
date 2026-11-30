<?php
namespace Taphra;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * A single scheduled task with a cron expression.
 */
class ScheduledTask
{
    /** @var string */
    private $name;

    /** @var callable|null */
    private $callback;

    /** @var string minute hour dom month dow */
    private $expression = '* * * * *';

    /** The parsed form of $expression. */
    private CronExpression $cron;

    /**
     * A task runs $callback when one is given; with null, $name is the console
     * command to run. The schedule starts as every minute.
     */
    public function __construct(string $name, ?callable $callback)
    {
        $this->name     = $name;
        $this->callback = $callback;
        $this->cron     = new CronExpression($this->expression);
    }

    // ---- Frequency methods ----

    public function everyMinute(): self      { return $this->setExpression('* * * * *'); }
    /** Run every five minutes (minute 0, 5, 10 and so on). */
    public function everyFiveMinutes(): self { return $this->setExpression('*/5 * * * *'); }
    /** Run every ten minutes (minute 0, 10, 20 and so on). */
    public function everyTenMinutes(): self  { return $this->setExpression('*/10 * * * *'); }
    /** Run at minute 0 of every hour. */
    public function hourly(): self           { return $this->setExpression('0 * * * *'); }
    /** Run once a day at midnight; chain at() for another time. */
    public function daily(): self            { return $this->setExpression('0 0 * * *'); }
    /** Run once a week, on Sunday at midnight; chain at() for another time. */
    public function weekly(): self           { return $this->setExpression('0 0 * * 0'); }
    /** Run on the first day of each month at midnight; chain at() for another time. */
    public function monthly(): self          { return $this->setExpression('0 0 1 * *'); }
    /** Run once a day, Monday to Friday, at midnight; chain at() for another time. */
    public function weekdays(): self         { return $this->setExpression('0 0 * * 1-5'); }
    /** Run once a day on Saturday and Sunday at midnight; chain at() for another time. */
    public function weekends(): self         { return $this->setExpression('0 0 * * 6,0'); }

    /**
     * Use a five-field cron expression (see CronExpression for the syntax).
     *
     * @throws \InvalidArgumentException When the expression is malformed.
     */
    public function cron(string $expression): self { return $this->setExpression($expression); }

    /**
     * Set the time for daily/weekly/monthly tasks: at('08:00').
     *
     * @throws \InvalidArgumentException When $time is not H, HH, H:MM or HH:MM, or is out of range.
     */
    public function at(string $time): self
    {
        if (!preg_match('/^(\d{1,2})(?::(\d{2}))?$/', trim($time), $m)) {
            throw new \InvalidArgumentException("Invalid time '$time' for at(): use HH:MM, for example at('08:30').");
        }
        $parts = preg_split('/\s+/', trim($this->expression));
        $parts[0] = (string) (int) ($m[2] ?? '0');
        $parts[1] = (string) (int) $m[1];
        return $this->setExpression(implode(' ', $parts));
    }

    /** Parse and store an expression; a malformed one throws and leaves the task unchanged. */
    private function setExpression(string $expression): self
    {
        $this->cron       = new CronExpression($expression);
        $this->expression = $expression;
        return $this;
    }

    // ---- Execution ----

    public function isDue(\DateTime $now): bool
    {
        return $this->cron->matches($now);
    }

    /**
     * Run the task now. A callable runs in this process; a command runs as
     * `php taphra <command>` in a child process.
     *
     * @throws TaphraException When a command exits with a non-zero code.
     * @throws \Throwable      Whatever the callable throws.
     */
    public function run(?OutputInterface $output = null): void
    {
        if ($this->callback !== null) {
            ($this->callback)();
            if ($output) {
                $output->writeln('[schedule] Ran callable: ' . $this->name);
            }
            return;
        }

        $exitCode = 0;
        passthru($this->commandLine(), $exitCode);
        if ($exitCode !== 0) {
            throw new TaphraException("Scheduled command '{$this->name}' exited with code $exitCode.");
        }
        if ($output) {
            $output->writeln('[schedule] Ran: ' . $this->name);
        }
    }

    /**
     * How the task is named in logs and failure reports: the command, or for
     * a callable where it is defined (Class::method, a function name, or the
     * closure's file and line).
     */
    public function describe(): string
    {
        $callback = $this->callback;
        if ($callback === null) {
            return $this->name;
        }
        if (is_string($callback)) {
            return $callback;
        }
        if (is_array($callback)) {
            return (is_object($callback[0]) ? get_class($callback[0]) : $callback[0]) . '::' . $callback[1];
        }
        if ($callback instanceof \Closure) {
            $ref  = new \ReflectionFunction($callback);
            $file = $ref->getFileName();
            return $file !== false
                ? 'closure in ' . basename($file) . ':' . $ref->getStartLine()
                : 'closure ' . $ref->getName();
        }
        return get_class($callback) . '::__invoke';
    }

    /** The shell command line that runs a command task through the taphra binary. */
    protected function commandLine(): string
    {
        if (defined('APP_PATH')) {
            $bin = APP_PATH . '/../taphra';
            return PHP_BINARY . ' ' . escapeshellarg($bin) . ' ' . $this->name;
        }
        return PHP_BINARY . ' taphra ' . $this->name;
    }

    /**
     * The task for display in schedule:list.
     *
     * @return array{name: string, expression: string, next: string}
     */
    public function toArray(): array
    {
        return [
            'name'       => $this->name,
            'expression' => $this->expression,
            'next'       => $this->nextRun(),
        ];
    }

    /** A label for the next run: the cron expression itself, as no run time is computed. */
    private function nextRun(): string
    {
        // Simple: show cron expression and leave next-run calculation to an external tool
        return '(cron: ' . $this->expression . ')';
    }
}
