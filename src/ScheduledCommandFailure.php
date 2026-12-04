<?php

declare(strict_types=1);

namespace Bisual\Monitor;

use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\Event;
use Throwable;

final class ScheduledCommandFailure
{
    private const ENV = 'BISUAL_MONITOR_SCHEDULE_FAILURE';

    private ?Event $active_task = null;

    private ?string $active_id = null;

    private ?string $previous_environment = null;

    private ?string $child_id = null;

    private ?string $child_mutex = null;

    private bool $capture_exception = false;

    public function __construct()
    {
        $inherited = getenv(self::ENV);
        if ($inherited === false) {
            return;
        }

        // The launcher shares its environment with the command and schedule:finish. Do not pass it on to grandchildren.
        if (function_exists('putenv')) {
            putenv(self::ENV);
        }
        unset($_ENV[self::ENV], $_SERVER[self::ENV]);

        if (preg_match('/\A([a-f0-9]{32}) ([a-f0-9]{64}) (\S+)\z/', $inherited, $matches) !== 1) {
            return;
        }

        $this->child_id = $matches[1];
        $this->child_mutex = $matches[2];
        $this->capture_exception = ($_SERVER['argv'][1] ?? null) === $matches[3] && $matches[3] !== 'schedule:finish';
    }

    /** @return array{message: string, trace: string} */
    public static function describe(Throwable $exception): array
    {
        $message = trim($exception->getMessage()) === '' ? $exception::class : $exception->getMessage();
        $sections = [];

        do {
            $lines = [sprintf('%s: %s in %s:%d', $exception::class, $exception->getMessage(), $exception->getFile(), $exception->getLine())];
            foreach ($exception->getTrace() as $index => $frame) {
                $location = isset($frame['file']) ? "{$frame['file']}:{$frame['line']}" : '[internal function]';
                $function = ($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'];
                $lines[] = "#$index $location $function()";
            }
            $sections[] = implode("\n", $lines);
        } while ($exception = $exception->getPrevious());

        return ['message' => $message, 'trace' => implode("\n\nCaused by: ", $sections)];
    }

    public function start(Event $task): void
    {
        $artisan_prefix = Application::formatCommandString('');
        if (! is_string($task->command) || ! str_starts_with($task->command, $artisan_prefix)) {
            return;
        }

        $arguments = substr($task->command, strlen($artisan_prefix));
        if (preg_match('/\A[\'\"]?([^\s\'\"]+)/', $arguments, $matches) !== 1) {
            return;
        }

        try {
            $id = bin2hex(random_bytes(16));
            $mutex = hash('sha256', $task->mutexName());
        } catch (Throwable) {
            return;
        }

        $this->active_task = $task;
        $this->active_id = $id;
        $this->previous_environment = $_ENV[self::ENV] ?? null;
        $_ENV[self::ENV] = "$id $mutex {$matches[1]}";
    }

    /** @return array{message: string, trace: string}|null */
    public function finish(Event $task, bool $background_started = false): ?array
    {
        if ($this->active_task !== $task || $this->active_id === null) {
            return null;
        }

        $id = $this->active_id;
        $this->active_task = null;
        $this->active_id = null;

        if ($this->previous_environment === null) {
            unset($_ENV[self::ENV]);
        } else {
            $_ENV[self::ENV] = $this->previous_environment;
        }
        $this->previous_environment = null;

        return $background_started ? null : $this->read($id);
    }

    /** @return array{message: string, trace: string}|null */
    public function finishBackground(Event $task): ?array
    {
        if ($this->child_id === null || $this->child_mutex !== hash('sha256', $task->mutexName())) {
            return null;
        }

        return $this->read($this->child_id);
    }

    public function shouldCaptureException(): bool
    {
        return $this->capture_exception;
    }

    public function capture(Throwable $exception): void
    {
        if (! $this->capture_exception || $this->child_id === null) {
            return;
        }

        $path = $this->path($this->child_id);
        $file = @fopen($path, 'xb');
        if ($file === false) {
            return;
        }

        try {
            if (@chmod($path, 0600)) {
                $details = json_encode(self::describe($exception), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
                @fwrite($file, $details);
            }
        } finally {
            fclose($file);
        }
    }

    /** @return array{message: string, trace: string}|null */
    private function read(string $id): ?array
    {
        $path = $this->path($id);
        if (! is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);
        @unlink($path);

        $details = is_string($contents) ? json_decode($contents, true) : null;
        if (! is_array($details) || ! is_string($details['message'] ?? null) || ! is_string($details['trace'] ?? null)) {
            return null;
        }

        return ['message' => $details['message'], 'trace' => $details['trace']];
    }

    private function path(string $id): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'bisual-monitor-'.$id;
    }
}
