<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Service\StripDesignService;

/**
 * Finds and cuts the empty photo frames of Canva. Canva fills them with a picture of a blue sky over green hills,
 * which is not see-through in a download without a transparent background.
 *
 * The flat green hill fills the lower edge of each frame, so it shows the left, right, and lower side. The sky is
 * blue at the top and almost white at the horizon, where it cannot be told from a cream-colored sheet. That is why
 * the outline is measured where it is clear, and then every pixel is compared with it. If anything does not fit, no
 * frame is reported at all.
 *
 * All frames show the same picture. What differs in one of them is artwork in front of it, such as a candy or a
 * line of a drawing, and it stays there.
 *
 * @phpstan-type Outline array{left: float, top: float, right: float, bottom: float, radius: float}
 * @phpstan-type Edge list<array{int, int, float, int}>
 * @phpstan-type Front array<int, array<int, array{int, float}>>
 * @phpstan-type Frame array{x: int, y: int, w: int, h: int, outline: Outline, edge: Edge, foreign: list<array{int, int}>, front: Front}
 */
final class CanvaFrameUtility
{
    /** Nothing that looks like such a frame */
    public const NONE = 'none';
    /** Turned, round, or without a clear edge */
    public const SHAPE = 'shape';
    public const CROSSES_CUT = 'crosses_cut';
    public const TOO_MANY = 'too_many';

    /** The hill in front. It has no shades in the original. */
    private const HILL = [136, 162, 1];
    /** Enough for a JPG in good quality */
    private const TOLERANCE = 14;
    /** Below this difference, the share of an edge pixel cannot be measured. */
    private const MIN_CONTRAST = 40;
    private const MIN_COVERAGE = 0.1;
    /** Larger than the noise that Canva leaves in its pictures */
    private const MIN_DEVIATION = 12;

    /** Nothing is in front of the frames. */
    public const FRONT_NONE = 'none';
    /** Artwork is in front of a frame, and it stays there. */
    public const FRONT_KEPT = 'kept';
    /** Artwork is in front of a frame, but it cannot be told apart safely. Cutting removes it. */
    public const FRONT_LOST = 'lost';

    /**
     * All frames, or none and the reason.
     *
     * @return array{frames: list<Frame>, problem: ?string, front: string} "front" is one of the FRONT constants
     */
    public static function find(\GdImage $image): array
    {
        imagepalettetotruecolor($image);
        $refuse = static fn (string $problem): array => ['frames' => [], 'problem' => $problem, 'front' => self::FRONT_NONE];
        /** @var list<list<Outline>> $halves */
        $halves = [];
        for ($left = 0; $left < imagesx($image); $left += StripDesignService::CUT_X) {
            $half = ['x' => $left, 'y' => 0, 'w' => StripDesignService::CUT_X, 'h' => imagesy($image)];
            $found = [];
            foreach (StripTemplateUtility::findAreas($image, $half, self::isHill(...)) as $hill) {
                if ($hill['w'] < StripDesignService::MIN_SLOT_SIZE || $hill['h'] < 5) {
                    continue;
                }
                $top = self::findTop($image, $hill);
                if ($top === null || $hill['y'] + $hill['h'] - $top < StripDesignService::MIN_SLOT_SIZE) {
                    continue;
                }
                $outline = self::measure($image, $hill, $top);
                if (is_string($outline)) {
                    return $refuse($outline);
                }
                $found[] = $outline;
            }
            if (count($found) > StripDesignService::MAX_SHOTS) {
                return $refuse(self::TOO_MANY);
            }
            $halves[] = $found;
        }
        $outlines = array_merge(...$halves);
        if ($outlines === []) {
            return $refuse(self::NONE);
        }

        // Artwork in a corner can hide its shape. All frames of a sheet have the same corners.
        $usual = self::getMedian(array_column($outlines, 'radius'));
        $frames = [];
        foreach ($halves as $half) {
            $found = [];
            foreach ($half as $outline) {
                if (abs($outline['radius'] - $usual) > 2) {
                    $outline['radius'] = $usual;
                }
                $frame = self::check($image, $outline);
                if ($frame === null) {
                    return $refuse(self::SHAPE);
                }
                $found[] = $frame;
            }
            array_push($frames, ...($found === [] ? [] : StripTemplateUtility::sortByPosition($found)));
        }
        ['frames' => $frames, 'front' => $front] = self::findFront($image, $frames);

        return ['frames' => $frames, 'problem' => null, 'front' => $front];
    }

