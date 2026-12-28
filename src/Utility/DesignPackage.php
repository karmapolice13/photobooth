<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Exception\DesignPackageException;

/**
 * A design as one ZIP file: a JSON file and its pictures, all at the top level.
 * docs/workflow.md (Contract: design files) has the rules. It knows nothing about the content of the JSON file.
 *
 * Reading:
 *     $package = DesignPackage::open($upload, 'strip.json', 2);
 *     $data = $package->data;                              // still has to be checked
 *     $package->expectPictures([$data['templateImage']]);  // nothing is missing, nothing is left over
 *     $package->extract($data['templateImage'], $target);  // then open the picture and save it again
 *
 * Writing:
 *     $zip = DesignPackage::create('strip.json', $data, ['template.png' => $content]);
 *
 * open() checks all names and sizes before anything is unpacked. extract() writes to the given path only, never to
 * a name from the ZIP. A ZIP made by hand may have one folder around the files, and the extra files of macOS and
 * Windows are ignored.
 */
final class DesignPackage
{
    /** As upload_max_filesize in resources/windows/php.ini */
    public const MAX_BYTES = 67108864;
    public const MAX_UNPACKED_BYTES = 134217728;
    public const MAX_PICTURE_BYTES = 41943040;
    public const MAX_JSON_BYTES = 65536;
    /** With the extra files of macOS, which has one for each file */
    public const MAX_FILES = 60;
    /** Pictures are packed already. Small files are left out, because short texts can be packed very well. */
    public const MAX_RATIO = 100;
    private const MIN_RATIO_BYTES = 1048576;

    private const NAME = '/^[a-z0-9_-][a-z0-9._-]{0,99}$/D';
    private const PICTURE = '/\.(?:png|jpe?g)$/D';
    private const ARCHIVE = '/\.(?:zip|rar|7z|tar|gz|tgz)$/Di';
    private const CHUNK = 65536;

    /** @var array<mixed> Content of the JSON file */
    public readonly array $data;

    /**
     * @param array<string, array{index: int, size: int, crc: int}> $files Checked name and its place in the ZIP
     */
    private function __construct(private readonly \ZipArchive $zip, private readonly array $files, string $jsonName, int $maxSchemaVersion)
    {
        $content = '';
        $this->read($jsonName, static function (string $chunk) use (&$content): void {
            $content .= $chunk;
        });
        // Windows Notepad may add a byte order mark.
        $data = json_decode(str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content, true, 16);
        self::assert(is_array($data) && !array_is_list($data), DesignPackageException::JSON, $jsonName . ' is not a valid JSON object.', $jsonName);
        $version = $data['schemaVersion'] ?? null;
        self::assert(!is_int($version) || $version <= $maxSchemaVersion, DesignPackageException::NEWER, 'schemaVersion ' . (is_int($version) ? $version : '') . ' is newer than this app.');
        $this->data = $data;
    }

    /**
     * Opens a design file and checks everything except the content of the design.
     *
     * @param string $file Path of the ZIP. The caller made sure that it is an upload.
     * @param string $jsonName For example "strip.json"
     * @param int $maxSchemaVersion The newest "schemaVersion" that the caller knows
     * @throws DesignPackageException
     */
    public static function open(string $file, string $jsonName, int $maxSchemaVersion): self
    {
        $bytes = @filesize($file);
        self::assert($bytes !== false && $bytes > 0, DesignPackageException::DAMAGED, 'The file is empty.');
        self::assert($bytes <= self::MAX_BYTES, DesignPackageException::TOO_LARGE, 'The file is larger than ' . intdiv(self::MAX_BYTES, 1048576) . ' MB.');
        self::assert(str_starts_with((string) @file_get_contents($file, false, null, 0, 4), 'PK'), DesignPackageException::TYPE, 'The file is not a ZIP.');
        $zip = new \ZipArchive();
        self::assert($zip->open($file, \ZipArchive::RDONLY) === true, DesignPackageException::DAMAGED, 'The ZIP is damaged.');

        return new self($zip, self::check($zip, $jsonName), $jsonName, $maxSchemaVersion);
    }

    /**
     * @return list<string> Names of all pictures in the ZIP
     */
    public function getPictures(): array
    {
        return array_values(array_filter(array_keys($this->files), static fn (string $name): bool => preg_match(self::PICTURE, $name) === 1));
    }

    /**
     * Checks that the ZIP has exactly these pictures.
     *
     * @param list<string> $names From the JSON file, so they can be anything
     * @throws DesignPackageException
     */
    public function expectPictures(array $names): void
    {
        $pictures = $this->getPictures();
        foreach ($names as $name) {
            self::assert(in_array($name, $pictures, true), DesignPackageException::MISSING_FILE, 'A picture is missing: ' . self::clean($name), self::clean($name));
        }
        $extra = array_values(array_diff($pictures, $names))[0] ?? '';
        self::assert($extra === '', DesignPackageException::EXTRA_FILE, 'The design does not use this picture: ' . $extra, $extra);
    }

