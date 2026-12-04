<?php

declare(strict_types=1);

namespace Bisual\Monitor;

use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event as SchedulingEvent;

final class ReportScheduledCommandCheckIn
{
    private ?SchedulingEvent $reported_failure = null;

    public function __construct(
        private readonly BisualMonitorClient $client,
        private readonly ScheduledCommandFailure $failure,
    ) {}

    public function handleStarting(ScheduledTaskStarting $event): void
    {
        $task = $event->task;
        $this->reported_failure = null;
        if ($this->shouldSkip($task)) {
            return;
        }

        $name = $this->resolveMonitorName($task);
        $this->client->reportStart($this->client->resolveSlug($name));
        $this->failure->start($task);
    }

    public function handleFinished(ScheduledTaskFinished $event): void
    {
        $task = $event->task;
        $skipped_overlap = $task->skippedBecauseOverlapping ?? false;
        $failure = $this->failure->finish($task, background_started: $task->runInBackground && ! $skipped_overlap);
        if ($this->shouldSkip($task)) {
            return;
        }

        if ($skipped_overlap) {
            $this->client->reportEnd(
                $this->resolveSlug($task),
                'Skipped: overlapping run in progress',
            );

            return;
        }

        if ($task->runInBackground) {
            return;
        }

        // Laravel 10 and 11 only emit ScheduledTaskFinished for nonzero exits. Newer versions also emit ScheduledTaskFailed.
        if ((int) $task->exitCode !== 0) {
            $this->reported_failure = $task;
            $this->reportExitFailure($task, $failure);

            return;
        }

        $this->client->reportEnd(
            $this->resolveSlug($task),
            $this->resolveTaskOutput($task),
        );
    }

    public function handleFailed(ScheduledTaskFailed $event): void
    {
        $task = $event->task;
        $failure = $this->failure->finish($task);
        if ($this->reported_failure === $task || $this->shouldSkip($task)) {
            return;
        }

        $failure ??= ScheduledCommandFailure::describe($event->exception);

        $this->client->reportError(
            $this->resolveSlug($task),
            $failure['message'],
            $this->resolveTaskOutput($task),
            $failure['trace'],
        );
    }

    public function handleBackgroundFinished(ScheduledBackgroundTaskFinished $event): void
    {
        $task = $event->task;
        $failure = $this->failure->finishBackground($task);
        if ($this->shouldSkip($task)) {
            return;
        }

        if ((int) $task->exitCode !== 0) {
            $this->reportExitFailure($task, $failure);

            return;
        }

        $this->client->reportEnd($this->resolveSlug($task), $this->resolveTaskOutput($task));
    }

    /** @param  array{message: string, trace: string}|null  $failure */
    private function reportExitFailure(SchedulingEvent $task, ?array $failure): void
    {
        $this->client->reportError(
            $this->resolveSlug($task),
            $failure['message'] ?? "Scheduled command failed with exit code {$task->exitCode}",
            $this->resolveTaskOutput($task),
            $failure['trace'] ?? null,
        );
    }

    private function shouldSkip(SchedulingEvent $task): bool
    {
        if (! $this->client->isEnabled() || $this->isTaskMonitorDisabled($task)) {
            return true;
        }

        $name = $this->resolveMonitorName($task);

        return $name === '' || $this->client->isCommandDisabled($name);
    }

    private function isTaskMonitorDisabled(SchedulingEvent $task): bool
    {
        return (bool) ($task->bisualMonitorDisabled ?? false);
    }

    private function resolveSlug(SchedulingEvent $task): string
    {
        return $this->client->resolveSlug($this->resolveMonitorName($task));
    }

    private function resolveMonitorName(SchedulingEvent $task): string
    {
        if ($task instanceof CallbackEvent) {
            if (is_string($task->description) && $task->description !== '') {
                return $task->description;
            }

            return $task->getSummaryForDisplay();
        }

        $command = (string) ($task->command ?? '');
        if ($command !== '' && preg_match("/\bartisan\b(?:['\"]|\s)+(.+)$/i", $command, $matches) === 1) {
            $rest = trim($matches[1]);
            if (preg_match("/^['\"]([^'\"]+)['\"]|^(\S+)/", $rest, $name_matches) === 1) {
                $name = $name_matches[1] !== '' ? $name_matches[1] : ($name_matches[2] ?? '');
                if ($name !== '') {
                    return $name;
                }
            }
        }

        if (is_string($task->description) && $task->description !== '') {
            return $task->description;
        }

        return $task->getSummaryForDisplay();
    }

    private function resolveTaskOutput(SchedulingEvent $task): ?string
    {
        $path = $task->output;
        if (! is_string($path) || $path === '' || $path === '/dev/null' || strtoupper($path) === 'NUL') {
            return null;
        }

        if (! is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);
        if (! is_string($contents)) {
            return null;
        }

        $contents = trim($contents);

        return $contents === '' ? null : $contents;
    }
}
