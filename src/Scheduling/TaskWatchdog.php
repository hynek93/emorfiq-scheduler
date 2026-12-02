<?php

declare(strict_types=1);

namespace App\Scheduling;

/**
 * Interrupts a running task that reports no progress within its TTL.
 *
 * Every extend() (called from TaskContext::heartbeat()) moves the deadline
 * TTL seconds ahead, so a task that takes longer than usual but keeps
 * progressing is not interrupted. When the deadline passes, a
 * TaskStalledException is thrown into the running code.
 * SIGTERM (sent by `timeout` once the hard max runtime is exceeded, or by a
 * deploy / container stop) is turned into a TaskTerminatedException.
 * Either way `finally` blocks run, so the lock is released and the run is logged.
 *
 * Limitation: PHP handles signals only between opcodes. During a blocking
 * call (long SQL query, HTTP request without timeout) the exception is thrown
 * only after the call returns. The hard max runtime outside PHP covers this case.
 *
 * Requires ext-pcntl (CLI); without it the watchdog is a no-op.
 */
final class TaskWatchdog
{
    private bool $active = false;

    private bool $previousAsyncSignals = false;

    /** @var callable|int */
    private mixed $previousAlarmHandler = SIG_DFL;

    /** @var callable|int */
    private mixed $previousTermHandler = SIG_DFL;

    private ?TaskInterruptedException $interruption = null;

    private int $ttlSeconds = 0;

    public static function isSupported(): bool
    {
        return \function_exists('pcntl_alarm');
    }

    /**
     * @param positive-int $ttlSeconds
     * @return bool false when the watchdog is not supported in this environment
     */
    public function start(string $taskId, int $ttlSeconds): bool
    {
        if (!self::isSupported()) {
            return false;
        }

        $this->previousAsyncSignals = pcntl_async_signals(true);
        $this->previousAlarmHandler = pcntl_signal_get_handler(SIGALRM);
        $this->previousTermHandler = pcntl_signal_get_handler(SIGTERM);

        pcntl_signal(SIGALRM, fn () => $this->interrupt(new TaskStalledException($taskId, $this->ttlSeconds)));
        pcntl_signal(SIGTERM, fn () => $this->interrupt(new TaskTerminatedException($taskId)));

        $this->interruption = null;
        $this->active = true;
        $this->extend($ttlSeconds);

        return true;
    }

    /**
     * Moves the deadline $ttlSeconds from now.
     *
     * @param positive-int $ttlSeconds
     * @throws TaskInterruptedException when the task has already been interrupted
     *         (the handler swallowed the exception and keeps running)
     */
    public function extend(int $ttlSeconds): void
    {
        if (!$this->active) {
            return;
        }

        if ($this->interruption !== null) {
            throw $this->interruption;
        }

        $this->ttlSeconds = $ttlSeconds;
        pcntl_alarm($ttlSeconds);
    }

    public function stop(): void
    {
        if (!$this->active) {
            return;
        }

        pcntl_alarm(0);
        pcntl_signal(SIGALRM, $this->previousAlarmHandler);
        pcntl_signal(SIGTERM, $this->previousTermHandler);
        pcntl_async_signals($this->previousAsyncSignals);
        $this->active = false;
    }

    private function interrupt(TaskInterruptedException $exception): never
    {
        $this->interruption = $exception;

        throw $exception;
    }
}
