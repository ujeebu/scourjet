<?php
namespace Taphra;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * Schedule DSL — define recurring tasks in app/Console/Kernel.php:
 *
 *   Schedule::command('queue:work')->everyMinute();
 *   Schedule::call(fn() => ...)->daily()->at('08:00');
 *   Schedule::command('send:digest')->weekdays()->at('09:00');
 *
 * Tasks run via `php taphra schedule:run` (intended as a 1-minute cron).
 */
class Schedule
{
    /** @var self|null */
    private static $instance = null;

    /** @var ScheduledTask[] */
    private $tasks = [];

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Schedule a console command string.
     */
    public static function command(string $command): ScheduledTask
    {
        $task = new ScheduledTask($command, null);
        self::getInstance()->tasks[] = $task;
        return $task;
    }

    /**
     * Schedule a PHP callable.
     */
    public static function call(callable $callback): ScheduledTask
    {
        $task = new ScheduledTask('[callable]', $callback);
        self::getInstance()->tasks[] = $task;
        return $task;
    }

    /**
     * Return all registered tasks as arrays for display.
     */
    public function getTasks(): array
    {
        return array_map(fn(ScheduledTask $t) => $t->toArray(), $this->tasks);
    }

    /**
     * Run all tasks that are due at this moment.
     * Returns the number of tasks that ran.
     */
    public function runDue(?OutputInterface $output = null): int
    {
        // Load app Kernel if it exists
        if (defined('APP_PATH')) {
            $kernelFile = APP_PATH . DIRECTORY_SEPARATOR . 'Console' . DIRECTORY_SEPARATOR . 'Kernel.php';
            if (file_exists($kernelFile)) {
                require_once $kernelFile;
            }
        }

        $ran = 0;
        $now = new \DateTime();

        foreach ($this->tasks as $task) {
            if ($task->isDue($now)) {
                $task->run($output);
                $ran++;
            }
        }

        return $ran;
    }
}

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

    /** @var string|null override time for at() */
    private $atTime = null;

    public function __construct(string $name, ?callable $callback)
    {
        $this->name     = $name;
        $this->callback = $callback;
    }

    // ---- Frequency methods ----

    public function everyMinute(): self   { $this->expression = '* * * * *';    return $this; }
    public function everyFiveMinutes(): self { $this->expression = '*/5 * * * *'; return $this; }
    public function everyTenMinutes(): self  { $this->expression = '*/10 * * * *'; return $this; }
    public function hourly(): self        { $this->expression = '0 * * * *';    return $this; }
    public function daily(): self         { $this->expression = '0 0 * * *';    return $this; }
    public function weekly(): self        { $this->expression = '0 0 * * 0';    return $this; }
    public function monthly(): self       { $this->expression = '0 0 1 * *';    return $this; }
    public function weekdays(): self      { $this->expression = '0 0 * * 1-5';  return $this; }
    public function weekends(): self      { $this->expression = '0 0 * * 6,0';  return $this; }
    public function cron(string $expression): self { $this->expression = $expression; return $this; }

    /**
     * Set the time for daily/weekly/monthly tasks: at('08:00').
     */
    public function at(string $time): self
    {
        [$h, $m] = explode(':', $time) + [0, '0'];
        $parts = explode(' ', $this->expression);
        $parts[0] = (int) $m;
        $parts[1] = (int) $h;
        $this->expression = implode(' ', $parts);
        return $this;
    }

    // ---- Execution ----

    public function isDue(\DateTime $now): bool
    {
        return $this->matchesCron($this->expression, $now);
    }

    public function run(?OutputInterface $output = null): void
    {
        if ($this->callback !== null) {
            ($this->callback)();
            if ($output) {
                $output->writeln('[schedule] Ran callable: ' . $this->name);
            }
        } else {
            // Run as a shell command via taphra binary
            if (defined('APP_PATH')) {
                $bin = APP_PATH . '/../taphra';
                $cmd = PHP_BINARY . ' ' . escapeshellarg($bin) . ' ' . $this->name;
            } else {
                $cmd = PHP_BINARY . ' taphra ' . $this->name;
            }
            passthru($cmd);
            if ($output) {
                $output->writeln('[schedule] Ran: ' . $this->name);
            }
        }
    }

    public function toArray(): array
    {
        return [
            'name'       => $this->name,
            'expression' => $this->expression,
            'next'       => $this->nextRun(),
        ];
    }

    private function nextRun(): string
    {
        // Simple: show cron expression and leave next-run calculation to an external tool
        return '(cron: ' . $this->expression . ')';
    }

    /**
     * Minimal cron expression matcher.
     * Supports: asterisk, N, step (every N), N-M range, N,M list.
     */
    private function matchesCron(string $expression, \DateTime $now): bool
    {
        $parts = explode(' ', trim($expression));
        if (count($parts) !== 5) {
            return false;
        }

        $fields = [
            $now->format('i') + 0, // minute  (no leading zero)
            $now->format('G'),     // hour
            $now->format('j'),     // day of month
            $now->format('n'),     // month
            $now->format('w'),     // day of week (0=Sun)
        ];

        foreach ($parts as $i => $part) {
            if (!$this->fieldMatches($part, (int) $fields[$i])) {
                return false;
            }
        }

        return true;
    }

    private function fieldMatches(string $part, int $value): bool
    {
        if ($part === '*') {
            return true;
        }

        // */n
        if (strpos($part, '*/') === 0) {
            $step = (int) substr($part, 2);
            return $step > 0 && ($value % $step) === 0;
        }

        // n-m
        if (strpos($part, '-') !== false) {
            [$from, $to] = explode('-', $part);
            return $value >= (int) $from && $value <= (int) $to;
        }

        // n,m,...
        if (strpos($part, ',') !== false) {
            $allowed = array_map('intval', explode(',', $part));
            return in_array($value, $allowed, true);
        }

        return (int) $part === $value;
    }
}
