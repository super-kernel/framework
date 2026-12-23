<?php

declare(strict_types=1);

namespace SuperKernel\Framework\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function dirname;
use function fclose;
use function fgets;
use function is_resource;
use function microtime;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function stream_get_contents;
use function stream_select;
use function usleep;

use const PHP_BINARY;
use const SIGINT;
use const SIGKILL;
use const SIGTERM;

/**
 * Runs the application in a child process, because the signal ends the process that runs the command.
 */
final class SignalExitStatusTest extends TestCase
{
    /**
     * The application as the container composes it: Symfony's dispatcher is set, here over a PSR-14 dispatcher whose
     * listener the mode selects. The command says when it runs and then waits for the signal.
     */
    private const string APPLICATION = <<<'PHP'
        use SuperKernel\Contract\ExceptionDispatcherInterface;
        use SuperKernel\Framework\Application;
        use SuperKernel\Framework\EventDispatcher\SymfonyEventDispatcher;
        use SuperKernel\Framework\Tests\Fixture\RecordingEventDispatcher;
        use Symfony\Component\Console\Command\Command;
        use Symfony\Component\Console\Command\SignalableCommandInterface;
        use Symfony\Component\Console\Event\ConsoleSignalEvent;
        use Symfony\Component\Console\Input\ArrayInput;
        use Symfony\Component\Console\Input\InputInterface;
        use Symfony\Component\Console\Output\OutputInterface;

        require $argv[1];

        $mode = $argv[2];
        $application = new Application(new class() implements ExceptionDispatcherInterface {
            public function dispatch(Throwable $throwable): void
            {
            }
        });
        $application->setDispatcher(new SymfonyEventDispatcher(new RecordingEventDispatcher(
            'listener' === $mode
                ? static function (object $event): void {
                    if ($event instanceof ConsoleSignalEvent) {
                        $event->setExitCode(7);
                    }
                }
                : null,
        )));
        $application->addCommand('signalable' === $mode
            ? new class('app:wait') extends Command implements SignalableCommandInterface {
                protected function execute(InputInterface $input, OutputInterface $output): int
                {
                    $output->writeln('ready');
                    sleep(30);

                    return self::SUCCESS;
                }

                public function getSubscribedSignals(): array
                {
                    return [
                        SIGINT,
                        SIGTERM,
                    ];
                }

                public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
                {
                    return 42;
                }
            }
            : new class('app:wait') extends Command {
                protected function execute(InputInterface $input, OutputInterface $output): int
                {
                    $output->writeln('ready');
                    sleep(30);

                    return self::SUCCESS;
                }
            });
        $application->run(new ArrayInput([
            'command' => 'app:wait',
        ]));
        PHP;

    /** @return iterable<string, array{int, int}> The signal and 128 plus its number */
    public static function signalsWithTheirStatus(): iterable
    {
        yield 'SIGINT' => [
            SIGINT,
            130,
        ];
        yield 'SIGTERM' => [
            SIGTERM,
            143,
        ];
    }

    /** @return iterable<string, array{int}> */
    public static function signals(): iterable
    {
        yield 'SIGINT' => [
            SIGINT,
        ];
        yield 'SIGTERM' => [
            SIGTERM,
        ];
    }

    #[DataProvider('signalsWithTheirStatus')]
    public function testACommandThatASignalStopsExitsWith128PlusTheSignalNumber(int $signal, int $status): void
    {
        self::assertSame($status, $this->statusAfter('command', $signal));
    }

    #[DataProvider('signals')]
    public function testAListenerOfTheSignalEventDecidesTheExitStatus(int $signal): void
    {
        self::assertSame(7, $this->statusAfter('listener', $signal));
    }

    #[DataProvider('signals')]
    public function testASignalableCommandDecidesTheExitStatus(int $signal): void
    {
        self::assertSame(42, $this->statusAfter('signalable', $signal));
    }

    /**
     * Starts the application, sends the signal once its command runs, and waits for the process to end.
     *
     * @return int The exit status of the process, which must have exited itself
     */
    private function statusAfter(string $mode, int $signal): int
    {
        $process = proc_open([
            PHP_BINARY,
            '-r',
            self::APPLICATION,
            '--',
            dirname(__DIR__, 2) . '/vendor/autoload.php',
            $mode,
        ], [
            1 => [
                'pipe',
                'w',
            ],
            2 => [
                'pipe',
                'w',
            ],
        ], $pipes);
        self::assertTrue(is_resource($process));

        try {
            $read = [
                $pipes[1],
            ];
            $write = null;
            $except = null;

            if (1 !== stream_select($read, $write, $except, 10) || "ready\n" !== fgets($pipes[1])) {
                // The process must end before its error output can be read to the end.
                posix_kill(proc_get_status($process)['pid'], SIGKILL);
                self::fail('The command did not start: ' . stream_get_contents($pipes[2]));
            }

            self::assertTrue(posix_kill(proc_get_status($process)['pid'], $signal));
            $deadline = microtime(true) + 10;

            do {
                $state = proc_get_status($process);

                if (!$state['running']) {
                    break;
                }

                usleep(10_000);
            } while (microtime(true) < $deadline);

            self::assertFalse($state['running'], 'The signal did not end the process.');
            self::assertFalse($state['signaled'], 'The process was killed instead of exiting.');

            return $state['exitcode'];
        } finally {
            $state = proc_get_status($process);

            if ($state['running']) {
                posix_kill($state['pid'], SIGKILL);
            }

            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }
}
