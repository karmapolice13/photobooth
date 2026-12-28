<?php

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Utility\EventList;

/**
 * Class DatabaseManager
 *
 * Manages the database, including adding and deleting files.
 *
 * The shop and each event have their own list. It shows only their photos. A photo that is added or deleted finds its
 * list by its name (EventList), because the event may have changed since it was taken.
 */
class DatabaseManagerService
{
    public string $databaseFile = '';
    public string $imageDirectory = '';

    /**
     * @param string|null $list Name of the list. Without it, that of the running event or of the shop.
     */
    public function __construct(?string $list = null)
    {
        $list ??= ConfigurationService::getInstance()->getConfiguration()['database']['file'];
        $this->databaseFile = self::getPath($list);
        $this->imageDirectory = FolderEnum::IMAGES->absolute();
    }

    public static function forShop(): self
    {
        return new self(ConfigurationService::getInstance()->getShopConfiguration()['database']['file']);
    }

    public static function forEvent(string $id): self
    {
        return new self(EventList::getName($id));
    }

    private static function getPath(string $list): string
    {
        return FolderEnum::DATA->absolute() . DIRECTORY_SEPARATOR . $list . '.txt';
    }

    private function getEventId(): ?string
    {
        return EventList::getIdOfList(basename($this->databaseFile, '.txt'));
    }

    private function isInThisList(string $file): bool
    {
        return EventList::getIdOfFile($file) === $this->getEventId();
    }

    /**
     * This list, or the one that the photo belongs to.
     */
    private function getListOf(string $file): self
    {
        if ($this->isInThisList($file)) {
            return $this;
        }
        $id = EventList::getIdOfFile($file);

        return $id === null ? self::forShop() : self::forEvent($id);
    }

    /**
     * Get the list of files from the database file.
     */
    public function getContentFromDB(): array
    {
        // check if the database file is defined and non-empty
        if (empty($this->databaseFile)) {
            throw new \Exception('Database not defined.');
        }

        try {
            // get data from database
            if (file_exists($this->databaseFile)) {
                $data = file_get_contents($this->databaseFile);
                if ($data === false) {
                    throw new \Exception('Failed to read file: ' . $this->databaseFile);
                }
                $decodedData = json_decode($data, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw new \Exception('Failed to decode JSON: ' . json_last_error_msg());
                }

                // An older version of the booth may have put photos of an event into the list of the shop.
                return is_array($decodedData) ? array_values(array_filter($decodedData, fn (mixed $name): bool => $this->isInThisList((string) $name))) : [];
            } else {
                throw new \Exception('File not found: ' . $this->databaseFile);
            }
        } catch (\Exception $e) {
            // do nothing
        }

        return [];
    }

    /**
     * Get the list of images from the images directory.
     */
    public function getFilesFromDirectory(): array
    {
        // check if the directory is defined and non-empty
        if (empty($this->imageDirectory)) {
            throw new \Exception('Directory not defined.');
        }

        try {
            // open the directory
            $dh = opendir($this->imageDirectory);
            if ($dh === false) {
                throw new \Exception('Failed to open directory: ' . $this->imageDirectory);
            }

            // read the files in the directory
            $files = [];
            while (false !== ($filename = readdir($dh))) {
                $files[] = $filename;
            }
            closedir($dh);

            // filter the files to include only images with .jpg or .jpeg extensions
            $images = preg_grep('/\.(jpg|jpeg)$/i', $files);
            if ($images === false) {
                return [];
            }

            return array_filter($images, $this->isInThisList(...));
        } catch (\Exception $e) {
            // do nothing
        }

        return [];
    }

    /**
     * @return list<array{name: string, time: int}> Newest first
     */
    public function getLatestPhotos(int $limit, bool $useDatabase = true): array
    {
        if ($useDatabase) {
            // New photos are added at the end.
            $names = array_reverse($this->getContentFromDB());
        } else {
            $times = [];
            foreach ($this->getFilesFromDirectory() as $name) {
                $times[$name] = (int) @filemtime($this->imageDirectory . DIRECTORY_SEPARATOR . $name);
            }
            arsort($times);
            $names = array_keys($times);
        }

        $photos = [];
        foreach ($names as $name) {
            $file = $this->imageDirectory . DIRECTORY_SEPARATOR . $name;
            if (preg_match('/\.jpe?g$/i', (string) $name) === 1 && is_file($file)) {
                $photos[] = ['name' => (string) $name, 'time' => (int) filemtime($file)];
            }
            if (count($photos) >= $limit) {
                break;
            }
        }

        return $photos;
    }