    /**
     * Makes these frames see-through. Pixels on the edge keep the color of the artwork around the frame and
     * become as see-through as the frame covered them, so neither green nor sky is left. Artwork in front of the frame
     * stays. No other pixel changes.
     *
     * @param \GdImage $image From StripTemplateUtility::prepareForCutting()
     * @param list<Frame> $frames
     */
    public static function cut(\GdImage $image, array $frames): void
    {
        foreach ($frames as $frame) {
            ['left' => $left, 'top' => $top, 'right' => $right, 'bottom' => $bottom] = $frame['outline'];
            $isDone = [];
            foreach ($frame['edge'] as [$x, $y, $share, $color]) {
                $isDone[$y][$x] = true;
                [$frontColor, $frontShare] = $frame['front'][$y][$x] ?? [$color, 0.0];
                self::setPixel($image, $x, $y, $frontShare > 0.1 ? $frontColor : $color, $share * (1 - $frontShare));
            }
            for ($y = (int) floor($top); $y < (int) ceil($bottom); $y++) {
                for ($x = (int) floor($left); $x < (int) ceil($right); $x++) {
                    if (isset($isDone[$y][$x]) || self::getCoverage($frame['outline'], $x, $y) < 1.0) {
                        continue;
                    }
                    if (isset($frame['front'][$y][$x])) {
                        [$color, $share] = $frame['front'][$y][$x];
                        self::setPixel($image, $x, $y, $color, 1 - $share);
                    } else {
                        imagesetpixel($image, $x, $y, 0x7F000000);
                    }
                }
            }
        }
    }

    /**
     * @param float $clear 0 to 1, how see-through the pixel becomes
     */
    private static function setPixel(\GdImage $image, int $x, int $y, int $color, float $clear): void
    {
        $alpha = $color >> 24;
        imagesetpixel($image, $x, $y, $color & 0xFFFFFF | $alpha + (int) round((127 - $alpha) * $clear) << 24);
    }

    /**
     * A thin line from top to bottom near the cut of a sheet. The printer cuts straight down at x = 600, so another
     * line would be seen on the strips.
     *
     * @return array{top: int, bottom: int, isStraight: bool, isCentered: bool}|null Position at its upper and lower end
     */
    public static function findCutLine(\GdImage $image): ?array
    {
        if (imagesx($image) <= StripDesignService::CUT_X) {
            return null;
        }
        imagepalettetotruecolor($image);
        $points = [];
        $rows = 0;
        for ($y = 1; $y < imagesy($image); $y += 4) {
            $rows++;
            $around = (int) imagecolorat($image, StripDesignService::CUT_X - 19, $y);
            if (self::getDifference($around, (int) imagecolorat($image, StripDesignService::CUT_X + 18, $y)) > 6) {
                continue;
            }
            $weight = $sum = 0;
            $first = $last = null;
            for ($x = StripDesignService::CUT_X - 18; $x < StripDesignService::CUT_X + 18; $x++) {
                $difference = self::getDifference($around, (int) imagecolorat($image, $x, $y));
                if ($difference >= 5) {
                    $first ??= $x;
                    $last = $x;
                    $weight += $difference;
                    $sum += $difference * ($x + 0.5);
                }
            }
            if ($first !== null && $last - $first < 8) {
                $points[] = [$y, $sum / $weight];
            }
        }
        if (count($points) * 5 < $rows * 2) {
            return null;
        }
        // Slope between the two halves of the points, so a few wrong ones do not matter.
        $half = intdiv(count($points), 2);
        $slopes = [];
        for ($i = 0; $i < $half; $i++) {
            $slopes[] = ($points[$i + $half][1] - $points[$i][1]) / ($points[$i + $half][0] - $points[$i][0]);
        }
        $slope = self::getMedian($slopes);
        $start = self::getMedian(array_map(static fn (array $point): float => $point[1] - $slope * $point[0], $points));
        $onLine = count(array_filter($points, static fn (array $point): bool => abs($point[1] - $start - $slope * $point[0]) <= 1.5));
        if ($onLine * 5 < $rows * 2) {
            return null;
        }
        $top = $start + $slope * $points[0][0];
        $bottom = $start + $slope * $points[count($points) - 1][0];

        return [
            'top' => (int) round($top),
            'bottom' => (int) round($bottom),
            'isStraight' => abs($bottom - $top) <= 2.0,
            'isCentered' => max(abs($top - StripDesignService::CUT_X), abs($bottom - StripDesignService::CUT_X)) <= 3.0,
        ];
    }

