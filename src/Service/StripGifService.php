<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Collage;
use Photobooth\Enum\FolderEnum;
use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Helper;
use Photobooth\Image;
use Photobooth\Utility\AnimatedGif;

/**
 * The small moving picture from the photos of a strip. See the contract in docs/workflow.md.
 *
 * describe() is fast and runs when the strip is made. It notes which photos are on the strip and how they are
 * cropped, turned, and filtered. create() runs later in the background and makes the same pictures again in a small
 * size. So the booth keeps no other copies of the photos, and there is nothing more to delete.
 *
 * @phpstan-type Slot array{w: int, h: int, fit: string, zoom: int|float, panX: int|float, panY: int|float, rotation: int|float, flip: string, filter: ?string}
 * @phpstan-type Photo array{folder: string, file: string, version: string, slot: Slot}
 * @phpstan-type Strip array{filter: ?string, flip: string, rotation: int, photos: non-empty-list<Photo>}
 */
final class StripGifService
{
    public const MAX_BYTES = 3_000_000;

    private const SIZE = 480;
    /** Time of each photo in 1/100 seconds */
    private const DELAY = 50;
    /** Colors and dithering. Dithering keeps skin smooth, so the others are only for a GIF that gets too large. */
    private const QUALITIES = [[256, true], [128, false], [64, false]];
    /** The color of the download page, around a photo with another shape than the others */
    private const BACKGROUND = 0xEFE8D3;

    /**
     * What create() needs, for the record of the strip. It holds no pictures.
     *
     * @param array<string, mixed> $config Settings with the design of this strip
     * @param list<string> $photos Paths of the photos in their order
     * @return Strip|null Null for a strip with one photo
     */
    public function describe(array $config, array $photos, ?ImageFilterEnum $filter): ?array
    {
        return count($photos) < 2 ? null : $this->describePhotos($config, $photos, $filter);
    }

    /**
     * Each photo as it is on the strip, in every look. The booth keeps none of these pictures.
     *
     * @param array<string, mixed> $config Settings with the design of this strip
     * @param non-empty-list<string> $photos Paths of the photos in their order
     * @param list<ImageFilterEnum> $looks
     * @return array<string, list<string>> JPEG data by look, in the order of the photos
     */
    public function createLooks(array $config, array $photos, array $looks): array
    {
        $strip = $this->describePhotos($config, $photos, null);
        $pictures = [];
        foreach ($strip['photos'] as $photo) {
            // Large enough for a zoomed photo, and small enough for a filter in a few milliseconds
            $source = self::openPhoto($photo);
            $scale = min(1, 1200 / max(imagesx($source), imagesy($source)));
            $small = imagescale($source, max(1, (int) round(imagesx($source) * $scale)), max(1, (int) round(imagesy($source) * $scale)), IMG_BILINEAR_FIXED);
            unset($source);
            if ($small === false) {
                throw new \RuntimeException('A photo could not be made smaller.');
            }
            [$width, $height] = self::getSize($photo['slot']);
            // The filter of a place on the strip counts before the look, as in renderPhoto().
            $own = $photo['slot']['filter'] === null ? null : ImageFilterEnum::tryFrom($photo['slot']['filter']) ?? ImageFilterEnum::PLAIN;
            $filters = array_map(static fn (ImageFilterEnum $look): ImageFilterEnum => $own ?? $look, $looks);
            foreach (Image::renderSlotFilters($small, ['w' => $width, 'h' => $height] + $photo['slot'], $strip['flip'], $strip['rotation'], $filters) as $number => $picture) {
                ob_start();
                imagejpeg($picture, null, 82);
                $pictures[$looks[$number]->value][] = (string) ob_get_clean();
            }
        }

        return $pictures;
    }

    /**
     * @param array<string, mixed> $config
     * @param non-empty-list<string> $photos
     * @return Strip
     */
    private function describePhotos(array $config, array $photos, ?ImageFilterEnum $filter): array
    {
        $collage = CollageConfigFactory::fromConfig($config);
        $slots = $collage->stripLayout === null || !isset($collage->stripLayout['slots'])
            ? self::readLayoutSlots($collage->stripLayout ?? Collage::readLayout($collage->collageLayout, $collage->collageOrientation)[1] ?? [])
            : self::findLargestSlots($collage->stripLayout['slots']);
        if ($collage->collagePlaceholder) {
            array_splice($slots, $collage->collagePlaceholderPosition, 1);
        }

        $result = [
            'filter' => $filter?->value,
            'flip' => $collage->pictureFlip,
            'rotation' => match ($collage->pictureRotation) {
                90, 180, -90 => $collage->pictureRotation,
                270 => -90,
                default => 0,
            },
        ];
        $places = [];
        clearstatcache();
        foreach ($photos as $number => $photo) {
            $folder = FolderEnum::TEMP;
            if (!is_file($photo)) {
                // Without the originals, there is only the finished single photo. It is filtered and turned already.
                $folder = FolderEnum::IMAGES;
                $result = ['filter' => null, 'flip' => 'off', 'rotation' => 0] + $result;
            }
            $path = $folder->absolute() . DIRECTORY_SEPARATOR . basename($photo);
            if (!is_file($path)) {
                throw new \RuntimeException('Photo ' . ($number + 1) . ' is missing.');
            }
            $places[] = [
                'folder' => $folder === FolderEnum::TEMP ? 'tmp' : 'images',
                'file' => basename($path),
                'version' => self::getVersion($path),
                'slot' => $slots[$number] ?? throw new \RuntimeException('Photo ' . ($number + 1) . ' has no place on the strip.'),
            ];
        }

        return $result + ['photos' => $places];
    }

