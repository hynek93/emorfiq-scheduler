<?php

declare(strict_types=1);

namespace App\Mutex;

/**
 * A flock lock cannot expire: the kernel holds it for as long as the file
 * handle is open, i.e. at most as long as the process lives. refresh()
 * therefore does not extend anything here; it:
 *  - verifies the lock is still really held (not released, lock file not
 *    deleted or replaced in the meantime),
 *  - writes diagnostic metadata (pid, host, last heartbeat, deadline) to the
 *    lock file, so it is visible who holds the lock and whether it makes progress.
 *
 * Enforcing the TTL (interrupting a task without progress) is the job of the
 * caller, see App\Scheduling\TaskWatchdog.
 */
final class FlockLock implements Lock
{
    private readonly \DateTimeImmutable $acquiredAt;

    /**
     * @param resource $handle open handle with an exclusive flock already acquired
     */
    public function __construct(
        private readonly string $key,
        private readonly string $path,
        private mixed $handle,
    ) {
        $this->acquiredAt = new \DateTimeImmutable();
    }

    public function key(): string
    {
        return $this->key;
    }

    public function refresh(int $ttlSeconds): void
    {
        if ($this->handle === null) {
            throw new LockLostException("Lock {$this->key} has already been released");
        }

        if (!self::handlePointsTo($this->handle, $this->path)) {
            throw new LockLostException(
                "Lock file {$this->path} for {$this->key} was deleted or replaced; another process may hold the lock now",
            );
        }

        $this->writeMetadata($ttlSeconds);
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }

        // Clear metadata while still holding the lock, so a stale holder is never displayed.
        ftruncate($this->handle, 0);
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }

    /**
     * Whether the open handle still refers to the file at $path. If the lock
     * file was deleted (or deleted and recreated), the flock is held on an
     * orphaned inode and another process can lock the new file at $path.
     *
     * @internal
     * @param resource $handle
     */
    public static function handlePointsTo(mixed $handle, string $path): bool
    {
        clearstatcache(true, $path);
        $onDisk = @stat($path);
        $held = fstat($handle);

        return $onDisk !== false
            && $held !== false
            && $onDisk['dev'] === $held['dev']
            && $onDisk['ino'] === $held['ino'];
    }

    /**
     * Best effort: the content is informational only, the lock itself is the flock.
     *
     * @param positive-int $ttlSeconds
     */
    private function writeMetadata(int $ttlSeconds): void
    {
        $now = new \DateTimeImmutable();

        $content = json_encode([
            'key' => $this->key,
            'pid' => getmypid(),
            'host' => gethostname(),
            'acquiredAt' => $this->acquiredAt->format(DATE_ATOM),
            'refreshedAt' => $now->format(DATE_ATOM),
            'expiresAt' => $now->modify("+{$ttlSeconds} seconds")->format(DATE_ATOM),
        ], JSON_THROW_ON_ERROR) . "\n";

        ftruncate($this->handle, 0);
        rewind($this->handle);
        fwrite($this->handle, $content);
        fflush($this->handle);
    }
}
