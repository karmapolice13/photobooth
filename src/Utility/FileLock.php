<?php

namespace Photobooth\Utility;

/**
 * Lets only one PHP request at a time do a job. Others wait for their turn.
 *
 * The lock ends with release(), when the object is destroyed, or when the
 * request ends for any reason.
 */
final class FileLock
{
    private const PHOTO_LOCKS = 64;

    /** @param resource $handle */
    private function __construct(private $handle)
    {
    }

    public static function acquire(string $name): self
    {
        return self::open($name, LOCK_EX) ?? throw new \RuntimeException('Failed to lock ' . $name);
    }

    /**
     * Null while someone else has the lock. For jobs that nobody waits for.
     */
    public static function tryAcquire(string $name): ?self
    {
        return self::open($name, LOCK_EX | LOCK_NB);
    }

    /**
     * @param int<0, 7> $operation
     */
    private static function open(string $name, int $operation): ?self
    {
        if (preg_match('/^[a-z0-9-]+$/D', $name) !== 1) {
            throw new \InvalidArgumentException('Invalid lock name.');
        }
        $directory = PathUtility::getAbsolutePath('var/run');
        FileUtility::createDirectory($directory);
        $handle = @fopen($directory . DIRECTORY_SEPARATOR . $name . '.lock', 'c');
        if ($handle === false) {
            throw new \RuntimeException('Failed to lock ' . $name);
        }

        return flock($handle, $operation) ? new self($handle) : null;
    }

    /**
     * The one lock for a photo or for all files of a collage. Take only one at a time.
     *
     * Photos share a fixed number of lock files. These are never deleted, because
     * deleting a lock file while others wait for it would let two requests in.
     */
    public static function acquireForPhoto(string $file): self
    {
        return self::acquire(self::getPhotoLock($file));
    }

    public static function tryAcquireForPhoto(string $file): ?self
    {
        return self::tryAcquire(self::getPhotoLock($file));
    }

    private static function getPhotoLock(string $file): string
    {
        $name = strtolower(pathinfo($file, PATHINFO_FILENAME));

        return 'photo-' . crc32($name) % self::PHOTO_LOCKS;
    }

    public function release(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
