<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Exception\StripDesignException;
use Photobooth\Service\StripDesignService;

/**
 * Opens, checks, and cuts the artwork of strip designs. It is never redrawn or recolored.
 *
 * @phpstan-type Box array{x: int, y: int, w: int, h: int}
 * @phpstan-type SuggestedSlot array{index: int, x: int, y: int, w: int, h: int, fit: string, id?: string, linkedSlotId?: string}
 * @phpstan-type Suggestion array{shotCount: int, slots: list<SuggestedSlot>, source: ?string, problem: ?string, front: string}
 * @phpstan-type Area array{x: int, y: int, w: int, h: int, pixels: int, runs: list<array{int, int, int}>}
 */
final class StripTemplateUtility
{
    public const MAX_FILE_BYTES = 41943040;
    /** 4000 x 6000 is a sheet with 1000 DPI. */
    public const MAX_PIXELS = 40000000;
    /** Share by which the sides may differ from 1:3 or 2:3. Pictures are stretched by this at most. */
    private const SHAPE_TOLERANCE = 0.02;
    /** From here on, a pixel counts as see-through. 127 is fully transparent in GD. */
    private const CLEAR_ALPHA = 64;
    /** Hides the soft edge of a hole under the artwork. */
    private const HOLE_MARGIN = 2;

    /**
     * Opens a picture in the size of a strip or a sheet. Larger ones are scaled down.
     *
     * @param bool $isFullSheet True for the whole paper without a cut. Its shape alone does not tell it from two strips.
     * @return array{image: \GdImage, sheetMode: string, width: int, height: int, isUnchanged: bool, extension: 'jpg'|'png'} Size of the given picture, and whether the file can be used as it is
     * @throws StripDesignException
     */
    public static function open(string $file, bool $isFullSheet = false): array
    {
        $sheetMode = '';
        $picture = self::openAs($file, static function (int $width, int $height) use (&$sheetMode, $isFullSheet): array {
            if ($isFullSheet) {
                $sheetMode = StripDesignService::FULL_SHEET;
                foreach (StripDesignService::FULL_CANVASES as $canvas) {
                    if (self::hasShape($width, $height, $canvas)) {
                        return $canvas;
                    }
                }
                throw new StripDesignException(StripDesignException::PICTURE_SHAPE, 'The picture has ' . $width . ' x ' . $height . ' px. It must have the shape of 4x6 inch paper (2:3 or 3:2).');
            }
            $sheetMode = self::getSheetMode($width, $height);
            self::assert($sheetMode !== null, StripDesignException::PICTURE_SHAPE, 'The picture has ' . $width . ' x ' . $height . ' px. It must have the shape of an upright 2x6 inch strip (1:3) or 4x6 inch sheet (2:3).');

            return StripDesignService::CANVAS[$sheetMode];
        });

        return $picture + ['sheetMode' => (string) $sheetMode];
    }

    /**
     * Opens a picture in the given size, also for the booth screens. Larger ones are scaled down.
     *
     * @param \Closure(int, int): array{width: int, height: int} $getCanvas Gets the size of the picture and refuses a wrong shape
     * @return array{image: \GdImage, width: int, height: int, isUnchanged: bool, extension: 'jpg'|'png'} As open()
     * @throws StripDesignException
     */
    public static function openAs(string $file, \Closure $getCanvas): array
    {
        $bytes = @filesize($file);
        self::assert($bytes !== false && $bytes > 0, StripDesignException::PICTURE_DAMAGED, 'The picture cannot be read.');
        self::assert($bytes <= self::MAX_FILE_BYTES, StripDesignException::PICTURE_TOO_LARGE, 'The picture is larger than ' . intdiv(self::MAX_FILE_BYTES, 1048576) . ' MB.');
        $size = @getimagesize($file);
        self::assert($size !== false && in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true), StripDesignException::PICTURE_TYPE, 'Only PNG and JPG pictures can be used.');
        $isPng = $size[2] === IMAGETYPE_PNG;
        self::assert($size[0] > 0 && $size[1] > 0, StripDesignException::PICTURE_DAMAGED, 'The picture is damaged.');
        self::assert($size[0] <= intdiv(self::MAX_PIXELS, $size[1]), StripDesignException::PICTURE_TOO_LARGE, 'The picture has more than ' . intdiv(self::MAX_PIXELS, 1000000) . ' megapixels.');

