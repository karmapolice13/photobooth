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
        if (preg_match('/^[a-z0-9-]+$/D', $name) !== 1) {
            throw new \InvalidArgumentException('Invalid lock name.');
        }
        $directory = PathUtility::getAbsolutePath('var/run');
        FileUtility::createDirectory($directory);
        $handle = @fopen($directory . DIRECTORY_SEPARATOR . $name . '.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('Failed to lock ' . $name);
        }

        return new self($handle);
    }

    /**
     * The one lock for a photo or for all files of a collage. Take only one at a time.
     *
     * Photos share a fixed number of lock files. These are never deleted, because
     * deleting a lock file while others wait for it would let two requests in.
     */
    public static function acquireForPhoto(string $file): self
    {
        $name = strtolower(pathinfo($file, PATHINFO_FILENAME));

        return self::acquire('photo-' . crc32($name) % self::PHOTO_LOCKS);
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
