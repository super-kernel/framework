<?php

declare(strict_types=1);

namespace SuperKernel\Framework\ExceptionHandler;

use SuperKernel\Contract\ExceptionDispatcherInterface;
use Throwable;

use function set_exception_handler;

/**
 * Sends throwables that nothing catches in the current process to the shared exception dispatcher.
 */
final class ProcessExceptionHandler
{
    private bool $registered = false;

    public function __construct(private readonly ExceptionDispatcherInterface $exceptionDispatcher)
    {
    }

    /**
     * Installs this handler with set_exception_handler(), replacing the process's previous handler, at most once per
     * process; later calls do nothing.
     */
    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        set_exception_handler($this);
        $this->registered = true;
    }

    /**
     * Dispatches an uncaught throwable, then ends the process with status 1; execution never resumes.
     */
    public function __invoke(Throwable $throwable): never
    {
        $this->exceptionDispatcher->dispatch($throwable);

        exit(1);
    }

    /**
     * Dispatches a throwable that the caller caught, without ending the process.
     */
    public function handle(Throwable $throwable): void
    {
        $this->exceptionDispatcher->dispatch($throwable);
    }
}
