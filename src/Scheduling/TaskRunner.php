<?php

declare(strict_types=1);

namespace App\Scheduling;

use App\Mutex\LockLostException;
use App\Mutex\Mutex;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

final class TaskRunner
{
    public function __construct(
        private readonly TaskRegistry $registry,
        private readonly Mutex $mutex,
        private readonly ContainerInterface $container,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly TaskWatchdog $watchdog,
    ) {
    }

    public function run(string $taskId): TaskResult
    {
        $task = $this->registry->get($taskId);

        $lock = null;
        if ($task->overlap === OverlapPolicy::Skip) {
            $lock = $this->mutex->tryAcquire("task:{$task->id}", $task->lockTtlSeconds);
            if ($lock === null) {
                $this->logger->info('Task skipped, previous run still in progress', ['task' => $task->id]);

                return TaskResult::Skipped;
            }
        }

        $startedAt = $this->clock->now();

        try {
            if (!$this->watchdog->start($task->id, $task->lockTtlSeconds)) {
                $this->logger->warning(
                    'ext-pcntl not available, task runs without the progress watchdog; only the hard max runtime applies',
                    ['task' => $task->id],
                );
            }

            /** @var TaskHandler $handler */
            $handler = $this->container->get($task->handler);
            $context = new TaskContext(
                $task->id,
                $task->parameters,
                $startedAt,
                $lock,
                $this->watchdog,
                $task->lockTtlSeconds,
            );

            $this->logger->info('Task started', ['task' => $task->id]);
            $handler->handle($context);
            $this->watchdog->stop();
            $this->logger->info('Task finished', ['task' => $task->id, 'durationSeconds' => $this->durationSince($startedAt)]);

            return TaskResult::Succeeded;
        } catch (TaskInterruptedException|LockLostException $e) {
            $this->logger->error('Task interrupted', [
                'task' => $task->id,
                'reason' => $e->getMessage(),
                'durationSeconds' => $this->durationSince($startedAt),
            ]);

            return TaskResult::Failed;
        } catch (\Throwable $e) {
            $this->logger->error('Task failed', [
                'task' => $task->id,
                'exception' => $e,
                'durationSeconds' => $this->durationSince($startedAt),
            ]);

            return TaskResult::Failed;
        } finally {
            $this->watchdog->stop();
            $lock?->release();
        }
    }

    private function durationSince(\DateTimeImmutable $startedAt): float
    {
        return round((float) $this->clock->now()->format('U.u') - (float) $startedAt->format('U.u'), 3);
    }
}
