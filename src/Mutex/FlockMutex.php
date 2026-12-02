<?php

declare(strict_types=1);

namespace App\Mutex;

/**
 * The lock is held by the kernel for as long as the process lives, so it
 * never expires and a crashed process never leaves a stale lock. $ttlSeconds
 * is only recorded in the lock file metadata (see FlockLock); interrupting a
 * task that makes no progress is handled by App\Scheduling\TaskWatchdog.
 *
 * Lock files must never be deleted while in use, see FlockLock::handlePointsTo().
 */
final class FlockMutex implements Mutex
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(private readonly string $directory)
    {
    }

    public function tryAcquire(string $key, int $ttlSeconds): ?Lock
    {
        $path = $this->directory . '/' . sha1($key) . '.lock';

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            // c+: read/write without truncating, so a contender never wipes the holder's metadata
            // e:  close-on-exec, so child processes started by the task do not inherit the lock
            $handle = @fopen($path, 'c+e');
            if ($handle === false) {
                throw new MutexException("Cannot open lock file $path");
            }

            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);

                return null;
            }

            // The file may have been deleted between fopen() and flock(); the lock would then
            // be held on an orphaned inode. Try again with the file that is now at $path.
            if (!FlockLock::handlePointsTo($handle, $path)) {
                fclose($handle);
                continue;
            }

            $lock = new FlockLock($key, $path, $handle);
            $lock->refresh($ttlSeconds);

            return $lock;
        }

        throw new MutexException("Lock file $path keeps being replaced, cannot acquire lock");
    }
}