    /**
     * First row of the sky over this hill, or null if there is none.
     *
     * @param array{x: int, y: int, w: int, h: int} $hill
     */
    private static function findTop(\GdImage $image, array $hill): ?int
    {
        $top = null;
        $previous = null;
        $lowest = $hill['y'] + $hill['h'] - 1;
        for ($y = $lowest; $y >= 0; $y--) {
            $inside = 0;
            $count = 0;
            $sky = [];
            for ($x = $hill['x'] + 1; $x < $hill['x'] + $hill['w'] - 1; $x += max(1, intdiv($hill['w'], 60))) {
                $color = (int) imagecolorat($image, $x, $y);
                $count++;
                if (self::isBlue($color)) {
                    $sky[] = $color >> 16 & 0xFF;
                    $inside++;
                } elseif (self::isGreen($color)) {
                    $inside++;
                }
            }
            // The cloud covers less than half of the width.
            if ($inside * 2 < $count) {
                break;
            }
            if (count($sky) * 2 >= $count) {
                // The blue changes slowly. A step is the edge to something else in blue.
                $shade = self::getMedian($sky);
                if ($previous !== null && abs($shade - $previous) > 8) {
                    break;
                }
                $previous = $shade;
                $top = $y;
            } elseif ($previous !== null) {
                // Green again is the frame above, white is the cloud.
                break;
            }
        }

        return $top;
    }

    /**
     * @param array{x: int, y: int, w: int, h: int} $hill
     * @return Outline|string The reason if this is not clearly a frame
     */
    private static function measure(\GdImage $image, array $hill, int $top): array|string
    {
        $width = imagesx($image);
        $box = ['x' => $hill['x'], 'y' => $top, 'w' => $hill['w'], 'h' => $hill['y'] + $hill['h'] - $top];
        $edges = [
            'left' => self::findEdge($image, $box, -1, 0),
            'top' => self::findEdge($image, $box, 0, -1),
            'right' => self::findEdge($image, $box, 1, 0),
            'bottom' => self::findEdge($image, $box, 0, 1),
        ];
        if ($hill['w'] === StripDesignService::CUT_X && $hill['w'] < $width) {
            // Hills over the whole width are no photo frame.
            return self::NONE;
        }
        $isAtCut = $width > StripDesignService::CUT_X && ($hill['x'] === StripDesignService::CUT_X || $hill['x'] + $hill['w'] === StripDesignService::CUT_X);
        if (in_array(null, $edges, true)) {
            return $isAtCut ? self::CROSSES_CUT : self::SHAPE;
        }
        /** @var array{left: float, top: float, right: float, bottom: float} $edges */
        $outline = $edges + ['radius' => 0.0];
        $outline['radius'] = self::findRadius($image, $outline);

        return $outline;
    }

    /**
     * Compares every pixel with the outline and with the colors of the picture.
     *
     * @param Outline $outline
     * @return Frame|null Null if this is something else
     */
    private static function check(\GdImage $image, array $outline): ?array
    {
        $edge = self::measureEdge($image, $outline);
        if ($edge === null) {
            return null;
        }

        $ring = [];
        foreach ($edge as [$x, $y]) {
            $ring[$y][$x] = true;
        }
        $green = $pixels = 0;
        $foreign = [];
        $middle = ($outline['top'] + $outline['bottom']) / 2;
        for ($y = (int) ceil($outline['top']) + 1; $y < (int) floor($outline['bottom']) - 1; $y++) {
            for ($x = (int) ceil($outline['left']) + 1; $x < (int) floor($outline['right']) - 1; $x++) {
                if (isset($ring[$y][$x]) || self::getCoverage($outline, $x, $y) < 1.0) {
                    continue;
                }
                $color = (int) imagecolorat($image, $x, $y);
                $pixels++;
                if (self::isSky($color)) {
                    continue;
                }
                if (!self::isGreen($color)) {
                    $foreign[] = [$x, $y];
                } elseif ($y < $middle) {
                    // The hills never reach the upper half.
                    $green++;
                }
            }
        }
        if ($green * 100 > $pixels || count($foreign) * 20 > $pixels) {
            return null;
        }

        $x = self::getBound($outline['left'], false);
        $y = self::getBound($outline['top'], false);

        return [
            'x' => $x,
            'y' => $y,
            'w' => self::getBound($outline['right'], true) - $x,
            'h' => self::getBound($outline['bottom'], true) - $y,
            'outline' => $outline,
            'edge' => $edge,
            'foreign' => $foreign,
            'front' => [],
        ];
    }

