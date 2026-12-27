<?php

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Utility\FileUtility;
use Photobooth\Utility\ProtectedJsonFile;

/**
 * Remembers the result of each capture ID, so a retried request returns the
 * first photo instead of taking another one.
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

        $file = new ProtectedJsonFile($this->directory . DIRECTORY_SEPARATOR . hash('sha256', $captureId) . '.php');

        return $file->update(static fn (array $result): array => $result !== [] ? $result : $capture());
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
