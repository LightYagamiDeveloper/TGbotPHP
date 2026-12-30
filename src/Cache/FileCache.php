<?php

declare(strict_types=1);

namespace TGbotPHP\Cache;

use JsonException;
use TGbotPHP\Exceptions\StorageException;
use TGbotPHP\Support\GuardedCall;
use TGbotPHP\Support\Platform\PlatformGuard;
use TGbotPHP\Support\SafeFileRemover;
use TGbotPHP\Support\Value;

/**
 * Filesystem cache that persists between requests.
 *
 * Entries are stored as JSON with an explicit envelope: no PHP object is ever
 * reconstructed from the file, so a tampered entry cannot execute code.
 * Keep the directory outside the web root.
 *
 * put(), forget(), the removal of an expired entry and prune() all take the
 * same per-key lock that update() holds. Otherwise a read could unlink a file
 * that a concurrent update has just replaced.
*/
class FileCache extends FileCacheBase
{
    /**
     * @param string $directory Directory to create and use for cache files
     *
     * @throws StorageException When the directory cannot be created or written
     */
    public function __construct(string $directory)
    {
        if (
            !is_dir($directory)
            && GuardedCall::run(static fn(): bool => mkdir($directory, 0700, true)) !== true
            && !is_dir($directory)
        ) {
            throw new StorageException("Unable to create cache directory: $directory");
        }

        if (!is_writable($directory)) {
            throw new StorageException("Cache directory is not writable: $directory");
        }

        // mkdir(..., 0700) only applies to a directory created here: one that
        // already existed may be group- or world-accessible. Tighten it to
        // owner-only on every use (POSIX 0700 / Windows owner-only ACL).
        PlatformGuard::current()->restrictDirectory($directory);

        $this->directory = rtrim($directory, '/\\');
    }

    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->read($key);

        return $entry !== null ? $entry['value'] : $default;
    }

    #[\Override]
    public function put(string $key, mixed $value, ?int $ttl = null): void
    {
        $this->lock($key);

        try {
            $this->store($key, $value, $ttl);
        } finally {
            $this->unlock($key);
        }
    }

    /**
     * Hold an exclusive lock while the callback runs, so concurrent processes
     * updating the same key wait for each other.
     */
    #[\Override]
    public function update(string $key, callable $callback, ?int $ttl = null): mixed
    {
        $this->lock($key);

        try {
            $value = $callback($this->get($key));

            if ($value === null) {
                $this->forget($key);

                return null;
            }

            $this->put($key, $value, $ttl);

            return $value;
        } finally {
            $this->unlock($key);
        }
    }

    #[\Override]
    public function forget(string $key): void
    {
        $this->lock($key);

        try {
            SafeFileRemover::remove([$this->path($key)], $this->directory);
        } finally {
            $this->unlock($key);
        }
    }

    #[\Override]
    public function flush(): void
    {
        // Never unlink lock files: flock() protects an inode, not its pathname.
        // A concurrent writer could otherwise lock a new inode at the same path.
        SafeFileRemover::remove($this->files(self::ENTRY_SUFFIX), $this->directory);
    }

    #[\Override]
    public function has(string $key): bool
    {
        return $this->read($key) !== null;
    }

    /**
     * Remove expired entries and entries that cannot be decoded.
     *
     * @return int Number of removed entries
     */
    public function prune(): int
    {
        $removed = 0;

        foreach ($this->files(self::ENTRY_SUFFIX) as $file) {
            $stripe = self::stripeOf(basename($file));

            if ($stripe === null) {
                continue;
            }

            $this->lockStripe($stripe);

            try {
                if (!is_file($file)) {
                    continue;
                }

                $contents = GuardedCall::run(static fn(): string|false => file_get_contents($file));
                $entry = $this->decode(is_string($contents) ? $contents : '');

                if ($entry === null || self::isExpired($entry)) {
                    SafeFileRemover::remove([$file], $this->directory);
                    $removed++;
                }
            } finally {
                $this->unlockStripe($stripe);
            }
        }

        return $removed;
    }

    /**
     * @return array{expires: ?int, value: mixed}|null Decoded entry or null when missing/expired
     */
}
