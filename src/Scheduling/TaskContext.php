<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Mutex\Lock;
use App\Mutex\LockLostException;

final readonly class TaskContext
{
    /**
     * @param array<string, scalar|null> $parameters
     * @param positive-int $ttlSeconds
     */
    public function __construct(
        public string $taskId,
        public array $parameters,
        public \DateTimeImmutable $startedAt,
        private ?Lock $lock,
        private TaskWatchdog $watchdog,
        private int $ttlSeconds,
    ) {
    }

    /**
     * Reports progress: refreshes the lock and moves the deadline for
     * interrupting the task TTL seconds ahead. Call it after each batch.
     *
     * @throws LockLostException the lock is no longer held, the task must stop
     * @throws TaskInterruptedException the task has already been interrupted
     */
    public function heartbeat(): void
    {
        $this->lock?->refresh($this->ttlSeconds);
        $this->watchdog->extend($this->ttlSeconds);
    }
}
