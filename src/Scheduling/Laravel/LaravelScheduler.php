<?php

declare(strict_types=1);

namespace App\Scheduling\Laravel;

use App\Scheduling\Scheduler;
use App\Scheduling\TaskDefinition;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\ProcessUtils;

final class LaravelScheduler implements Scheduler
{
    /**
     * Grace period between SIGTERM and SIGKILL once the task exceeds its max runtime.
     * TaskWatchdog turns SIGTERM into an exception, so the task can release its lock and log.
     */
    public const KILL_AFTER_SECONDS = 10;

    /**
     * @param non-empty-string $timeoutBinary GNU coreutils `timeout` (on macOS `gtimeout`)
     */
    public function __construct(
        private readonly Schedule $schedule,
        private readonly Kernel $artisan,
        private readonly string $timeoutBinary = 'timeout',
    ) {
    }

    public function schedule(TaskDefinition $task): void
    {
        $event = $this->schedule
            ->exec($this->buildCommand($task), [$task->id])
            ->cron($task->cron->value)
            ->runInBackground()
            ->name($task->id);

        if ($task->timezone !== null) {
            $event->timezone($task->timezone);
        }
    }

    public function runDue(): void
    {
        $this->artisan->call('schedule:run');
    }

    /**
     * Wraps `task:run` in `timeout` as a hard limit, so the process (and with it
     * the flock lock, which the kernel releases on process exit) lives at most
     * maxRuntimeSeconds + KILL_AFTER_SECONDS, even when stuck in a blocking call.
     * Tasks without progress are interrupted much earlier by TaskWatchdog
     * (after lockTtlSeconds without a heartbeat).
     *
     * `timeout` signals its whole process group, so child processes started
     * by the handler are terminated as well.
     */
    private function buildCommand(TaskDefinition $task): string
    {
        return sprintf(
            '%s --signal=TERM --kill-after=%ds %ds %s',
            ProcessUtils::escapeArgument($this->timeoutBinary),
            self::KILL_AFTER_SECONDS,
            $task->maxRuntimeSeconds,
            Application::formatCommandString('task:run'),
        );
    }
}