    /**
     * Compares the frames with each other. All of them show the same picture, so a difference is artwork in front of one.
     *
     * @param list<Frame> $frames
     * @return array{frames: list<Frame>, front: string}
     */
    private static function findFront(\GdImage $image, array $frames): array
    {
        $front = self::FRONT_NONE;
        foreach ($frames as $number => $frame) {
            $same = array_values(array_filter($frames, static fn (array $other): bool => abs($other['w'] - $frame['w']) <= 1 && abs($other['h'] - $frame['h']) <= 1));
            // With two, nobody knows which one is covered.
            if (count($same) >= 3) {
                $frames[$number]['front'] = self::compare($image, $frame, $same);
            }
            $left = array_filter($frame['foreign'], static fn (array $pixel): bool => !isset($frames[$number]['front'][$pixel[1]][$pixel[0]]));
            if (count($left) > 20) {
                $front = self::FRONT_LOST;
            } elseif ($frames[$number]['front'] !== [] && $front === self::FRONT_NONE) {
                $front = self::FRONT_KEPT;
            }
        }

        return ['frames' => $frames, 'front' => $front];
    }

    /**
     * @param Frame $frame
     * @param non-empty-list<Frame> $same All frames of this size
     * @return Front Color of the artwork and its share, by row and column
     */
    private static function compare(\GdImage $image, array $frame, array $same): array
    {
        $isEdge = [];
        foreach ($frame['edge'] as [$x, $y]) {
            $isEdge[$y][$x] = true;
        }
        $known = [];
        // The picture of the frame: the middle value of all frames, so artwork in front of some does not count.
        $getExpected = static function (int $x, int $y) use ($image, $same, $frame, &$known): int {
            // Not from the outermost pixels, which already have the color of the sheet
            $x = min(max($x, 2), $frame['w'] - 3);
            $y = min(max($y, 2), $frame['h'] - 3);

            return $known[$y][$x] ??= self::getMiddleColor(array_map(static fn (array $other): int => (int) imagecolorat($image, $other['x'] + $x, $other['y'] + $y), $same));
        };
        $next = $same[(array_search($frame, $same, true) + 1) % count($same)];
        $different = [];
        for ($y = 0; $y < $frame['h']; $y++) {
            for ($x = 0; $x < $frame['w']; $x++) {
                $isOutside = $x < 2 || $y < 2 || $x >= $frame['w'] - 2 || $y >= $frame['h'] - 2;
                $color = (int) imagecolorat($image, $frame['x'] + $x, $frame['y'] + $y);
                if (!$isOutside && self::getDifference($color, (int) imagecolorat($image, $next['x'] + $x, $next['y'] + $y)) <= self::MIN_DEVIATION) {
                    continue;
                }
                if (isset($isEdge[$frame['y'] + $y][$frame['x'] + $x]) || self::getCoverage($frame['outline'], $frame['x'] + $x, $frame['y'] + $y) < 1.0) {
                    continue;
                }
                // The frames can be moved by half a pixel, so the pixels around count, too.
                $low = [16 => 255, 8 => 255, 0 => 255];
                $high = [16 => 0, 8 => 0, 0 => 0];
                foreach ([-1, 0, 1] as $dy) {
                    foreach ([-1, 0, 1] as $dx) {
                        $expected = $getExpected($x + $dx, $y + $dy);
                        foreach ([16, 8, 0] as $shift) {
                            $low[$shift] = min($low[$shift], $expected >> $shift & 0xFF);
                            $high[$shift] = max($high[$shift], $expected >> $shift & 0xFF);
                        }
                    }
                }
                foreach ([16, 8, 0] as $shift) {
                    $value = $color >> $shift & 0xFF;
                    if (max($low[$shift] - $value, $value - $high[$shift]) > self::MIN_DEVIATION) {
                        $different[$y][$x] = $color;
                        break;
                    }
                }
            }
        }

        // Single pixels and small differences are noise.
        $front = [];
        foreach (self::getGroups($different) as $group) {
            $isClear = array_any($group, static fn (array $pixel): bool => self::getDifference($different[$pixel[1]][$pixel[0]], $getExpected($pixel[0], $pixel[1])) > 2 * self::MIN_DEVIATION);
            if (count($group) < 6 || !$isClear) {
                continue;
            }
            foreach ($group as [$x, $y]) {
                $front[$frame['y'] + $y][$frame['x'] + $x] = self::getFront($different, $x, $y, $different[$y][$x], $getExpected($x, $y));
            }
        }
        // Artwork that comes from outside also covers the soft edge.
        $isInside = $front;
        foreach ($frame['edge'] as [$x, $y]) {
            $nearest = null;
            for ($dy = -2; $dy <= 2; $dy++) {
                for ($dx = -2; $dx <= 2; $dx++) {
                    $found = $isInside[$y + $dy][$x + $dx] ?? null;
                    if ($found !== null && $found[1] > ($nearest[1] ?? 0.5)) {
                        $nearest = $found;
                    }
                }
            }
            $color = (int) imagecolorat($image, $x, $y);
            if ($nearest !== null && self::getDifference($color, $nearest[0]) < min(30, self::getDifference($color, $getExpected($x - $frame['x'], $y - $frame['y'])))) {
                $front[$y][$x] = [$color, 1.0];
            }
        }

        return $front;
    }