    /**
     * Writes a picture to a path of the caller. Its content is a PNG or JPG as its name says, but it can still be damaged.
     *
     * @throws DesignPackageException
     */
    public function extract(string $name, string $target): void
    {
        self::assert(in_array($name, $this->getPictures(), true), DesignPackageException::MISSING_FILE, 'A picture is missing: ' . self::clean($name), self::clean($name));
        $handle = @fopen($target, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('The picture cannot be written.');
        }
        try {
            $this->read($name, static function (string $chunk) use ($handle): void {
                if (fwrite($handle, $chunk) !== strlen($chunk)) {
                    throw new \RuntimeException('The picture cannot be written.');
                }
            });
        } finally {
            fclose($handle);
        }
        $size = @getimagesize($target);
        self::assert(
            $size !== false && $size[2] === (str_ends_with($name, '.png') ? IMAGETYPE_PNG : IMAGETYPE_JPEG),
            DesignPackageException::PICTURE_TYPE,
            $name . ' is not a ' . (str_ends_with($name, '.png') ? 'PNG' : 'JPG') . ' picture.',
            $name
        );
    }

    /**
     * @param array<string, mixed> $data Content of the JSON file
     * @param array<string, string> $pictures Name in the ZIP and content
     * @return string Content of the ZIP
     */
    public static function create(string $jsonName, array $data, array $pictures): string
    {
        $file = tempnam(sys_get_temp_dir(), 'design');
        if ($file === false) {
            throw new \RuntimeException('No temporary file can be made.');
        }
        try {
            $zip = new \ZipArchive();
            $isWritten = $zip->open($file, \ZipArchive::OVERWRITE) === true
                && $zip->addFromString($jsonName, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            foreach ($pictures as $name => $content) {
                if (preg_match(self::NAME, $name) !== 1 || preg_match(self::PICTURE, $name) !== 1) {
                    throw new \LogicException('Not a name for a picture: ' . $name);
                }
                // Pictures are packed already.
                $isWritten = $isWritten && $zip->addFromString($name, $content) && $zip->setCompressionName($name, \ZipArchive::CM_STORE);
            }
            if (!$isWritten || !$zip->close()) {
                throw new \RuntimeException('The ZIP cannot be written.');
            }

            return (string) file_get_contents($file);
        } finally {
            @unlink($file);
        }
    }

    /**
     * @return array<string, array{index: int, size: int, crc: int}>
     */
    private static function check(\ZipArchive $zip, string $jsonName): array
    {
        self::assert($zip->numFiles > 0, DesignPackageException::MISSING_FILE, 'The ZIP is empty.', $jsonName);
        self::assert($zip->numFiles <= self::MAX_FILES, DesignPackageException::TOO_MANY_FILES, 'The ZIP has more than ' . self::MAX_FILES . ' files.');
        /** @var array<string, array{index: int, size: int, crc: int}> $files */
        $files = [];
        $folders = [];
        $total = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            self::assert($stat !== false, DesignPackageException::DAMAGED, 'The ZIP is damaged.');
            // Some programs on Windows write "\" between folder and file.
            $path = str_replace('\\', '/', $stat['name']);
            $shown = self::clean($path);
            self::assert(!self::isLink($zip, $index), DesignPackageException::LINK, 'The ZIP has a link: ' . $shown, $shown);
            if (self::isIgnored($path)) {
                continue;
            }
            if (str_ends_with($path, '/')) {
                $folders[] = $path;
                continue;
            }
            self::assert(!isset($files[$path]), DesignPackageException::DOUBLE_NAME, 'The ZIP has this name twice: ' . $shown, $shown);
            self::assert($stat['encryption_method'] === \ZipArchive::EM_NONE, DesignPackageException::ENCRYPTED, 'The ZIP has a password.');
            $total += $stat['size'];
            self::assert($stat['size'] <= self::MAX_PICTURE_BYTES && $total <= self::MAX_UNPACKED_BYTES, DesignPackageException::TOO_LARGE, 'The unpacked files are too large: ' . $shown, $shown);
            self::assert($stat['size'] <= self::MIN_RATIO_BYTES || $stat['size'] <= $stat['comp_size'] * self::MAX_RATIO, DesignPackageException::COMPRESSION, 'The file is packed too well: ' . $shown, $shown);
            $files[$path] = ['index' => $index, 'size' => $stat['size'], 'crc' => $stat['crc']];
        }

        $files = self::unwrap($files, $folders);
        foreach ($files as $name => ['size' => $size]) {
            $name = (string) $name;
            $shown = self::clean($name);
            self::assert(!str_contains($name, '/'), DesignPackageException::FOLDER, 'The ZIP has a folder: ' . $shown, $shown);
            self::assert(preg_match(self::ARCHIVE, $name) !== 1, DesignPackageException::NESTED, 'There is another ZIP inside: ' . $shown, $shown);
            // An ending that is never allowed says more about the problem than a capital letter.
            self::assert(strtolower($name) === $jsonName || preg_match(self::PICTURE . 'i', $name) === 1, DesignPackageException::EXTRA_FILE, 'This file does not belong to a design: ' . $shown, $shown);
            self::assert(preg_match(self::NAME, $name) === 1, DesignPackageException::NAME, 'This name has other characters than a-z, 0-9, -, _, and .: ' . $shown, $shown);
            self::assert($name !== $jsonName || $size <= self::MAX_JSON_BYTES, DesignPackageException::TOO_LARGE, $name . ' is larger than ' . intdiv(self::MAX_JSON_BYTES, 1024) . ' KB.', $name);
        }
        self::assert(isset($files[$jsonName]), DesignPackageException::MISSING_FILE, $jsonName . ' is missing.', $jsonName);

        return $files;
    }

