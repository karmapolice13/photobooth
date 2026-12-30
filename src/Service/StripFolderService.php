<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Exception\StripDesignException;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\FileUtility;
use Photobooth\Utility\PathUtility;
use Psr\Log\LoggerInterface;

/**
 * The folders in which guests find the strip designs, in private/strips/folders.json. See docs/workflow.md.
 *
 * @phpstan-type Folder array{id: string, name: string, designs: list<string>}
 */
final class StripFolderService
{
    public const FILE = 'folders.json';
    public const MAX_FOLDERS = 20;
    public const MAX_NAME = 40;
    private const ID = '/^[0-9a-f]{8}$/D';
    private const LOCK = 'strip-folders';

    private readonly LoggerInterface $logger;

    public function __construct(?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? LoggerService::getInstance()->getLogger('main');
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }

    /**
     * All folders in the order of the owner, without designs that are gone. A broken file means no folders.
     *
     * @return array{folders: list<Folder>, foldersToken: string} The token is for save()
     */
    public function list(): array
    {
        $content = $this->read();

        return [
            'folders' => array_map(self::withoutGone(...), $this->parse($content)),
            'foldersToken' => StripDesignService::getToken($content),
        ];
    }

    /**
     * @return array<string, string> ID of the folder by ID of the design. An ID of only digits is an integer here.
     */
    public function getFolderIds(): array
    {
        $ids = [];
        foreach ($this->parse($this->read()) as $folder) {
            $ids += array_fill_keys($folder['designs'], $folder['id']);
        }

        return $ids;
    }

    /**
     * The folders for guests: only those with a design in the menu.
     *
     * @param list<array{folder: ?string, ...}> $menu From StripDesignService::getMenu()
     * @return list<array{id: string, name: string}>
     */
    public function getMenuFolders(array $menu): array
    {
        $used = array_filter(array_column($menu, 'folder'));
        if ($used === []) {
            return [];
        }
        $folders = array_filter($this->parse($this->read()), static fn (array $folder): bool => in_array($folder['id'], $used, true));

        return array_values(array_map(static fn (array $folder): array => ['id' => $folder['id'], 'name' => $folder['name']], $folders));
    }

    /**
     * Replaces all folders. New ones have no ID yet. Designs that are gone are dropped.
     *
     * @param mixed $folders List of folders
     * @param string $token From list(), so nobody loses the changes of another page
     * @return array{folders: list<Folder>, foldersToken: string}
     * @throws StripDesignException invalid, stale, storage
     */
    public function save(mixed $folders, string $token): array
    {
        return $this->locked(function () use ($folders, $token): array {
            $content = $this->read();
            self::assert(hash_equals(StripDesignService::getToken($content), $token), StripDesignException::STALE, 'The folders were changed since they were opened.');
            $known = array_column($this->parse($content), 'id');
            foreach (is_array($folders) ? $folders : [] as $position => $folder) {
                if (is_array($folder) && !isset($folder['id'])) {
                    $folders[$position]['id'] = bin2hex(random_bytes(4));
                } else {
                    self::assert(in_array($folder['id'] ?? null, $known, true), StripDesignException::INVALID, 'The ID of a new folder comes from the server.');
                }
            }
            $this->write(array_map(self::withoutGone(...), self::check($folders)));

            return $this->list();
        });
    }

