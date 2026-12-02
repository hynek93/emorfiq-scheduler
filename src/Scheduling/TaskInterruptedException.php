<?php

declare(strict_types=1);

namespace App\Scheduling;

/**
 * Thrown into a running task by TaskWatchdog. Handlers that catch \Throwable
 * (e.g. to skip a broken item) must rethrow this exception; if they swallow
 * it, the next TaskContext::heartbeat() throws it again.
 */
abstract class TaskInterruptedException extends \RuntimeException
{
}
