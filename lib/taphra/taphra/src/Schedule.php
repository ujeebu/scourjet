<?php
namespace Taphra;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Schedule DSL: define recurring tasks in app/Console/Kernel.php, as plain
 * calls or in the schedule() method of a Kernel class (see loadKernel()):
 *
 *   Schedule::command('queue:work')->everyMinute();
 *   Schedule::call(fn() => ...)->daily()->at('08:00');
 *   Schedule::command('send:digest')->weekdays()->at('09:00');
 *
 * Tasks run via `php taphra schedule:run` (intended as a 1-minute cron).
 * A task that throws is logged (category "Schedule") and reported; the
 * other due tasks still run, and schedule:run exits non-zero.
 */
class Schedule
{
    /** @var self|null */
    private static $instance = null;

    /** @var ScheduledTask[] */
    private $tasks = [];

    /** @var array<int, array{task: string, message: string, exception: \Throwable}> Failures of the last runDue(). */
    private $failures = [];

    /** @var bool Whether loadKernel() has run for this schedule. */
    private $kernelLoaded = false;

    /** The process-wide schedule that Schedule::command() and Schedule::call() add to. */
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
     *
     * A task that throws does not stop the run: the error is logged, written
     * to $output and kept for getFailures(), and the next due task runs.
     * Returns the number of due tasks that were started, failed ones included.
     */
    public function runDue(?OutputInterface $output = null): int
    {
        $this->loadKernel();

        $this->failures = [];
        $ran = 0;
        $now = new \DateTime();

        foreach ($this->tasks as $task) {
            try {
                if (!$task->isDue($now)) {
                    continue;
                }
                $ran++;
                $task->run($output);
            } catch (\Throwable $e) {
                $this->recordFailure($task, $e, $output);
            }
        }

        return $ran;
    }

    /**
     * Define the app's tasks from APP_PATH/Console/Kernel.php, once per
     * schedule. runDue() calls it; so does schedule:list.
     *
     * The file is either a plain list of Schedule:: calls, which run when it
     * is included, or it declares a Kernel class (APP_NAMESPACE\Console\Kernel,
     * or Kernel in an app without a namespace) whose schedule() method defines
     * the tasks. schedule() may be static; when it takes a parameter, it gets
     * this Schedule.
     */
    public function loadKernel(): void
    {
        if ($this->kernelLoaded || !defined('APP_PATH')) {
            return;
        }
        $this->kernelLoaded = true;

        $file = APP_PATH . DIRECTORY_SEPARATOR . 'Console' . DIRECTORY_SEPARATOR . 'Kernel.php';
        if (!is_file($file)) {
            return;
        }
        require_once $file;   // a no-op when the autoloader has already included it

        $ns      = defined('APP_NAMESPACE') ? trim((string) APP_NAMESPACE, '\\') : '';
        $classes = $ns !== '' ? [$ns . '\\Console\\Kernel', 'Kernel'] : ['Kernel'];
        $real    = realpath($file);
        foreach ($classes as $class) {
            if (!class_exists($class, false) || !method_exists($class, 'schedule')) {
                continue;
            }
            // Only the class this file declares, never another class called Kernel.
            if ((new \ReflectionClass($class))->getFileName() !== $real) {
                continue;
            }
            $method = new \ReflectionMethod($class, 'schedule');
            $method->invokeArgs(
                $method->isStatic() ? null : new $class(),
                $method->getNumberOfParameters() > 0 ? [$this] : []
            );
            return;
        }
    }

    /**
     * The tasks that failed during the last runDue(), in the order they ran.
     * 'task' is ScheduledTask::describe(), 'message' the exception class and message.
     *
     * @return array<int, array{task: string, message: string, exception: \Throwable}>
     */
    public function getFailures(): array
    {
        return $this->failures;
    }

    /**
     * Keep a failed task for getFailures(), log it as an error under the
     * "Schedule" category and write it to $output. A logger failure is
     * swallowed so the remaining tasks still run.
     */
    private function recordFailure(ScheduledTask $task, \Throwable $e, ?OutputInterface $output): void
    {
        $label   = $task->describe();
        $message = get_class($e) . ': ' . $e->getMessage();
        $this->failures[] = ['task' => $label, 'message' => $message, 'exception' => $e];

        try {
            Logger::entry(
                "Scheduled task $label failed: $message in {$e->getFile()}:{$e->getLine()}",
                Logger::TYPE_ERROR,
                'Schedule'
            );
        } catch (\Throwable) {
            // A logger that cannot write must not stop the remaining tasks.
        }

        if ($output) {
            $output->writeln('<error>[schedule] Failed: ' . OutputFormatter::escape("$label: $message") . '</error>');
        }
    }
}
