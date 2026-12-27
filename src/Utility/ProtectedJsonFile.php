<?php

namespace Photobooth\Utility;

/**
 * JSON storage for private data inside the web root.
 *
 * The file must use the .php extension. Its first line ends the script, so a
 * direct request returns nothing on any web server that runs Photobooth.
 */
final class ProtectedJsonFile
{
    private const GUARD = "<?php exit; ?>\n";

    public function __construct(private readonly string $path)
    {
        if (!str_ends_with($path, '.php')) {
            throw new \InvalidArgumentException('Protected files need the .php extension: ' . $path);
        }
    }

    public function read(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $handle = @fopen($this->path, 'rb');
        if ($handle === false || !flock($handle, LOCK_SH)) {
            throw new \RuntimeException('Failed to read ' . $this->path);
        }
        try {
            return $this->decode($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Replace the data while holding an exclusive lock. Other callers wait.
     * Nothing is written when the callback throws or returns the same data.
     *
     * @param callable(array): array $callback
     */
    public function update(callable $callback): array
    {
        $handle = @fopen($this->path, 'c+b');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('Failed to open ' . $this->path);
        }
        try {
            $current = $this->decode($handle);
            $data = $callback($current);
            if ($data !== $current) {
                $content = self::GUARD . json_encode($data, JSON_THROW_ON_ERROR | JSON_HEX_TAG);
                rewind($handle);
                if (fwrite($handle, $content) !== strlen($content) || !ftruncate($handle, strlen($content)) || !fflush($handle)) {
                    throw new \RuntimeException('Failed to write ' . $this->path);
                }
            }

            return $data;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     */
    private function decode($handle): array
    {
        $content = (string) stream_get_contents($handle);
        if ($content === '') {
            return [];
        }
        if (!str_starts_with($content, self::GUARD)) {
            throw new \RuntimeException('Unexpected content in ' . $this->path);
        }
        $data = json_decode(substr($content, strlen(self::GUARD)), true);
        if (!is_array($data)) {
            throw new \RuntimeException('Failed to decode ' . $this->path);
        }

        return $data;
    }
}
