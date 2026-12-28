<?php

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Utility\FileUtility;
use Photobooth\Utility\ProtectedJsonFile;

/**
 * Remembers what the booth already did, so a retried request returns the first
 * photo or strip instead of making another one.
 */
class CaptureResultService
{
    private const MAX_AGE_SECONDS = 86400;

    private string $directory;

    public function __construct()
    {
        $this->directory = FolderEnum::VAR->absolute() . DIRECTORY_SEPARATOR . 'captures';
    }

    /**
     * Run the capture once per ID. A repeated ID waits for a running capture.
     * Failed captures are not remembered and can be retried.
     *
     * @param callable(): array $capture
     */
    public function run(string $captureId, callable $capture): array
    {
        if (preg_match('/^[A-Za-z0-9-]{16,64}$/D', $captureId) !== 1) {
            throw new \InvalidArgumentException('Invalid capture ID.');
        }

        FileUtility::createDirectory($this->directory);
        $this->removeExpired();

        return $this->getFile($captureId)->update(static fn (array $result): array => $result !== [] ? $result : $capture());
    }

    /**
     * The result of the last processing of a photo, if this request only repeats it.
     * Hold the lock of the photo (FileLock) while calling this.
     *
     * It is a repeat when the same request was sent before the last one was done,
     * or when the files it needs are already used up. Otherwise the same request
     * is a new one, for example after the settings were changed.
     *
     * @param array<string, mixed> $request What decides how the photo looks
     */
    public function findProcessed(string $photo, array $request, float $startedAt, bool $canProcess): ?array
    {
        try {
            $last = $this->getFile('processed:' . $photo)->read();
        } catch (\RuntimeException) {
            return null;
        }
        if ($last === [] || $last['request'] !== $request || ($canProcess && $startedAt > $last['finished'])) {
            return null;
        }

        return $last['result'];
    }

    /**
     * @param array<string, mixed> $request
     */
    public function rememberProcessed(string $photo, array $request, array $result): void
    {
        try {
            FileUtility::createDirectory($this->directory);
            $this->removeExpired();
            $this->getFile('processed:' . $photo)->update(static fn (): array => [
                'request' => $request,
                'finished' => microtime(true),
                'result' => $result,
            ]);
        } catch (\Exception $e) {
            // The photo is saved. Only a repeated request would notice.
            LoggerService::getInstance()->getLogger('main')->error('Could not remember a processed photo.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Whether something was already counted or done for a photo. Hold the lock of the photo (FileLock)
     * from here until markDone().
     */
    public function isDone(string $what, string $photo): bool
    {
        return is_file($this->getPath($what . ':' . $photo));
    }

    public function markDone(string $what, string $photo): void
    {
        try {
            FileUtility::createDirectory($this->directory);
            // Only its existence counts.
            $isMarked = @touch($this->getPath($what . ':' . $photo));
        } catch (\Exception) {
            $isMarked = false;
        }
        if (!$isMarked) {
            // The photo is fine. At worst, it is counted again.
            LoggerService::getInstance()->getLogger('main')->error('Could not remember what was counted for a photo.', ['what' => $what]);
        }
    }

    private function getFile(string $key): ProtectedJsonFile
    {
        return new ProtectedJsonFile($this->getPath($key));
    }

    private function getPath(string $key): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.php';
    }

    private function removeExpired(): void
    {
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
            $modified = @filemtime($file);
            if ($modified !== false && $modified < time() - self::MAX_AGE_SECONDS) {
                @unlink($file);
            }
        }
    }
}
