<?php

declare(strict_types=1);

namespace App\Scheduling;

final class TaskTerminatedException extends TaskInterruptedException
{
    public function __construct(string $taskId)
    {
        parent::__construct("Task $taskId received SIGTERM (max runtime exceeded or process stopped)");
    }
}