        $orientation = $isPng ? 1 : JpegUtility::getOrientation($file);
        [$width, $height] = $orientation >= 5 ? [$size[1], $size[0]] : [$size[0], $size[1]];
        $canvas = $getCanvas($width, $height);
        self::assert($width >= $canvas['width'] && $height >= $canvas['height'], StripDesignException::PICTURE_TOO_SMALL, 'The picture has ' . $width . ' x ' . $height . ' px. It needs at least ' . $canvas['width'] . ' x ' . $canvas['height'] . ' px.');

        // GD holds a PNG twice for a moment: unpacked, and as a picture.
        self::allowMemory((($isPng ? 2 : 1) * $size[0] * $size[1] + 3 * $canvas['width'] * $canvas['height']) * 4);
        $image = self::decode($file, $isPng);
        self::assert($image !== null, StripDesignException::PICTURE_DAMAGED, 'The picture is damaged.');
        $isUnchanged = $orientation === 1 && $width === $canvas['width'] && $height === $canvas['height'] && $bytes <= StripDesignService::MAX_PICTURE_BYTES;
        if (!$isUnchanged) {
            // Scaled first, because turning needs the memory twice.
            $image = $orientation >= 5
                ? self::scale($image, $canvas['height'], $canvas['width'])
                : self::scale($image, $canvas['width'], $canvas['height']);
            $image = self::turnUpright($image, $orientation);
        }

