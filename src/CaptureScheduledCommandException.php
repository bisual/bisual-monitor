<?php

declare(strict_types=1);

namespace Bisual\Monitor;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class CaptureScheduledCommandException implements ExceptionHandler
{
    public function __construct(
        private readonly ExceptionHandler $handler,
        private readonly ScheduledCommandFailure $failure,
    ) {}

    public function __call(string $method, array $parameters): mixed
    {
        return $this->handler->{$method}(...$parameters);
    }

    public function report(Throwable $e): void
    {
        $this->handler->report($e);
    }

    public function shouldReport(Throwable $e): bool
    {
        return $this->handler->shouldReport($e);
    }

    public function render($request, Throwable $e): Response
    {
        return $this->handler->render($request, $e);
    }

    public function renderForConsole($output, Throwable $e): void
    {
        try {
            $this->failure->capture($e);
        } catch (Throwable) {
            // A capture failure must never interfere with the host's exception handling.
        }

        $this->handler->renderForConsole($output, $e);
    }
}
