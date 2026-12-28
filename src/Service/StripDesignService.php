<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Utility\FileUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\ProtectedJsonFile;
use Psr\Log\LoggerInterface;

/**
 * Reads, checks, and translates the strip designs in private/strips/<id>/strip.json.
 *
 * docs/workflow.md defines the file. src/Collage.php draws the strip.
 *
 * @phpstan-type Slot array{index: int, x: int, y: int, w: int, h: int, fit: string}
 * @phpstan-type Design array{id: string, name: string, group: ?string, shotCount: int, slots: list<Slot>, overlay: ?string, overlayHash: ?string, version: string}
 */
class StripDesignService
{
    public const WIDTH = 600;
    public const HEIGHT = 1800;

    private const DIRECTORY = 'private/strips';
    private const MAX_SHOTS = 6;
    private const MIN_SLOT_SIZE = 50;
    private const MAX_JSON_BYTES = 65536;
    private const MAX_OVERLAY_BYTES = 10485760;
    private const MAX_AGE_SECONDS = 30 * 86400;

    private readonly string $directory;
    private readonly string $usedDirectory;
    private readonly LoggerInterface $logger;

    public function __construct(?LoggerInterface $logger = null)
    {
        $this->directory = PathUtility::getAbsolutePath(self::DIRECTORY);
        $this->usedDirectory = FolderEnum::VAR->absolute() . DIRECTORY_SEPARATOR . 'strips';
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
     * All designs that guests may use. Broken ones are logged and left out.
     *
     * @return array<string, Design>
     */
    public function getDesigns(): array
    {
        $names = is_dir($this->directory) ? @scandir($this->directory) : [];
        $designs = [];
        $groups = [];
        foreach ($names ?: [] as $name) {
            if (str_starts_with($name, '.') || !is_dir($this->directory . DIRECTORY_SEPARATOR . $name)) {
                continue;
            }
            try {
                $design = $this->read($name);
                if ($design === null) {
                    $this->logger->debug('Strip design is turned off.', ['id' => $name]);
                    continue;
                }
                if ($design['group'] !== null) {
                    $other = $groups[$design['group']][$design['shotCount']] ?? null;
                    if ($other !== null) {
                        throw new \InvalidArgumentException('"' . $other . '" has the same group and shotCount.');
                    }
                    $groups[$design['group']][$design['shotCount']] = $name;
                }
                $designs[$design['id']] = $design;
            } catch (\Throwable $e) {
                $this->logger->error('Strip design left out: ' . $name . ': ' . $e->getMessage());
            }
        }

        return $designs;
    }

    /**
     * What the page needs to show the designs, without server paths.
     *
     * @return list<array{id: string, name: string, group: ?string, shotCount: int, canvas: array{width: int, height: int}, slots: list<Slot>, overlayUrl: ?string}>
     */
    public function getMenu(): array
    {
        return array_map(static fn (array $design): array => [
            'id' => $design['id'],
            'name' => $design['name'],
            'group' => $design['group'],
            'shotCount' => $design['shotCount'],
            'canvas' => ['width' => self::WIDTH, 'height' => self::HEIGHT],
            'slots' => $design['slots'],
            'overlayUrl' => $design['overlay'] === null ? null : PathUtility::getPublicPath(
                self::DIRECTORY . '/' . $design['id'] . '/' . rawurlencode(basename($design['overlay']))
            ) . '?v=' . substr((string) $design['overlayHash'], 0, 12),
        ], array_values($this->getDesigns()));
    }

    /**
     * The requested design. Without a valid one, the only design there is, or null for collage.layout.
     *
     * @return Design|null
     */
    public function resolve(mixed $requestedId): ?array
    {
        $designs = $this->getDesigns();
        if (is_string($requestedId) && isset($designs[$requestedId])) {
            return $designs[$requestedId];
        }
        $design = count($designs) === 1 ? array_values($designs)[0] : null;
        if ($requestedId !== null && $requestedId !== '') {
            $this->logger->warning('Unknown strip design requested.', [
                'requested' => is_string($requestedId) ? substr($requestedId, 0, 40) : get_debug_type($requestedId),
                'used' => $design['id'] ?? 'collage.layout',
            ]);
        }

        return $design;
    }

    /**
     * The design of one strip, or null for collage.layout. The first call decides and keeps a copy, so
     * a strip stays the same when the design is changed or deleted while guests take their photos.
     * Hold the lock of the photo (FileLock) while calling this.
     *
     * @param string $photo File name of the finished strip
     * @return Design|null
     */
    public function forStrip(string $photo, mixed $requestedId, bool $isNew = false): ?array
    {
        $record = $isNew ? null : $this->readRecord($photo);
        if ($record !== null) {
            return $record['design'];
        }

        $design = $this->resolve($requestedId);
        try {
            return $this->remember($photo, $design);
        } catch (\Exception $e) {
            $this->logger->error('Could not remember the design of a strip.', ['error' => $e->getMessage()]);

            return $design;
        }
    }

    /**
     * The design that a strip was made with. Null if it used collage.layout or is not known anymore.
     *
     * @return Design|null
     */
    public function recall(string $photo): ?array
    {
        return $this->readRecord($photo)['design'] ?? null;
    }

    /**
     * Settings of the collage section for this design. CollageConfigFactory replaces
     * the other settings that would change the look of the design.
     *
     * @param array<string, mixed> $collage
     * @param Design $design
     * @return array<string, mixed>
     */
    public static function applyTo(array $collage, array $design): array
    {
        return array_replace($collage, [
            // No layout file has this name, and it never starts with 2x, which would draw the strip twice.
            'layout' => 'strip:' . $design['id'],
            'limit' => $design['shotCount'],
            'placeholder' => false,
            'take_frame' => 'off',
            'strip' => self::toLayout($design),
        ]);
    }

    /**
     * The design in the format of the layout files. "fit" is only known to strip designs.
     *
     * @param Design $design
     * @return array<string, mixed>
     */
    public static function toLayout(array $design): array
    {
        $layout = [
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
            'background_color' => '#ffffff',
            // Collage.php puts photo 1 into the first entry.
            'layout' => array_map(
                static fn (array $slot): array => array_map(strval(...), [$slot['x'], $slot['y'], $slot['w'], $slot['h'], 0]),
                $design['slots']
            ),
            'fit' => array_column($design['slots'], 'fit'),
        ];
        if ($design['overlay'] !== null) {
            $layout['apply_frame'] = 'once';
            $layout['frame'] = $design['overlay'];
        }

        return $layout;
    }

    /**
     * Checks the content of a strip.json against docs/workflow.md.
     *
     * @param string $directory Folder with the picture of the design
     * @return Design Slots are sorted by photo number
     * @throws \InvalidArgumentException with the reason
     */
    public function validate(mixed $data, string $id, string $directory): array
    {
        self::assert(is_array($data) && !array_is_list($data), 'strip.json is not a valid JSON object.');
        self::checkFields($data, ['schemaVersion', 'id', 'name', 'shotCount', 'canvas', 'slots'], ['enabled', 'group', 'overlayPng'], '');
        self::assert($data['schemaVersion'] === 1, 'schemaVersion must be 1.');
        self::assert(is_string($data['id']) && preg_match('/^[a-z0-9-]{1,40}$/D', $data['id']) === 1, 'id must have 1 to 40 characters: a-z, 0-9, and -.');
        self::assert($data['id'] === $id, 'id must be the same as the folder name.');
        self::assert(is_bool($data['enabled'] ?? true), 'enabled must be true or false.');
        foreach (['name', 'group'] as $field) {
            self::assert(
                !array_key_exists($field, $data) || (is_string($data[$field]) && trim($data[$field]) !== '' && preg_match('/^[^\p{Cc}]{1,40}$/Du', $data[$field]) === 1),
                $field . ' must have 1 to 40 characters.'
            );
        }

        $shotCount = $data['shotCount'];
        self::assert(is_int($shotCount) && $shotCount >= 1 && $shotCount <= self::MAX_SHOTS, 'shotCount must be 1 to ' . self::MAX_SHOTS . '.');
        self::assert(is_array($data['canvas']), 'canvas must have width and height.');
        self::checkFields($data['canvas'], ['width', 'height'], [], 'canvas.');
        self::assert(
            $data['canvas']['width'] === self::WIDTH && $data['canvas']['height'] === self::HEIGHT,
            'canvas must be ' . self::WIDTH . ' x ' . self::HEIGHT . '.'
        );

        self::assert(is_array($data['slots']) && array_is_list($data['slots']) && count($data['slots']) === $shotCount, 'slots must have as many entries as shotCount.');
        $slots = [];
        foreach ($data['slots'] as $slot) {
            self::assert(is_array($slot), 'Each slot must be an object.');
            self::checkFields($slot, ['index', 'x', 'y', 'w', 'h', 'fit'], [], 'slots.');
            ['index' => $index, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'fit' => $fit] = $slot;
            self::assert(is_int($index) && $index >= 1 && $index <= $shotCount && !isset($slots[$index]), 'slots.index must contain each number from 1 to shotCount once.');
            self::assert(is_int($x) && is_int($y) && is_int($w) && is_int($h), 'Slot ' . $index . ' needs whole pixels.');
            self::assert($w >= self::MIN_SLOT_SIZE && $h >= self::MIN_SLOT_SIZE, 'Slot ' . $index . ' must be at least ' . self::MIN_SLOT_SIZE . ' px wide and high.');
            // Compared without adding, so huge numbers cannot overflow.
            self::assert(
                $x >= 0 && $y >= 0 && $w <= self::WIDTH && $h <= self::HEIGHT && $x <= self::WIDTH - $w && $y <= self::HEIGHT - $h,
                'Slot ' . $index . ' must be inside the canvas.'
            );
            self::assert($fit === 'cover' || $fit === 'contain', 'Slot ' . $index . ' needs the fit cover or contain.');
            $slots[$index] = ['index' => $index, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'fit' => $fit];
        }
        ksort($slots);
        $slots = array_values($slots);

        $overlay = $overlayHash = null;
        if (array_key_exists('overlayPng', $data)) {
            [$overlay, $overlayHash] = self::checkOverlay($data['overlayPng'], $directory, $slots);
        }

        $design = [
            'id' => $id,
            'name' => $data['name'],
            'group' => $data['group'] ?? null,
            'shotCount' => $shotCount,
            'slots' => $slots,
        ];

        return $design + [
            'overlay' => $overlay,
            'overlayHash' => $overlayHash,
            'version' => substr(hash('sha256', json_encode([$slots, $overlayHash], JSON_THROW_ON_ERROR)), 0, 16),
        ];
    }

    /**
     * @return Design|null Null if the design is turned off
     */
    private function read(string $id): ?array
    {
        self::assert(preg_match('/^[a-z0-9-]{1,40}$/D', $id) === 1, 'The folder name must have 1 to 40 characters: a-z, 0-9, and -.');
        $directory = $this->directory . DIRECTORY_SEPARATOR . $id;
        self::assert(realpath($directory) === realpath($this->directory) . DIRECTORY_SEPARATOR . $id, 'The folder must not be a link.');
        $content = self::readFile($directory, 'strip.json', self::MAX_JSON_BYTES);
        // Windows Notepad may add a byte order mark.
        $data = json_decode(str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content, true, 8);
        if (is_array($data) && ($data['enabled'] ?? null) === false) {
            return null;
        }

        return $this->validate($data, $id, $directory);
    }

    /**
     * Reads a file that really is in this folder.
     *
     * @param positive-int $maxBytes
     */
    private static function readFile(string $directory, string $name, int $maxBytes): string
    {
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        self::assert(is_file($path), $name . ' is missing.');
        self::assert(!is_link($path) && dirname((string) realpath($path)) === realpath($directory), $name . ' must not be a link.');
        $content = @file_get_contents($path, false, null, 0, $maxBytes + 1);
        self::assert($content !== false, $name . ' cannot be read.');
        self::assert(strlen($content) <= $maxBytes, $name . ' is larger than ' . (int) ($maxBytes / 1024) . ' KB.');

        return $content;
    }

    /**
     * @param list<Slot> $slots
     * @return array{string, string} Path and hash
     */
    private static function checkOverlay(mixed $name, string $directory, array $slots): array
    {
        self::assert(
            is_string($name) && preg_match('/^[\p{L}\p{N}_][\p{L}\p{M}\p{N}._ ()-]{0,99}\.png$/Diu', $name) === 1,
            'overlayPng must be the name of a PNG file in the same folder.'
        );
        $content = self::readFile($directory, $name, self::MAX_OVERLAY_BYTES);
        $size = @getimagesizefromstring($content);
        self::assert($size !== false && $size[2] === IMAGETYPE_PNG, $name . ' is not a PNG picture.');
        self::assert($size[0] === self::WIDTH && $size[1] === self::HEIGHT, $name . ' must be ' . self::WIDTH . ' x ' . self::HEIGHT . ' px.');
        $image = @imagecreatefromstring($content);
        self::assert($image instanceof \GdImage, $name . ' is damaged.');
        foreach ($slots as $slot) {
            self::assert(self::showsPhoto($image, $slot), $name . ' is not transparent where photo ' . $slot['index'] . ' shows.');
        }

        return [$directory . DIRECTORY_SEPARATOR . $name, hash('sha256', $content)];
    }

    /**
     * At least a tenth of the slot has to be see-through, because rounded or decorated holes are fine.
     *
     * @param Slot $slot
     */
    private static function showsPhoto(\GdImage $image, array $slot): bool
    {
        $clear = 0;
        for ($row = 0; $row < 20; $row++) {
            for ($column = 0; $column < 20; $column++) {
                $color = (int) imagecolorat(
                    $image,
                    $slot['x'] + intdiv($slot['w'] * (2 * $column + 1), 40),
                    $slot['y'] + intdiv($slot['h'] * (2 * $row + 1), 40)
                );
                // 127 is fully transparent in GD.
                $clear += imagecolorsforindex($image, $color)['alpha'] >= 64 ? 1 : 0;
            }
        }

        return $clear >= 40;
    }

    /**
     * Unknown fields are refused, so a typing mistake in an optional field is noticed.
     *
     * @param array<mixed> $data
     * @param list<string> $required
     * @param list<string> $optional
     */
    private static function checkFields(array $data, array $required, array $optional, string $prefix): void
    {
        foreach ($required as $field) {
            self::assert(array_key_exists($field, $data), $prefix . $field . ' is missing.');
        }
        $unknown = array_diff(array_map(strval(...), array_keys($data)), $required, $optional);
        self::assert($unknown === [], 'Unknown field: ' . $prefix . substr((string) reset($unknown), 0, 40));
    }

    /**
     * @phpstan-assert true $condition
     */
    private static function assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \InvalidArgumentException($message);
        }
    }

    /**
     * @return array{design: Design|null}|null Null if nothing usable is stored
     */
    private function readRecord(string $photo): ?array
    {
        try {
            $record = $this->getRecordFile($photo)->read();
        } catch (\RuntimeException) {
            return null;
        }
        if (!array_key_exists('design', $record)) {
            return null;
        }
        $design = $record['design'];
        if ($design !== null && $design['overlayHash'] !== null) {
            $design['overlay'] = $this->getOverlayCopy($design['overlayHash']);
            if (!is_file($design['overlay'])) {
                return null;
            }
        }

        return ['design' => $design];
    }

    /**
     * @param Design|null $design
     * @return Design|null
     */
    private function remember(string $photo, ?array $design): ?array
    {
        FileUtility::createDirectory($this->usedDirectory);
        $this->removeExpired();
        if ($design !== null && $design['overlay'] !== null) {
            $copy = $this->getOverlayCopy((string) $design['overlayHash']);
            if (!is_file($copy)) {
                $temporary = $copy . '.' . bin2hex(random_bytes(4)) . '.png';
                if (!@copy($design['overlay'], $temporary) || hash_file('sha256', $temporary) !== $design['overlayHash'] || !@rename($temporary, $copy)) {
                    @unlink($temporary);
                    throw new \RuntimeException('Failed to copy the picture of ' . $design['id'] . '.');
                }
            }
            // Strips from now on need it as long as their record.
            touch($copy);
            $design['overlay'] = $copy;
        }
        $this->getRecordFile($photo)->update(static fn (): array => ['design' => $design]);

        return $design;
    }

    private function getOverlayCopy(string $hash): string
    {
        return $this->usedDirectory . DIRECTORY_SEPARATOR . $hash . '.png';
    }

    private function getRecordFile(string $photo): ProtectedJsonFile
    {
        return new ProtectedJsonFile($this->usedDirectory . DIRECTORY_SEPARATOR . hash('sha256', $photo) . '.php');
    }

    private function removeExpired(): void
    {
        // Pictures stay a day longer than the records that need them.
        foreach (['*.php' => self::MAX_AGE_SECONDS, '*.png' => self::MAX_AGE_SECONDS + 86400] as $pattern => $maxAge) {
            foreach (glob($this->usedDirectory . DIRECTORY_SEPARATOR . $pattern) ?: [] as $file) {
                $modified = @filemtime($file);
                if ($modified !== false && $modified < time() - $maxAge) {
                    @unlink($file);
                }
            }
        }
    }
}
