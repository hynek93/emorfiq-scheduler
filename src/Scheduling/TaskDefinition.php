<?php

declare(strict_types=1);

namespace App\Scheduling;

final readonly class TaskDefinition
{
    public const DEFAULT_MAX_RUNTIME_MULTIPLIER = 4;

    /** @var positive-int */
    public int $maxRuntimeSeconds;

    /**
     * @param non-empty-string $id
     * @param class-string<TaskHandler> $handler
     * @param array<string, scalar|null> $parameters
     * @param positive-int $lockTtlSeconds Maximum time without progress. The task is interrupted unless it
     *                                     calls TaskContext::heartbeat() within this interval; each heartbeat
     *                                     moves the deadline. A task that never calls heartbeat() is thus
     *                                     limited to this total runtime. Set it according to the expected
     *                                     duration of one batch (or of the whole task without heartbeats).
     * @param positive-int|null $maxRuntimeSeconds Hard limit for the whole run, enforced outside PHP (`timeout`),
     *                                     also when the task is stuck in a blocking call. Defaults to
     *                                     DEFAULT_MAX_RUNTIME_MULTIPLIER × lockTtlSeconds.
     */
    public function __construct(
        public string $id,
        public CronExpression $cron,
        public string $handler,
        public array $parameters = [],
        public OverlapPolicy $overlap = OverlapPolicy::Skip,
        public int $lockTtlSeconds = 3600,
        ?int $maxRuntimeSeconds = null,
        public ?\DateTimeZone $timezone = null,
        public ?string $description = null,
    ) {
        if (!preg_match('/^[a-z0-9][a-z0-9._-]*$/', $id)) {
            throw new \InvalidArgumentException("Invalid task id: $id");
        }
        if (!is_subclass_of($handler, TaskHandler::class)) {
            throw new \InvalidArgumentException("$handler must implement " . TaskHandler::class);
        }
        if ($lockTtlSeconds < 1) {
            throw new \InvalidArgumentException('Lock TTL must be positive');
        }

        $maxRuntimeSeconds ??= self::DEFAULT_MAX_RUNTIME_MULTIPLIER * $lockTtlSeconds;
        if ($maxRuntimeSeconds < $lockTtlSeconds) {
            throw new \InvalidArgumentException("Max runtime of task $id must not be shorter than its lock TTL");
        }
        $this->maxRuntimeSeconds = $maxRuntimeSeconds;
    }
}
