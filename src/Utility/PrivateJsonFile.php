<?php

declare(strict_types=1);

namespace Photobooth\Utility;

/**
 * Writes a protected file as a whole, so a power cut leaves the old or the new content, never half of it.
 */
final class PrivateJsonFile
{
    public static function read(string $path): array
    {
        return (new ProtectedJsonFile($path))->read();
    }

    /**
     * Callers that read the old content first hold a lock of their own.
     */
    public static function write(string $path, #[\SensitiveParameter] array $data): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Failed to create ' . $directory);
        }
        $temporaryFile = $directory . DIRECTORY_SEPARATOR . 'new-' . bin2hex(random_bytes(8)) . '.php';
        try {
            // Nobody else may read the file, not even for a moment.
            if (!@touch($temporaryFile)) {
                throw new \RuntimeException('Failed to write to ' . $directory);
            }
            @chmod($temporaryFile, 0600);
            (new ProtectedJsonFile($temporaryFile))->update(static fn (): array => $data);
            if (!@rename($temporaryFile, $path)) {
                throw new \RuntimeException('Failed to save ' . $path);
            }
        } finally {
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
        }
    }
}