    /**
     * The color of the artwork without the picture of the frame that shines through its soft edge, and its share
     *
     * @param array<int, array<int, int>> $different
     * @return array{int, float}
     */
    private static function getFront(array $different, int $x, int $y, int $color, int $expected): array
    {
        $isAtEnd = false;
        $full = null;
        $longest = self::getDifference($color, $expected);
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $other = $different[$y + $dy][$x + $dx] ?? null;
                if ($other === null) {
                    $isAtEnd = $isAtEnd || abs($dx) + abs($dy) <= 2;
                    continue;
                }
                $length = self::getDifference($other, $expected);
                if ($length > $longest + 4 && self::isBetween($color, $expected, $other, self::getShare($color, $expected, $other), 14)) {
                    [$full, $longest] = [$other, $length];
                }
            }
        }

        // Inside the artwork, a mixed color is a part of it.
        return $isAtEnd && $full !== null ? [$full, self::getShare($color, $expected, $full)] : [$color, 1.0];
    }

    /**
     * Pixels that touch each other
     *
     * @param array<int, array<int, int>> $pixels
     * @return list<list<array{int, int}>>
     */
    private static function getGroups(array $pixels): array
    {
        $groups = [];
        foreach ($pixels as $y => $row) {
            foreach ($row as $x => $color) {
                if (!isset($pixels[$y][$x])) {
                    continue;
                }
                unset($pixels[$y][$x]);
                $group = [[$x, $y]];
                for ($i = 0; $i < count($group); $i++) {
                    for ($dy = -1; $dy <= 1; $dy++) {
                        for ($dx = -1; $dx <= 1; $dx++) {
                            [$nextX, $nextY] = [$group[$i][0] + $dx, $group[$i][1] + $dy];
                            if (isset($pixels[$nextY][$nextX])) {
                                unset($pixels[$nextY][$nextX]);
                                $group[] = [$nextX, $nextY];
                            }
                        }
                    }
                }
                $groups[] = $group;
            }
        }

        return $groups;
    }

    /**
     * @param non-empty-list<int> $colors
     */
    private static function getMiddleColor(array $colors): int
    {
        $result = 0;
        foreach ([16, 8, 0] as $shift) {
            $result |= (int) self::getMedian(array_map(static fn (int $color): int => $color >> $shift & 0xFF, $colors)) << $shift;
        }

        return $result;
    }

    /**
     * Exact position of one side, from the colors of its half covered pixels.
     *
     * @param array{x: int, y: int, w: int, h: int} $box
     * @return float|null Null if the side cannot be told from the sheet around it
     */
    private static function findEdge(\GdImage $image, array $box, int $dx, int $dy): ?float
    {
        $isAcross = $dx !== 0;
        $length = $isAcross ? $box['h'] : $box['w'];
        // Last pixel that belongs to the frame
        $last = match (true) {
            $dx < 0 => $box['x'],
            $dx > 0 => $box['x'] + $box['w'] - 1,
            $dy < 0 => $box['y'],
            default => $box['y'] + $box['h'] - 1,
        };
        $step = $dx + $dy;
        $limit = $isAcross ? imagesx($image) : imagesy($image);
        if ($last + 2 * $step < 0 || $last + 2 * $step >= $limit) {
            // The frame goes to the edge of the picture.
            return $step < 0 ? 0.0 : (float) $limit;
        }
        $shares = [];
        for ($i = 0; $i < 100; $i++) {
            $along = ($isAcross ? $box['y'] : $box['x']) + intdiv($length * (2 * $i + 1), 200);
            $get = static fn (int $position): int => (int) ($isAcross ? imagecolorat($image, $position, $along) : imagecolorat($image, $along, $position));
            $inside = $get($last - 2 * $step);
            $outside = $get($last + 2 * $step);
            if (self::getDifference($inside, $outside) < self::MIN_CONTRAST || !(self::isSky($inside) || self::isGreen($inside))) {
                continue;
            }
            $share = 0.0;
            for ($position = -1; $position <= 1; $position++) {
                $share += self::getShare($get($last + $position * $step), $outside, $inside);
            }
            $shares[] = $share;
        }
        if (count($shares) < 15) {
            return null;
        }
        $covered = self::getMedian($shares);

        return $step < 0 ? $last + 2 - $covered : $last - 1 + $covered;
    }

    /**
     * From the area that is missing in the corners
     *
     * @param Outline $outline
     */
    private static function findRadius(\GdImage $image, array $outline): float
    {
        $radii = [];
        $max = (int) min($outline['right'] - $outline['left'], $outline['bottom'] - $outline['top']) / 2;
        foreach ([[1, 1], [-1, 1], [1, -1], [-1, -1]] as [$dx, $dy]) {
            $startX = $dx > 0 ? (int) ceil($outline['left']) : (int) floor($outline['right']) - 1;
            $startY = $dy > 0 ? (int) ceil($outline['top']) : (int) floor($outline['bottom']) - 1;
            $outside = self::getColor($image, $startX - 2 * $dx, $startY - 2 * $dy) ?? self::getColor($image, $startX, $startY);
            $missing = 0.0;
            for ($row = 0; $row < $max; $row++) {
                $before = $missing;
                for ($column = 0; $column < $max; $column++) {
                    $color = (int) imagecolorat($image, $startX + $column * $dx, $startY + $row * $dy);
                    if (self::isSky($color) || self::isGreen($color)) {
                        break;
                    }
                    $inside = (int) imagecolorat($image, $startX + min($column + 4, (int) $max) * $dx, $startY + $row * $dy);
                    $missing += 1 - self::getShare($color, (int) $outside, $inside);
                }
                if ($missing - $before < 0.05) {
                    break;
                }
            }
            $radii[] = sqrt($missing / (1 - M_PI / 4));
        }

        // On a white sheet, the corners look like clouds, so all usual sizes are tried. Then in smaller steps.
        $limit = min($max, max(24.0, self::getMedian($radii) + 5));
        $best = [INF, 0.0];
        foreach ([[0.0, $limit, 2.0], [-2.0, 2.0, 0.5], [-0.4, 0.4, 0.1]] as [$from, $to, $step]) {
            $center = $from < 0 ? $best[1] : 0.0;
            for ($radius = max(0.0, $center + $from); $radius <= min($limit, $center + $to); $radius += $step) {
                $error = self::getCornerError($image, ['radius' => $radius] + $outline, (int) ceil($limit) + 4);
                if ($error < $best[0]) {
                    $best = [$error, $radius];
                }
            }
        }

        return $best[1];
    }

    /**
     * @param Outline $outline
     */
    private static function getCornerError(\GdImage $image, array $outline, int $size): float
    {
        $error = 0.0;
        foreach ([[$outline['left'], 1], [$outline['right'] - $size, -1]] as [$left, $dx]) {
            foreach ([[$outline['top'], 1], [$outline['bottom'] - $size, -1]] as [$top, $dy]) {
                // Colors right beside the corner, inside on the diagonal and outside before it
                $cornerX = (int) round($dx > 0 ? $left : $left + $size - 1);
                $cornerY = (int) round($dy > 0 ? $top : $top + $size - 1);
                $outside = self::getColor($image, $cornerX - 2 * $dx, $cornerY - 2 * $dy);
                $inside = self::getColor($image, $cornerX + $size * $dx, $cornerY + $size * $dy);
                if ($outside === null || $inside === null || self::getDifference($outside, $inside) < self::MIN_CONTRAST) {
                    continue;
                }
                for ($y = (int) ceil($top); $y < (int) floor($top + $size); $y++) {
                    for ($x = (int) ceil($left); $x < (int) floor($left + $size); $x++) {
                        $error += abs(self::getCoverage($outline, $x, $y) - self::getShare((int) imagecolorat($image, $x, $y), $outside, $inside));
                    }
                }
            }
        }

        return $error;
    }

    /**
     * All pixels that the frame covers in part, with that share and the color of the sheet around it. Null if the
     * picture does not fit the outline.
     *
     * @param Outline $outline
     * @return Edge|null Column, row, share, and color of the sheet
     */
    private static function measureEdge(\GdImage $image, array $outline): ?array
    {
        ['left' => $left, 'top' => $top, 'right' => $right, 'bottom' => $bottom, 'radius' => $radius] = $outline;
        $edge = [];
        $wrong = $clear = 0;
        $corner = (int) ceil($radius) + 2;
        $endX = min(imagesx($image), (int) ceil($right) + 2);
        $endY = min(imagesy($image), (int) ceil($bottom) + 2);
        for ($y = max(0, (int) floor($top) - 2); $y < $endY; $y++) {
            $isNearEnd = $y < $top + $corner || $y >= $bottom - $corner;
            for ($x = max(0, (int) floor($left) - 2); $x < $endX; $x++) {
                if (!$isNearEnd && $x > $left + 3 && $x < $right - 4) {
                    $x = (int) floor($right) - 4;
                    continue;
                }
                $share = self::getCoverage($outline, $x, $y);
                // Direction to the nearest side, or from the center of the round corner
                $centerX = min(max($x + 0.5, $left + $radius), $right - $radius);
                $centerY = min(max($y + 0.5, $top + $radius), $bottom - $radius);
                [$dx, $dy] = [$x + 0.5 - $centerX, $y + 0.5 - $centerY];
                $distance = hypot($dx, $dy);
                if ($distance < 0.001) {
                    $sides = [[$x + 0.5 - $left, -1, 0], [$right - $x - 0.5, 1, 0], [$y + 0.5 - $top, 0, -1], [$bottom - $y - 0.5, 0, 1]];
                    usort($sides, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
                    [$depth, $dx, $dy] = $sides[0];
                } else {
                    [$dx, $dy] = [$dx / $distance, $dy / $distance];
                    $depth = $radius - $distance;
                }
                if ($depth > 2.5 || $depth < -2) {
                    continue;
                }
                $outside = self::getColor($image, (int) floor($x + 0.5 + $dx * ($depth + 1.6)), (int) floor($y + 0.5 + $dy * ($depth + 1.6)));
                $inside = self::getColor($image, (int) floor($x + 0.5 + $dx * ($depth - 2.2)), (int) floor($y + 0.5 + $dy * ($depth - 2.2)));
                if ($outside === null || $inside === null) {
                    if ($share > 0 && $share < 1) {
                        $color = (int) imagecolorat($image, $x, $y);
                        $edge[] = [$x, $y, $share, $color];
                    }
                    continue;
                }
                $color = (int) imagecolorat($image, $x, $y);
                if (self::getDifference($outside, $inside) >= self::MIN_CONTRAST) {
                    $measured = self::getShare($color, $outside, $inside);
                    $clear++;
                    if (abs($measured - $share) > 0.35) {
                        $wrong++;
                    } elseif ($share > 0 && $share < 1 || $depth > -1.5 && $measured > 0.02 && self::isBetween($color, $outside, $inside, $measured)) {
                        $share = $share >= 1 && $measured > 0.9 ? 1.0 : $measured;
                    }
                }
                if ($share > 0 && ($share < 1 || self::getCoverage($outline, $x, $y) < 1)) {
                    if ($share < 0.7 && !self::isBetween($color, $outside, $inside, $share, 10)) {
                        // The sheet has another color here than one pixel further.
                        $outside = self::removeShare($color, $inside, $share);
                    }
                    $edge[] = [$x, $y, $share, $outside];
                }
            }
        }

        return $clear === 0 || $wrong * 25 > $clear ? null : $edge;
    }

    /**
     * How much of a pixel is inside the outline, 0 to 1
     *
     * @param Outline $outline
     */
    private static function getCoverage(array $outline, int $x, int $y): float
    {
        ['left' => $left, 'top' => $top, 'right' => $right, 'bottom' => $bottom, 'radius' => $radius] = $outline;
        $share = max(0.0, min($x + 1, $right) - max($x, $left)) * max(0.0, min($y + 1, $bottom) - max($y, $top));
        $dx = abs($x + 0.5 - min(max($x + 0.5, $left + $radius), $right - $radius));
        $dy = abs($y + 0.5 - min(max($y + 0.5, $top + $radius), $bottom - $radius));
        if ($share === 0.0 || $dx === 0.0 || $dy === 0.0) {
            return $share;
        }
        $distance = hypot($dx, $dy);
        if ($distance <= $radius - 0.8) {
            return $share;
        }
        if ($distance >= $radius + 0.8) {
            return 0.0;
        }
        $inside = 0;
        for ($i = 0; $i < 64; $i++) {
            $inside += hypot($dx + ($i % 8 - 3.5) / 8, $dy + (intdiv($i, 8) - 3.5) / 8) <= $radius ? 1 : 0;
        }

        return min($share, $inside / 64);
    }

    /** Slightly covered pixels are cut, but the photo does not need them. */
    private static function getBound(float $edge, bool $isEnd): int
    {
        return (int) ($isEnd ? ceil($edge - self::MIN_COVERAGE) : floor($edge + self::MIN_COVERAGE));
    }

    /**
     * Share of the inner color in a mixed one
     */
    private static function getShare(int $color, int $outside, int $inside): float
    {
        $sum = $length = 0;
        foreach ([16, 8, 0] as $shift) {
            $range = ($inside >> $shift & 0xFF) - ($outside >> $shift & 0xFF);
            $sum += (($color >> $shift & 0xFF) - ($outside >> $shift & 0xFF)) * $range;
            $length += $range * $range;
        }

        return $length === 0 ? 0.0 : min(1.0, max(0.0, $sum / $length));
    }

    /**
     * The other color of a mixed one
     */
    private static function removeShare(int $color, int $inside, float $share): int
    {
        $result = 0;
        foreach ([16, 8, 0] as $shift) {
            $value = (($color >> $shift & 0xFF) - ($inside >> $shift & 0xFF) * $share) / (1 - $share);
            $result |= (int) round(min(255, max(0, $value))) << $shift;
        }

        return $result;
    }

    private static function isBetween(int $color, int $outside, int $inside, float $share, int $tolerance = 4): bool
    {
        foreach ([16, 8, 0] as $shift) {
            $expected = ($outside >> $shift & 0xFF) * (1 - $share) + ($inside >> $shift & 0xFF) * $share;
            if (abs(($color >> $shift & 0xFF) - $expected) > $tolerance) {
                return false;
            }
        }

        return true;
    }

    private static function getColor(\GdImage $image, int $x, int $y): ?int
    {
        return $x < 0 || $y < 0 || $x >= imagesx($image) || $y >= imagesy($image) ? null : (int) imagecolorat($image, $x, $y);
    }

    private static function getDifference(int $a, int $b): int
    {
        return max(abs(($a >> 16 & 0xFF) - ($b >> 16 & 0xFF)), abs(($a >> 8 & 0xFF) - ($b >> 8 & 0xFF)), abs(($a & 0xFF) - ($b & 0xFF)));
    }

    /**
     * @param array<int|float> $values At least one
     */
    private static function getMedian(array $values): float
    {
        sort($values);

        return (float) ($values[intdiv(count($values), 2)] ?? 0);
    }

    private static function isHill(int $color): bool
    {
        return $color >> 24 === 0
            && abs(($color >> 16 & 0xFF) - self::HILL[0]) <= self::TOLERANCE
            && abs(($color >> 8 & 0xFF) - self::HILL[1]) <= self::TOLERANCE
            && abs(($color & 0xFF) - self::HILL[2]) <= self::TOLERANCE;
    }

    /** Both hills, and the soft edges between them and the sky */
    private static function isGreen(int $color): bool
    {
        [$red, $green, $blue] = [$color >> 16 & 0xFF, $color >> 8 & 0xFF, $color & 0xFF];

        return $color >> 24 === 0 && $red >= 122 && $green >= 148 && $green - $red >= 4 && $green - $red <= 48 && $blue <= $green + 12;
    }

    /** Sky and clouds */
    private static function isSky(int $color): bool
    {
        [$red, $green, $blue] = [$color >> 16 & 0xFF, $color >> 8 & 0xFF, $color & 0xFF];

        return $color >> 24 === 0 && $red >= 185 && $green >= 225 && $blue >= 238 && $green - $red >= -6 && $blue - $green >= -6;
    }

    /** Sky that can be told from white */
    private static function isBlue(int $color): bool
    {
        return self::isSky($color) && ($color & 0xFF) - ($color >> 16 & 0xFF) >= 8;
    }
}
