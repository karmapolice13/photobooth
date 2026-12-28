<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Enum\FolderEnum;
use Photobooth\Service\LoggerService;

/**
 * The files of the paper counter and the daily summary in data/counts. An update of the booth moves this
 * folder to the new version, and Backup Booth copies it.
 *
 * Every read and write runs in change() or count(), because Windows cannot replace a file that is open.
 */
final class CountStore
{
    /**
     * Nothing inside may take another lock.
     */
    private const LOCK = 'counts';

    /**
     * @template T
     * @param callable(): T $job
     * @return T
     */
    public static function change(callable $job): mixed
    {
        $lock = FileLock::acquire(self::LOCK);
        try {
            return $job();
        } finally {
            $lock->release();
        }
    }

    /**
     * Like change(), but a problem is only logged. No strip and no print may fail because of a count.
     *
     * @template T
     * @param callable(): T $job
     * @return T|null
     */
    public static function count(string $what, callable $job): mixed
    {
        try {
            return self::change($job);
        } catch (\Throwable $e) {
            LoggerService::getInstance()->getLogger('main')->error('A count was lost.', ['count' => $what, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public static function getPath(string $name): string
    {
        return FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . 'counts' . DIRECTORY_SEPARATOR . $name . '.php';
    }

    /**
     * @return array<string, mixed>|null Empty without a file, and null if the file is damaged
     */
    public static function read(string $name): ?array
    {
        $path = self::getPath($name);
        if (!is_file($path)) {
            return [];
        }
        try {
            // An empty file is never written, so it is damaged too.
            return PrivateJsonFile::read($path) ?: null;
        } catch (\RuntimeException $e) {
            if (@file_get_contents($path) === false) {
                // Only out of reach at the moment. What it holds may be fine.
                throw $e;
            }

            return null;
        }
    }

    /**
     * @param array<string, mixed> $data Not empty
     */
    public static function write(string $name, array $data): void
    {
        $path = self::getPath($name);
        PrivateJsonFile::write($path, $data);

        $directory = dirname($path);
        // Second layer for Apache. The files protect themselves.
        if (!is_file($directory . '/.htaccess')) {
            @file_put_contents($directory . '/.htaccess', "Require all denied\n");
        }
        // Left over from a power cut. Nobody else writes while the lock is held.
        foreach (glob($directory . '/new-*.php') ?: [] as $file) {
            @unlink($file);
        }
    }
}
