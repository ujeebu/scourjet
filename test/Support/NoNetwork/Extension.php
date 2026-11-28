<?php
namespace App\Test\Support\NoNetwork;

use PHPUnit\Event\Application\{Finished as ApplicationFinished, FinishedSubscriber as ApplicationFinishedSubscriber};
use PHPUnit\Event\Test\{AfterLastTestMethodCalled, AfterLastTestMethodCalledSubscriber, BeforeFirstTestMethodCalled, BeforeFirstTestMethodCalledSubscriber,
    Errored, ErroredSubscriber, Failed, FailedSubscriber, Finished, FinishedSubscriber, Passed, PassedSubscriber, PreparationStarted, PreparationStartedSubscriber};
use PHPUnit\Event\TestSuite\{Finished as SuiteFinished, FinishedSubscriber as SuiteFinishedSubscriber};
use PHPUnit\Event\TestRunner\{ExecutionFinished, ExecutionFinishedSubscriber};
use PHPUnit\Runner\Extension\{Extension as PhpunitExtension, Facade, ParameterCollection};
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * phpunit.xml's extension: the suite's network guard (App\Lib\Net\NoNetwork) is on for the whole
 * run and every process a test starts. A test that reaches for a host other than this machine
 * fails, naming itself, the host and the caller, even when the code it ran caught the refusal;
 * unless it opted into that host by name (#[AllowsNetwork]). Only phpunit loads it: the gate's
 * replays and the paid tools, which load test/bootstrap.php without it, never have the guard on.
 */
final class Extension implements PhpunitExtension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        \App\Test\Support\TempSweep::start();   // before anything reads the temp directory: this run's own, removed when it ends
        $guard = Guard::start();
        $facade->registerSubscribers(
            new class($guard) implements BeforeFirstTestMethodCalledSubscriber {
                public function __construct(private readonly Guard $guard) {}
                public function notify(BeforeFirstTestMethodCalled $event): void { $this->guard->begin($event->testClassName() . '::setUpBeforeClass', $event->testClassName(), null); }
            },
            new class($guard) implements PreparationStartedSubscriber {
                public function __construct(private readonly Guard $guard) {}
                public function notify(PreparationStarted $event): void { $this->guard->beginTest($event->test()); }
            },
            new class($guard) implements PassedSubscriber {
                public function __construct(private readonly Guard $guard) {}
                public function notify(Passed $event): void { $this->guard->settle($event->test(), null); }
            },
            new class($guard) implements FailedSubscriber {
                public function __construct(private readonly Guard $guard) {}
                public function notify(Failed $event): void { $this->guard->settle($event->test(), $event->throwable()->asString()); }
            },
            new class($guard) implements ErroredSubscriber {
                public function __construct(private readonly Guard $guard) {}
                public function notify(Errored $event): void { $this->guard->settle($event->test(), $event->throwable()->asString()); }
            },
            new class($guard) implements FinishedSubscriber {
                public function __construct(private readonly Guard $guard) {}
                public function notify(Finished $event): void { $this->guard->end(); }
            },
            new class($guard) implements AfterLastTestMethodCalledSubscriber {
                public function __construct(private readonly Guard $guard) {}
                public function notify(AfterLastTestMethodCalled $event): void { $this->guard->begin($event->testClassName() . '::tearDownAfterClass', $event->testClassName(), null); }
            },
            new class implements SuiteFinishedSubscriber {
                public function notify(SuiteFinished $event): void
                {
                    $suite = $event->testSuite();
                    if ($suite->isForTestClass()) { \App\Test\Support\TempSweep::classEnded($suite->name()); }
                }
            },
            new class($guard) implements ExecutionFinishedSubscriber {
                public function __construct(private readonly Guard $guard) {}
                public function notify(ExecutionFinished $event): void
                {
                    $this->guard->finish();
                    $leaks = \App\Test\Support\TempSweep::leakedBy();
                    if ($leaks !== []) {
                        fwrite(STDERR, "\nTEMP HYGIENE: " . count($leaks) . " test class(es) left temp folders behind (removed with the run's temp folder); make each clean up in tearDown:\n"
                            . implode("\n", array_map(static fn(string $c, array $f): string => '  ' . $c . ' (' . count($f) . ')', array_keys($leaks), $leaks)) . "\n");
                    }
                }
            },
            new class($guard) implements ApplicationFinishedSubscriber {
                public function __construct(private readonly Guard $guard) {}
                public function notify(ApplicationFinished $event): void
                {
                    // A refusal no test could carry (after the last one, or outside any): the run fails.
                    if ($this->guard->unreported() > 0 && $event->shellExitCode() === 0) { exit(1); }
                }
            },
        );
    }
}