    /**
     * Execute a callback while holding an exclusive lock on the database file.
     */
    private function withLock(callable $callback): void
    {
        $lockPath = $this->databaseFile . '.lock';
        $handle = fopen($lockPath, 'c+');
        if ($handle === false) {
            throw new \Exception('Failed to open database lock file: ' . $lockPath);
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \Exception('Failed to lock database file: ' . $lockPath);
            }
            $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Atomically write encoded JSON content to the database file.
     */
    private function writeDatabaseAtomically(string $encoded): void
    {
        $tmpFile = $this->databaseFile . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmpFile, $encoded) === false) {
            @unlink($tmpFile);
            throw new \Exception('Failed to write database temp file: ' . $tmpFile);
        }
        if (!rename($tmpFile, $this->databaseFile)) {
            @unlink($tmpFile);
            throw new \Exception('Failed to replace database file: ' . $this->databaseFile);
        }
    }

    /**
     * Append a new content by name to the database file.
     */
    public function appendContentToDB(string $content): void
    {
        if (!$content) {
            throw new \Exception('Invalid content.');
        }
        $list = $this->getListOf($content);
        if ($list !== $this) {
            $list->appendContentToDB($content);

            return;
        }

        // check if the database file is defined and non-empty
        if (empty($this->databaseFile)) {
            throw new \Exception('Database not defined.');
        }

        $this->withLock(function () use ($content): void {
            $currContent = $this->getContentFromDB();

            if (!in_array($content, $currContent)) {
                $currContent[] = $content;
                $encoded = json_encode($currContent);
                if ($encoded === false) {
                    throw new \Exception('Failed to encode database content to JSON: ' . json_last_error_msg());
                }
                $this->writeDatabaseAtomically($encoded);
            }
        });
    }

    /**
     * Delete an entry by name from the database file.
     */
    public function deleteContentFromDB(string $content): void
    {
        if (!$content) {
            throw new \Exception('Invalid filename.');
        }
        $list = $this->getListOf($content);
        if ($list !== $this) {
            $list->deleteContentFromDB($content);

            return;
        }

        // check if the database file is defined and non-empty
        if (empty($this->databaseFile)) {
            throw new \Exception('Database not defined.');
        }

        $this->withLock(function () use ($content): void {
            $currContent = $this->getContentFromDB();

            if (in_array($content, $currContent)) {
                unset($currContent[array_search($content, $currContent)]);
                $encoded = json_encode(array_values($currContent));
                if ($encoded === false) {
                    throw new \Exception('Failed to encode database content to JSON: ' . json_last_error_msg());
                }
                $this->writeDatabaseAtomically($encoded);
            }

            if (file_exists($this->databaseFile) && empty($currContent)) {
                unlink($this->databaseFile);
            }
        });
    }

    /**
     * Delete several entries at once. Names that are not in the list do no harm. The list stays, also when it is empty.
     *
     * @param list<string> $names
     */
    public function deleteContentsFromDB(array $names): void
    {
        $this->withLock(function () use ($names): void {
            $content = $this->getContentFromDB();
            $kept = array_values(array_diff($content, $names));
            if (count($kept) !== count($content)) {
                $this->writeDatabaseAtomically(json_encode($kept, JSON_THROW_ON_ERROR));
            }
        });
    }

    /**
     * Delete the database file under exclusive lock and remove the lock file afterwards.
     */
    public function clearDB(): bool
    {
        if (empty($this->databaseFile)) {
            throw new \Exception('Database not defined.');
        }

        $deleted = false;
        $this->withLock(function () use (&$deleted): void {
            if (is_file($this->databaseFile)) {
                $deleted = unlink($this->databaseFile);
            }
        });

        $lockPath = $this->databaseFile . '.lock';
        if (is_file($lockPath)) {
            @unlink($lockPath);
        }

        return $deleted;
    }

    /**
     * Check if an content exists in the database file.
     */
    public function isInDB(string $content): bool
    {
        if (!$content) {
            throw new \Exception('Invalid filename.');
        }

        // check if the database file is defined and non-empty
        if (empty($this->databaseFile)) {
            throw new \Exception('Database not defined.');
        }

        $currContent = $this->getContentFromDB();

        return in_array($content, $currContent);
    }

    /**
     * Returns the size of the database file in bytes.
     */
    public function getDBSize(): int
    {
        if (file_exists($this->databaseFile)) {
            return (int) filesize($this->databaseFile);
        }
        return 0;
    }

    /**
     * Rebuilds the image database by scanning the image directory and creating a new database
     * file with the names of all files sorted by modification time.
     *
     * @return string The string "success" if the database was rebuilt successfully, or "error"
     *                if an error occurred during the rebuilding process.
     */
    public function rebuildDB(): string
    {
        // check if the database file is defined and non-empty
        if (empty($this->databaseFile)) {
            throw new \Exception('Database not defined.');
        }

        // check if the file directory is defined and non-empty
        if (empty($this->imageDirectory)) {
            throw new \Exception('File directory not defined.');
        }

        $output = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->imageDirectory, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS)) as $value) {
            if ($value->isFile() && $this->isInThisList($value->getFilename()) && strtolower(pathinfo($value->getFilename(), PATHINFO_EXTENSION)) === 'jpg') {
                $output[] = [$value->getMTime(), $value->getFilename()];
            }
        }

        if (!empty($output)) {
            usort($output, function ($a, $b) {
                return $a[0] <=> $b[0];
            });
        }

        try {
            $filenames = array_column($output, 1);
            $jsonData = json_encode($filenames);
            if ($jsonData === false) {
                throw new \Exception('Error: Failed to encode filenames to JSON.');
            }

            $this->withLock(function () use ($jsonData): void {
                $this->writeDatabaseAtomically($jsonData);
            });

            return 'success';
        } catch (\Exception $e) {
            return 'error';
        }
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
