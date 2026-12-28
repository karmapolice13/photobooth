<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Environment;

/**
 * Finds and deletes the photos of guests with all their copies, for the photo cleanup.
 *
 * All files of one photo or strip form a group with the name of the photo as its key. Only names that the booth
 * itself gives count, so demo pictures, .htaccess, and own pictures with any other name are never touched.
 * Links, junctions, and folders inside the photo folders are never touched or followed either.
 */
final class GuestPhotos
{
    private const IMAGES = 'data/images';
    /** Single photos of a strip, printed sheets, and originals are in these, too. Folders inside do not count. */
    private const FOLDERS = [
        self::IMAGES,
        'data/thumbs',
        'data/print',
        'data/tmp',
        'data/tmp/deleted',
        'data/test',
        'data/qrcodes',
        // Copies that versions with a green screen made
        'data/keying',
    ];
    /** The random and the date-based names of Image::createNewFilename(), and the names of the test pages */
    private const NAME = '(?:[0-9a-f]{32}|\d{8}_\d{6}(?:_[0-9a-f]{12}|_\d{1,3})?)';
    /** Pictures of a video, number of a single photo, AI style of older versions, printed sheet, archived copy, test text */
    private const ENDING = '(?:\.mp4(?:-\d\d|-collage)?)?(?:-\d{1,2})?(?:_ai_[a-z0-9-]+)?(?:-[0-9a-f]{32})?(?:-[0-9a-f]{13})?(?:-text)?';

    private readonly string $root;
    private readonly string $pattern;

    /**
     * @param list<string> $prefixes Names of the gallery lists. Photos start with it if it is not "db".
     */
    public function __construct(array $prefixes)
    {
        $this->root = self::normalize((string) realpath(PathUtility::getRootPath()));
        $names = implode('|', array_map(static fn (string $prefix): string => preg_quote($prefix, '/') . '_', $prefixes));
        $this->pattern = '/^((?:' . $names . ')?' . self::NAME . ')' . self::ENDING . '\.(?i:jpe?g|png|gif|webp|bmp|svg|mp4)$/D';
    }

    /**
     * The key of the photo that a file belongs to, or null if it is not a photo of a guest.
     */
    public function getKey(string $name): ?string
    {
        return preg_match($this->pattern, $name, $match) === 1 ? $match[1] : null;
    }

    /**
     * @return array<string, list<string>> Files like "data/images/name.jpg" by key, finished photos first
     */
    public function findAll(): array
    {
        $groups = [];
        foreach (self::FOLDERS as $folder) {
            if (!$this->isRealFolder($folder)) {
                continue;
            }
            $directory = @opendir($this->root . '/' . $folder);
            if ($directory === false) {
                throw new \RuntimeException('Failed to read ' . $folder);
            }
            while (($name = readdir($directory)) !== false) {
                $key = $this->getKey($name);
                if ($key !== null) {
                    $groups[$key][] = $folder . '/' . $name;
                }
            }
            closedir($directory);
        }

        return $groups;
    }

    /**
     * @return list<string> Photo folders that lead to another place. Their photos are left alone.
     */
    public function getLinkedFolders(): array
    {
        return array_values(array_filter(self::FOLDERS, fn (string $folder): bool => file_exists($this->root . '/' . $folder) && !$this->isRealFolder($folder)));
    }

    /**
     * The date of the finished photo. A new print or a copy does not make it younger. Without it, the newest
     * file that is left counts.
     *
     * @param list<string> $files
     */
    public function getDate(array $files): ?int
    {
        foreach ([array_filter($files, self::isImage(...)), $files] as $group) {
            $dates = array_filter(array_map($this->getModified(...), $group), is_int(...));
            if ($dates !== []) {
                return max($dates);
            }
        }

        return null;
    }

    /**
     * Null if it is not there, or not a normal file.
     *
     * @phpstan-impure
     */
    public function getModified(string $file): ?int
    {
        $path = $this->root . '/' . $file;
        clearstatcache(true, $path);
        $status = @lstat($path);

        return $status !== false && ($status['mode'] & 0170000) === 0100000 ? $status['mtime'] : null;
    }

    /**
     * Like basename(), which drops umlauts at the start of a name in some languages of the system.
     */
    public static function getName(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return substr($path, (int) strrpos('/' . $path, '/'));
    }

    public static function isImage(string $file): bool
    {
        return dirname($file) === self::IMAGES;
    }

    /**
     * Deletes the finished photo first. If Windows holds it open, the other files stay, so the photo stays complete.
     *
     * @param list<string> $files
     * @return string|null The file that could not be deleted
     */
    public function delete(array $files): ?string
    {
        usort($files, static fn (string $a, string $b): int => self::isImage($b) <=> self::isImage($a));
        $failed = null;
        foreach ($files as $file) {
            // The list may be from before a restart, so everything is checked again.
            if ($this->getKey(self::getName($file)) === null || !$this->isRealFolder(dirname($file)) || $this->getModified($file) === null) {
                continue;
            }
            if (!@unlink($this->root . '/' . $file) && $this->getModified($file) !== null) {
                $failed ??= $file;
                if (self::isImage($file)) {
                    return $failed;
                }
            }
        }

        return $failed;
    }

    /**
     * Also for the path of a photo in the cache of the gallery.
     */
    public static function getPath(string $file): string
    {
        return PathUtility::getAbsolutePath(dirname($file)) . DIRECTORY_SEPARATOR . self::getName($file);
    }

    private function isRealFolder(string $folder): bool
    {
        $path = realpath($this->root . '/' . $folder);
        if (!in_array($folder, self::FOLDERS, true) || $path === false || !is_dir($path)) {
            return false;
        }
        $expected = $this->root . '/' . $folder;

        return Environment::isWindows() ? strcasecmp(self::normalize($path), $expected) === 0 : $path === $expected;
    }

    private static function normalize(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