    /**
     * For a new design that gets the ID of one that is gone. It starts without a folder. Never throws.
     */
    public function forget(string $id): void
    {
        try {
            if (!isset($this->getFolderIds()[$id])) {
                return;
            }
            $this->locked(function () use ($id): void {
                $this->write(array_map(
                    static fn (array $folder): array => array_replace($folder, ['designs' => array_values(array_diff($folder['designs'], [$id]))]),
                    $this->parse($this->read())
                ));
            });
        } catch (\Throwable $e) {
            $this->logger->error('A new strip design is still in the folder of an old one.', ['design' => $id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @return list<Folder>
     * @throws StripDesignException invalid
     */
    private static function check(mixed $folders): array
    {
        self::assert(is_array($folders) && array_is_list($folders) && count($folders) <= self::MAX_FOLDERS, StripDesignException::INVALID, 'folders must be a list of up to ' . self::MAX_FOLDERS . ' folders.');
        $result = [];
        $ids = [];
        $used = [];
        foreach ($folders as $folder) {
            self::assert(is_array($folder), StripDesignException::INVALID, 'A folder must be an object.');
            $id = $folder['id'] ?? null;
            self::assert(is_string($id) && preg_match(self::ID, $id) === 1 && !in_array($id, $ids, true), StripDesignException::INVALID, 'Each folder needs its own ID.');
            $name = $folder['name'] ?? null;
            self::assert(is_string($name) && preg_match('/^[^\p{C}\p{Zl}\p{Zp}]*$/uD', $name) === 1, StripDesignException::INVALID, 'The name of a folder must be plain text.');
            $name = mb_trim($name);
            self::assert($name !== '' && mb_strlen($name) <= self::MAX_NAME, StripDesignException::INVALID, 'The name of a folder must have 1 to ' . self::MAX_NAME . ' characters.');
            $designs = $folder['designs'] ?? null;
            self::assert(is_array($designs) && array_is_list($designs), StripDesignException::INVALID, 'designs must be a list.');
            foreach ($designs as $design) {
                self::assert(is_string($design) && preg_match('/^[a-z0-9-]{1,40}$/D', $design) === 1, StripDesignException::INVALID, 'designs must be IDs of designs.');
                self::assert(!isset($used[$design]), StripDesignException::INVALID, 'A design can be in one folder only: ' . $design);
                $used[$design] = true;
            }
            $ids[] = $id;
            $result[] = ['id' => $id, 'name' => $name, 'designs' => $designs];
        }

        return $result;
    }

    /**
     * @param Folder $folder
     * @return Folder
     */
    private static function withoutGone(array $folder): array
    {
        $isThere = static fn (string $id): bool => is_dir(PathUtility::getAbsolutePath(StripDesignService::DIRECTORY . '/' . $id))
            || is_dir(PathUtility::getAbsolutePath(StripDesignService::SEASONAL_DIRECTORY . '/' . $id));

        return array_replace($folder, ['designs' => array_values(array_filter($folder['designs'], $isThere))]);
    }

    /**
     * @return list<Folder>
     */
    private function parse(?string $content): array
    {
        if ($content === null) {
            return [];
        }
        try {
            $data = json_decode($content, true, 8);

            return self::check(is_array($data) ? $data['folders'] ?? null : null);
        } catch (StripDesignException $e) {
            $this->logger->error('The folders of the strip designs cannot be read: ' . self::FILE . ': ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @return string|null Null if there is no file
     */
    private function read(): ?string
    {
        $path = self::getPath();

        return is_file($path) ? (string) @file_get_contents($path, false, null, 0, StripDesignService::MAX_JSON_BYTES + 1) : null;
    }

    /**
     * @param list<Folder> $folders
     */
    private function write(array $folders): void
    {
        $content = json_encode(['folders' => $folders], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        self::assert(strlen($content) <= StripDesignService::MAX_JSON_BYTES, StripDesignException::INVALID, 'There are too many designs in the folders.');
        if ($content !== $this->read()) {
            StripDesignEditorService::replaceFile(self::getPath(), $content);
        }
    }

    private static function getPath(): string
    {
        return PathUtility::getAbsolutePath(StripDesignService::DIRECTORY . '/' . self::FILE);
    }

    /**
     * @template T
     * @param \Closure(): T $job
     * @return T
     */
    private function locked(\Closure $job): mixed
    {
        try {
            FileUtility::createDirectory(dirname(self::getPath()));
            $lock = FileLock::acquire(self::LOCK);
        } catch (\Exception $e) {
            throw new StripDesignException(StripDesignException::STORAGE, 'The folder private/strips cannot be used.', $e);
        }
        try {
            clearstatcache();

            return $job();
        } finally {
            $lock->release();
        }
    }

    /**
     * @phpstan-assert true $condition
     */
    private static function assert(bool $condition, string $reason, string $message): void
    {
        if (!$condition) {
            throw new StripDesignException($reason, $message);
        }
    }
}
