<?php

declare(strict_types=1);

namespace App\Scheduling;

final class TaskStalledException extends TaskInterruptedException
{
    public function __construct(string $taskId, int $ttlSeconds)
    {
        parent::__construct("Task $taskId reported no progress within {$ttlSeconds}s");
    }
}