    /**
     * Needs about the memory of one photo, because only one is open at a time.
     *
     * @param Strip $strip From describe()
     * @param callable(): bool $isNeeded Asked before each photo
     * @return string|null The GIF, or null when it is not needed any more
     * @throws \RuntimeException
     */
    public function create(array $strip, callable $isNeeded): ?string
    {
        $sizes = array_map(static fn (array $photo): array => self::getSize($photo['slot']), $strip['photos']);
        $width = max(array_column($sizes, 0));
        $height = max(array_column($sizes, 1));

        $gifs = array_map(static fn (): AnimatedGif => new AnimatedGif(self::DELAY), self::QUALITIES);
        foreach ($strip['photos'] as $number => $photo) {
            if (!$isNeeded()) {
                return null;
            }
            $picture = self::renderPhoto($strip, $photo, self::openPhoto($photo), ...$sizes[$number]);
            if ($sizes[$number] !== [$width, $height]) {
                $canvas = imagecreatetruecolor($width, $height);
                imagefill($canvas, 0, 0, self::BACKGROUND);
                imagecopy($canvas, $picture, intdiv($width - $sizes[$number][0], 2), intdiv($height - $sizes[$number][1], 2), 0, 0, ...$sizes[$number]);
                $picture = $canvas;
            }
            foreach ($gifs as $quality => $gif) {
                $gif->add($picture, ...self::QUALITIES[$quality]);
            }
        }
        foreach ($gifs as $gif) {
            if ($gif->getSize() <= self::MAX_BYTES) {
                return $gif->getContent();
            }
        }

        throw new \RuntimeException('The GIF is too large.');
    }

    /**
     * @param Slot $slot
     * @return array{positive-int, positive-int}
     */
    private static function getSize(array $slot): array
    {
        $scale = self::SIZE / max($slot['w'], $slot['h']);

        return [max(1, (int) round($slot['w'] * $scale)), max(1, (int) round($slot['h'] * $scale))];
    }

    /**
     * @param Photo $photo
     */
    private static function openPhoto(array $photo): \GdImage
    {
        $folder = $photo['folder'] === 'tmp' ? FolderEnum::TEMP : FolderEnum::IMAGES;
        $path = $folder->absolute() . DIRECTORY_SEPARATOR . basename($photo['file']);
        clearstatcache();
        // A photo that was taken again belongs to a strip that is not finished yet.
        if (!is_file($path) || self::getVersion($path) !== $photo['version']) {
            throw new \RuntimeException('A photo was deleted or changed.');
        }
        $source = @imagecreatefromjpeg($path);
        if ($source === false) {
            throw new \RuntimeException('A photo could not be read.');
        }

        return $source;
    }

    /**
     * @param Strip $strip
     * @param Photo $photo
     */
    private static function renderPhoto(array $strip, array $photo, \GdImage $source, int $width, int $height): \GdImage
    {
        $filter = $photo['slot']['filter'] ?? $strip['filter'];

        return Image::renderSlot(
            $source,
            ['w' => $width, 'h' => $height] + $photo['slot'],
            $strip['flip'],
            $strip['rotation'],
            $filter === null ? null : ImageFilterEnum::tryFrom($filter)
        );
    }

    private static function getVersion(string $path): string
    {
        return filesize($path) . '-' . filemtime($path);
    }

    /**
     * A photo can be on the strip several times. Its largest place counts, for example without the second half of twin strips.
     *
     * @param list<array<string, mixed>> $slots As in a strip design
     * @return list<Slot> By photo
     */
    private static function findLargestSlots(array $slots): array
    {
        $largest = [];
        foreach ($slots as $slot) {
            $index = $slot['index'] - 1;
            if (!isset($largest[$index]) || $slot['w'] * $slot['h'] > $largest[$index]['w'] * $largest[$index]['h']) {
                $largest[$index] = [
                    'w' => $slot['w'],
                    'h' => $slot['h'],
                    'fit' => $slot['fit'],
                    'zoom' => $slot['zoom'],
                    'panX' => $slot['panX'],
                    'panY' => $slot['panY'],
                    'rotation' => $slot['rotation'],
                    'flip' => $slot['flip'],
                    'filter' => $slot['filter'],
                ];
            }
        }
        ksort($largest);

        return array_values($largest);
    }

    /**
     * Places of the layouts that Collage.php draws without slots: only their shape is needed.
     *
     * @param array<mixed> $layout
     * @return list<Slot>
     */
    private static function readLayoutSlots(array $layout): array
    {
        $size = ['x' => (string) ($layout['width'] ?? 1800), 'y' => (string) ($layout['height'] ?? 1200)];
        $slots = [];
        foreach (array_values($layout['layout'] ?? $layout) as $index => $place) {
            if (!is_array($place) || count($place) < 5) {
                continue;
            }
            [$width, $height, $rotation] = array_map(
                static fn (mixed $value): float => (float) Helper::doMath(str_replace(array_keys($size), $size, (string) $value)),
                [$place[2], $place[3], $place[4]]
            );
            $slots[] = [
                // A photo that lies on its side on the paper stands upright here.
                'w' => max(1, (int) (abs($rotation) === 90.0 ? $height : $width)),
                'h' => max(1, (int) (abs($rotation) === 90.0 ? $width : $height)),
                'fit' => $layout['fit'][$index] ?? 'cover',
                'zoom' => 1,
                'panX' => 0,
                'panY' => 0,
                'rotation' => 0,
                'flip' => 'none',
                'filter' => null,
            ];
        }

        return $slots;
    }
}