        return ['image' => $image, 'width' => $width, 'height' => $height, 'isUnchanged' => $isUnchanged, 'extension' => $isPng ? 'png' : 'jpg'];
    }

    /**
     * Opens a picture in any size and shape. If it is larger than this, it is scaled down.
     *
     * @return array{image: \GdImage, width: int, height: int, isUnchanged: bool, extension: 'jpg'|'png'} As openAs()
     * @throws StripDesignException
     */
    public static function openAny(string $file, int $maxSide): array
    {
        return self::openAs($file, static function (int $width, int $height) use ($maxSide): array {
            $scale = min(1, $maxSide / max($width, $height));

            return ['width' => max(1, (int) round($width * $scale)), 'height' => max(1, (int) round($height * $scale))];
        });
    }

    /**
     * @param array{width: int, height: int} $canvas
     */
    private static function hasShape(int $width, int $height, array $canvas): bool
    {
        return abs($width / $height / ($canvas['width'] / $canvas['height']) - 1) <= self::SHAPE_TOLERANCE;
    }

    public static function getSheetMode(int $width, int $height): ?string
    {
        foreach (StripDesignService::CANVAS as $sheetMode => $canvas) {
            if (self::hasShape($width, $height, $canvas)) {
                return $sheetMode;
            }
        }

        return null;
    }

    /**
     * Boxes around the see-through areas, or around the empty photo frames of Canva if there are none. Both halves of
     * a sheet are numbered on their own, so the same number is the same place in both strips.
     *
     * "source" says what was found: "holes", "frames", or null. "problem" is a constant of CanvaFrameUtility if nothing
     * was found. "front" is one, too, and says if artwork is in front of the frames.
     *
     * @return Suggestion shotCount is 0 if there is no such area
     */
    public static function suggestSlots(\GdImage $image): array
    {
        imagepalettetotruecolor($image);
        $halves = [];
        for ($left = 0; $left < imagesx($image); $left += StripDesignService::CUT_X) {
            $half = ['x' => $left, 'y' => 0, 'w' => StripDesignService::CUT_X, 'h' => imagesy($image)];
            $boxes = [];
            foreach (self::findAreas($image, $half, static fn (int $color): bool => $color >> 24 >= self::CLEAR_ALPHA) as $area) {
                // A see-through edge around the whole strip is no place for a photo.
                if ($area['w'] >= StripDesignService::MIN_SLOT_SIZE && $area['h'] >= StripDesignService::MIN_SLOT_SIZE && $area['pixels'] * 2 >= $area['w'] * $area['h']) {
                    $boxes[] = $area;
                }
            }
            usort($boxes, static fn (array $a, array $b): int => $b['pixels'] <=> $a['pixels']);
            $boxes = self::sortByPosition(array_slice($boxes, 0, StripDesignService::MAX_SHOTS));
            $halves[] = self::addMargin($boxes, $half);
        }
        if (array_filter($halves) !== []) {
            return self::createSuggestion($halves, 'holes');
        }

        ['frames' => $frames, 'problem' => $problem, 'front' => $front] = CanvaFrameUtility::find($image);

        return self::createSuggestion(self::splitFrames($frames), $frames === [] ? null : 'frames', $problem, $front);
    }

    /**
     * Makes the empty photo frames of Canva see-through, see CanvaFrameUtility.
     *
     * @return Suggestion|null Boxes for the holes, or null if there are no such frames
     */
    public static function cutFrames(\GdImage $image): ?array
    {
        ['frames' => $frames, 'front' => $front] = CanvaFrameUtility::find($image);
        if ($frames === []) {
            return null;
        }
        CanvaFrameUtility::cut($image, $frames);
        $halves = [];
        foreach (self::splitFrames($frames) as $number => $boxes) {
            $halves[] = self::addMargin($boxes, ['x' => $number * StripDesignService::CUT_X, 'y' => 0, 'w' => StripDesignService::CUT_X, 'h' => imagesy($image)]);
        }

        return self::createSuggestion($halves, 'holes', null, $front);
    }

    /**
     * @param list<array{x: int, y: int, w: int, h: int, ...}> $frames
     * @return list<list<Box>> Left and right half
     */
    private static function splitFrames(array $frames): array
    {
        $halves = [[], []];
        foreach ($frames as $frame) {
            $halves[$frame['x'] < StripDesignService::CUT_X ? 0 : 1][] = ['x' => $frame['x'], 'y' => $frame['y'], 'w' => $frame['w'], 'h' => $frame['h']];
        }

        return $halves;
    }

    /**
     * Boxes that go a bit under the artwork, but never over the cut
     *
     * @param list<array{x: int, y: int, w: int, h: int, ...}> $boxes
     * @param Box $half
     * @return list<Box>
     */
    private static function addMargin(array $boxes, array $half): array
    {
        return array_map(static function (array $box) use ($half): array {
            $x = max($half['x'], $box['x'] - self::HOLE_MARGIN);
            $y = max(0, $box['y'] - self::HOLE_MARGIN);

            return [
                'x' => $x,
                'y' => $y,
                'w' => min($half['x'] + $half['w'], $box['x'] + $box['w'] + self::HOLE_MARGIN) - $x,
                'h' => min($half['h'], $box['y'] + $box['h'] + self::HOLE_MARGIN) - $y,
            ];
        }, $boxes);
    }

    /**
     * If both halves have the same places, their boxes are linked. They may be a bit apart, and they keep their own
     * position.
     *
     * @param list<list<Box>> $halves
     * @return Suggestion
     */
    private static function createSuggestion(array $halves, ?string $source, ?string $problem = null, string $front = CanvaFrameUtility::FRONT_NONE): array
    {
        $isLinked = count($halves) === 2 && $halves[0] !== [] && count($halves[0]) === count($halves[1]);
        foreach ($isLinked ? $halves[0] : [] as $number => $left) {
            $right = $halves[1][$number];
            $both = min($left['y'] + $left['h'], $right['y'] + $right['h']) - max($left['y'], $right['y']);
            $isLinked = $isLinked && $both * 2 > max($left['h'], $right['h']);
        }
        $slots = [];
        foreach ($halves as $half => $boxes) {
            foreach ($boxes as $number => $box) {
                $slots[] = ['index' => $number + 1] + $box + ['fit' => 'cover'] + ($isLinked ? [
                    'id' => ['left-', 'right-'][$half] . $number + 1,
                    'linkedSlotId' => ['right-', 'left-'][$half] . $number + 1,
                ] : []);
            }
        }

        return [
            'shotCount' => $halves === [] ? 0 : max(array_map(count(...), $halves)),
            'slots' => $slots,
            'source' => $source,
            'problem' => $source === null ? $problem : null,
            'front' => $front,
        ];
    }

    /**
     * Makes a box see-through.
     *
     * @param Box $box
     */
    public static function cutBox(\GdImage $image, array $box, int $radius): void
    {
        ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h] = $box;
        $radius = min($radius, intdiv($w, 2), intdiv($h, 2));
        for ($row = 0; $row < $h; $row++) {
            $inCorner = min($row, $h - 1 - $row);
            for ($column = 0; $column < $w; $column++) {
                $fromSide = min($column, $w - 1 - $column);
                if ($inCorner >= $radius || $fromSide >= $radius) {
                    $share = 1.0;
                } else {
                    // Distance to the round edge, with a soft step of one pixel
                    $share = min(1.0, max(0.0, $radius + 0.5 - hypot($radius - $inCorner - 0.5, $radius - $fromSide - 0.5)));
                }
                if ($share > 0.0) {
                    $color = (int) imagecolorat($image, $x + $column, $y + $row);
                    $alpha = $color >> 24;
                    imagesetpixel($image, $x + $column, $y + $row, $color & 0xFFFFFF | $alpha + (int) round((127 - $alpha) * $share) << 24);
                }
            }
        }
    }

    /**
     * Makes the largest connected area in the main color of the box see-through.
     *
     * @param Box $box
     * @param int $tolerance 0 to 100 percent
     * @return bool False if this area is less than a tenth of the box
     */
    public static function cutColor(\GdImage $image, array $box, int $tolerance): bool
    {
        $color = self::getMainColor($image, $box);
        if ($color === null) {
            return false;
        }
        [$red, $green, $blue] = [$color >> 16 & 0xFF, $color >> 8 & 0xFF, $color & 0xFF];
        $limit = (int) round($tolerance * 2.55);
        $areas = self::findAreas($image, $box, static fn (int $other): bool => $other >> 24 < self::CLEAR_ALPHA
            && abs(($other >> 16 & 0xFF) - $red) <= $limit
            && abs(($other >> 8 & 0xFF) - $green) <= $limit
            && abs(($other & 0xFF) - $blue) <= $limit);
        usort($areas, static fn (array $a, array $b): int => $b['pixels'] <=> $a['pixels']);
        if ($areas === [] || $areas[0]['pixels'] * 10 < $box['w'] * $box['h']) {
            return false;
        }
        foreach ($areas[0]['runs'] as [$y, $start, $end]) {
            imageline($image, $start, $y, $end, $y, 0x7F000000 | $color);
        }

        return true;
    }

    /**
     * An own copy in true color. Colors that are drawn into it replace what was there.
     */
    public static function prepareForCutting(\GdImage $image): \GdImage
    {
        return self::scale($image, imagesx($image), imagesy($image));
    }

    public static function savePng(\GdImage $image, string $file): bool
    {
        imagesavealpha($image, true);

        return @imagepng($image, $file, 6);
    }

    private static function decode(string $file, bool $isPng): ?\GdImage
    {
        if ($isPng) {
            return @imagecreatefrompng($file) ?: null;
        }
        // GD fills the missing part of a damaged JPG with gray. Not every build of GD follows the setting below.
        if (!JpegUtility::hasEnd($file)) {
            return null;
        }
        $previous = ini_set('gd.jpeg_ignore_warning', '0');
        try {
            return @imagecreatefromjpeg($file) ?: null;
        } finally {
            ini_set('gd.jpeg_ignore_warning', (string) $previous);
        }
    }

    private static function scale(\GdImage $image, int $width, int $height): \GdImage
    {
        $scaled = imagecreatetruecolor(max(1, $width), max(1, $height));
        if ($scaled === false) {
            throw new \RuntimeException('Failed to create a picture.');
        }
        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);
        if (imagesx($image) === $width && imagesy($image) === $height) {
            imagecopy($scaled, $image, 0, 0, 0, 0, $width, $height);
        } else {
            imagecopyresampled($scaled, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        }

        return $scaled;
    }

    private static function turnUpright(\GdImage $image, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        $degrees = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };
        $turned = $degrees === 0 ? $image : imagerotate($image, $degrees, 0);
        if ($turned === false) {
            throw new \RuntimeException('Failed to turn the picture.');
        }

        return $turned;
    }

    /**
     * PHP has 128 MB on the Windows booth, which is not enough to open a large picture.
     */
    private static function allowMemory(int $bytes): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $needed = memory_get_usage(true) + $bytes + 33554432;
        if ($limit > 0 && $limit < $needed) {
            self::assert(@ini_set('memory_limit', (string) $needed) !== false, StripDesignException::PICTURE_TOO_LARGE, 'PHP has too little memory for this picture.');
        }
    }

    /**
     * @param Box $box
     */
    private static function getMainColor(\GdImage $image, array $box): ?int
    {
        $groups = [];
        for ($row = 0; $row < 60; $row++) {
            for ($column = 0; $column < 60; $column++) {
                $color = (int) imagecolorat($image, $box['x'] + intdiv($box['w'] * (2 * $column + 1), 120), $box['y'] + intdiv($box['h'] * (2 * $row + 1), 120));
                if ($color >> 24 < self::CLEAR_ALPHA) {
                    $groups[$color >> 4 & 0xF0F0F][] = $color & 0xFFFFFF;
                }
            }
        }
        if ($groups === []) {
            return null;
        }
        usort($groups, static fn (array $a, array $b): int => count($b) <=> count($a));
        $counts = array_count_values($groups[0]);
        arsort($counts);

        return array_key_first($counts);
    }

    /**
     * Connected areas of matching pixels in a box, built from the runs of each row.
     *
     * @param Box $box
     * @param \Closure(int): bool $matches
     * @return list<Area>
     */
    public static function findAreas(\GdImage $image, array $box, \Closure $matches): array
    {
        /** @var array<int, Area> $areas */
        $areas = [];
        $parents = [];
        $find = static function (int $id) use (&$parents): int {
            while ($parents[$id] !== $id) {
                $id = $parents[$id] = $parents[$parents[$id]];
            }

            return $id;
        };
        $right = $box['x'] + $box['w'];
        $bottom = $box['y'] + $box['h'];
        $above = [];
        /** @var list<array{int, int, int, int}> $runs */
        $runs = [];
        for ($y = $box['y']; $y < $bottom; $y++) {
            $current = [];
            $next = 0;
            // Most neighbors have the same color.
            $lastColor = null;
            $isMatch = false;
            for ($x = $box['x'], $start = null; $x <= $right; $x++) {
                if ($x < $right) {
                    $color = (int) imagecolorat($image, $x, $y);
                    if ($color !== $lastColor) {
                        $lastColor = $color;
                        $isMatch = $matches($color);
                    }
                } else {
                    $isMatch = false;
                }
                if ($isMatch) {
                    $start ??= $x;
                    continue;
                }
                if ($start === null) {
                    continue;
                }
                $end = $x - 1;
                $id = count($parents);
                $parents[$id] = $id;
                while ($next < count($above) && $above[$next][1] < $start) {
                    $next++;
                }
                for ($i = $next; $i < count($above) && $above[$i][0] <= $end; $i++) {
                    $parents[$find($id)] = $find($above[$i][2]);
                }
                $current[] = [$start, $end, $id];
                $runs[] = [$y, $start, $end, $id];
                $start = null;
            }
            $above = $current;
        }

        foreach ($runs as [$y, $start, $end, $id]) {
            $id = $find($id);
            $area = $areas[$id] ?? ['x' => $start, 'y' => $y, 'w' => 0, 'h' => 0, 'pixels' => 0, 'runs' => []];
            $left = min($area['x'], $start);
            $area['w'] = max($area['x'] + $area['w'], $end + 1) - $left;
            $area['x'] = $left;
            $area['h'] = $y + 1 - $area['y'];
            $area['pixels'] += $end + 1 - $start;
            $area['runs'][] = [$y, $start, $end];
            $areas[$id] = $area;
        }

        return array_values($areas);
    }

    /**
     * From top to bottom, and from left to right for boxes next to each other.
     *
     * @template T of array{x: int, y: int, h: int, ...}
     * @param list<T> $boxes
     * @return list<T>
     */
    public static function sortByPosition(array $boxes): array
    {
        usort($boxes, static fn (array $a, array $b): int => $a['y'] <=> $b['y']);
        $rows = [];
        foreach ($boxes as $box) {
            $last = array_key_last($rows);
            if ($last !== null && $box['y'] < $rows[$last][0]['y'] + $rows[$last][0]['h'] / 2) {
                $rows[$last][] = $box;
            } else {
                $rows[] = [$box];
            }
        }
        foreach ($rows as &$row) {
            usort($row, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);
        }
        unset($row);

        return array_merge(...$rows);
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