    /**
     * Takes away one folder around all files. Its name is not used, so it can be anything.
     *
     * @param array<string, array{index: int, size: int, crc: int}> $files
     * @param list<string> $folders
     * @return array<string, array{index: int, size: int, crc: int}>
     */
    private static function unwrap(array $files, array $folders): array
    {
        $first = (string) (array_key_first($files) ?? '');
        $wrapper = str_contains($first, '/') ? substr($first, 0, (int) strpos($first, '/') + 1) : null;
        $isWrapped = $wrapper !== null && !in_array($wrapper, ['/', './', '../'], true) && array_all($files, static fn (array $file, string|int $path): bool => str_starts_with((string) $path, $wrapper));
        foreach ($folders as $folder) {
            self::assert($isWrapped && $folder === $wrapper, DesignPackageException::FOLDER, 'The ZIP has a folder: ' . self::clean($folder), self::clean($folder));
        }
        if (!$isWrapped) {
            return $files;
        }
        $unwrapped = [];
        foreach ($files as $path => $file) {
            $unwrapped[substr((string) $path, strlen($wrapper))] = $file;
        }

        return $unwrapped;
    }

    /**
     * Files that macOS and Windows add by themselves
     */
    private static function isIgnored(string $path): bool
    {
        return str_starts_with($path, '__MACOSX/') || preg_match('~^(?:[^/]+/)?(?:\.DS_Store|Thumbs\.db)$~Di', $path) === 1;
    }

    /**
     * True for everything that is neither a file nor a folder. Only programs on Linux and macOS write this.
     */
    private static function isLink(\ZipArchive $zip, int $index): bool
    {
        $system = $attributes = 0;
        $zip->getExternalAttributesIndex($index, $system, $attributes);

        return !in_array($attributes >> 16 & 0170000, [0, 0100000, 0040000], true);
    }

    /**
     * The sizes in a ZIP can be wrong, so the real bytes are counted and compared.
     *
     * @param \Closure(string): void $write
     */
    private function read(string $name, \Closure $write): void
    {
        ['index' => $index, 'size' => $size, 'crc' => $crc] = $this->files[$name];
        $stream = $this->zip->getStreamIndex($index);
        self::assert($stream !== false, DesignPackageException::DAMAGED, 'The ZIP is damaged: ' . $name, $name);
        $hash = hash_init('crc32b');
        $bytes = 0;
        try {
            while (!feof($stream)) {
                $chunk = @fread($stream, self::CHUNK);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $bytes += strlen($chunk);
                self::assert($bytes <= $size, DesignPackageException::DAMAGED, 'The ZIP is damaged: ' . $name, $name);
                hash_update($hash, $chunk);
                $write($chunk);
            }
        } finally {
            fclose($stream);
        }
        self::assert($bytes === $size && hexdec(hash_final($hash)) === ($crc & 0xFFFFFFFF), DesignPackageException::DAMAGED, 'The ZIP is damaged: ' . $name, $name);
    }

    /** A name from the ZIP that is safe to show and to log */
    private static function clean(string $name): string
    {
        $name = (string) preg_replace('/\p{C}/u', '', mb_scrub($name));

        return mb_strlen($name) > 60 ? mb_substr($name, 0, 57) . '...' : $name;
    }

    /**
     * @phpstan-assert true $condition
     */
    private static function assert(bool $condition, string $reason, string $message, string $detail = ''): void
    {
        if (!$condition) {
            throw new DesignPackageException($reason, $message, $detail);
        }
    }
}
