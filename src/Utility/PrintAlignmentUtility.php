<?php

declare(strict_types=1);

namespace Photobooth\Utility;

/**
 * A test sheet with scales at its edges, and the correction for what staff read on it.
 *
 * Every printer cuts off a bit of the picture. At each edge of the test sheet are lines in steps of half a
 * millimeter, each with its distance from the edge. The first line that is still on the paper shows how much is gone.
 *
 * @phpstan-type Reading array{left: float, right: float, top: float, bottom: float, cut: ?float}
 */
final class PrintAlignmentUtility
{
    public const EDGES = ['left', 'right', 'top', 'bottom'];
    /** In millimeters */
    public const STEP = 0.5;
    public const MAX_READING = 8;
    public const MAX_CUT_READING = 4;

    /** An answer is missing or is no number of the test sheet */
    public const INVALID = 'invalid';
    /** The numbers need more than the limits of the correction, so something else is wrong */
    public const TOO_FAR = 'too_far';
    /** The printer leaves an edge of the paper empty. Nothing inside the picture can get there. */
    public const WHITE_BORDER = 'white_border';

    private const FONT = 'resources/fonts/dosis/Dosis-SemiBold.ttf';

    /**
     * What the printer needs so that the whole picture is on the paper, with the cut in its middle.
     *
     * The paper shows the test sheet from "left" to "width - right". The correction moves the middle of the picture to
     * the middle of the paper, or to the cut, and makes the picture small enough that nothing is cut off. The rest is
     * for the edge fill.
     *
     * @param array<array-key, mixed> $reading Millimeters for each of EDGES: the first number that is still on the paper.
     *                                         "cut" is optional: 0, or how far the cut is right (or left, if negative)
     *                                         of the middle line. "whiteBorder" is true if an edge of the paper is white.
     * @return array{offsetX: int, offsetY: int, bleedScale: float}|string One of the constants if there is no answer
     */
    public static function measure(array $reading): array|string
    {
        if (($reading['whiteBorder'] ?? false) === true) {
            return self::WHITE_BORDER;
        }
        $pixels = [];
        foreach (self::EDGES as $edge) {
            $value = $reading[$edge] ?? null;
            if (!is_int($value) && !is_float($value)) {
                return self::INVALID;
            }
            if ($value < 0) {
                return self::WHITE_BORDER;
            }
            if (!($value <= self::MAX_READING)) {
                return self::INVALID;
            }
            $pixels[$edge] = self::toPixels($value);
        }
        $cut = $reading['cut'] ?? null;
        if ($cut !== null && ((!is_int($cut) && !is_float($cut)) || !(abs($cut) <= self::MAX_CUT_READING))) {
            return self::INVALID;
        }

        $halfWidth = PrintSheetUtility::WIDTH / 2;
        $halfHeight = PrintSheetUtility::HEIGHT / 2;
        $offsetX = (int) round($cut === null ? ($pixels['left'] - $pixels['right']) / 2 : self::toPixels($cut));
        $offsetY = (int) round(($pixels['top'] - $pixels['bottom']) / 2);
        $scale = min(
            ($halfWidth + $offsetX - $pixels['left']) / $halfWidth,
            ($halfWidth - $offsetX - $pixels['right']) / $halfWidth,
            ($halfHeight + $offsetY - $pixels['top']) / $halfHeight,
            ($halfHeight - $offsetY - $pixels['bottom']) / $halfHeight,
        );
        // Rounded down, so the edge of the picture is on the paper. The small part keeps 100 from becoming 99.9.
        $scale = min(100, floor($scale * 1000 + 0.000001) / 10);
        if (max(abs($offsetX), abs($offsetY)) > PrintSheetUtility::MAX_OFFSET || $scale < PrintSheetUtility::MIN_SCALE) {
            return self::TOO_FAR;
        }

        return ['offsetX' => $offsetX, 'offsetY' => $offsetY, 'bleedScale' => $scale];
    }

    /**
     * The whole sheet has a light color, so a white border of the printer can be seen. The words are always English,
     * because the font has no other alphabets.
     *
     * It must be printed without any correction.
     */
    public static function createTestSheet(): \GdImage
    {
        $sheet = imagecreatetruecolor(PrintSheetUtility::WIDTH, PrintSheetUtility::HEIGHT);
        $background = (int) imagecolorallocate($sheet, 255, 226, 150);
        $ink = (int) imagecolorallocate($sheet, 30, 30, 30);
        imagefill($sheet, 0, 0, $background);
        [$width, $height] = [PrintSheetUtility::WIDTH, PrintSheetUtility::HEIGHT];

        // Left and right: one row for each line. Top and bottom: one column for each line.
        for ($number = 0; $number * self::STEP <= self::MAX_READING; $number++) {
            $distance = $number * self::STEP;
            $label = $number % 2 === 0 ? (string) (int) $distance : sprintf('%.1F', $distance);
            $offset = (int) round(self::toPixels($distance));
            // Each number is right at its line. A longer mark would still be there after its line is cut off.
            $y = 330 + $number * 58;
            self::drawLine($sheet, $offset, $y, $offset + 2, $y + 50, $ink);
            self::write($sheet, $label, $offset + 40, $y + 25, 25);
            self::drawLine($sheet, $width - 3 - $offset, $y, $width - 1 - $offset, $y + 50, $ink);
            self::write($sheet, $label, $width - 41 - $offset, $y + 25, 25);

            // The middle stays free, because the sheet is cut there.
            $x = 50 + $number * 58 + ($number > 8 ? 116 : 0);
            self::drawLine($sheet, $x, $offset, $x + 50, $offset + 2, $ink);
            self::write($sheet, $label, $x + 25, $offset + 28, 25);
            self::drawLine($sheet, $x, $height - 3 - $offset, $x + 50, $height - 1 - $offset, $ink);
            self::write($sheet, $label, $x + 25, $height - 29 - $offset, 25);
        }

        self::write($sheet, 'TOP', 330, 240, 44);
        self::write($sheet, 'TOP', 870, 240, 44);
        self::write($sheet, 'Left edge', 300, 380, 30);
        self::write($sheet, 'Right edge', 900, 380, 30);
        foreach (['At each edge, find', 'the first line that', 'you can still see.', 'Type its number', 'in the booth.'] as $number => $text) {
            self::write($sheet, $text, 340, 520 + $number * 46, 25);
        }
        foreach (['White paper at', 'an edge? Choose', '"White border"', 'in the booth.'] as $number => $text) {
            self::write($sheet, $text, 860, 520 + $number * 46, 25);
        }
        self::write($sheet, 'Cut', 330, 960, 30);
        foreach (['If the sheet was', 'cut: which line is', 'at the cut?'] as $number => $text) {
            self::write($sheet, $text, 330, 1030 + $number * 46, 25);
        }

        // The cut: a line for each step, and its number on the side where it is
        for ($number = -2 * self::MAX_CUT_READING; $number <= 2 * self::MAX_CUT_READING; $number++) {
            $distance = $number * self::STEP;
            $x = $width / 2 + (int) round(self::toPixels($distance));
            $y = 860 + ($number + 2 * self::MAX_CUT_READING) * 40;
            self::drawLine($sheet, $x - 1, $y, $x + 1, $y + 34, $ink);
            $side = $number < 0 ? -1 : 1;
            $label = ($number < 0 ? 'L ' : ($number > 0 ? 'R ' : '')) . ($number % 2 === 0 ? (string) (int) abs($distance) : sprintf('%.1F', abs($distance)));
            self::write($sheet, $label, $x + 44 * $side, $y + 17, 22);
        }
        self::write($sheet, 'Test sheet', 330, 1420, 30);
        self::write($sheet, 'Test sheet', 870, 1420, 30);
        self::write($sheet, 'Not for guests', 330, 1475, 25);
        self::write($sheet, 'Not for guests', 870, 1475, 25);
        imageresolution($sheet, PrintSheetUtility::DPI, PrintSheetUtility::DPI);

        return $sheet;
    }

    private static function toPixels(float|int $millimeters): float
    {
        return $millimeters / 25.4 * PrintSheetUtility::DPI;
    }

    private static function drawLine(\GdImage $sheet, int $left, int $top, int $right, int $bottom, int $color): void
    {
        imagefilledrectangle($sheet, $left, $top, $right, $bottom, $color);
    }

    /**
     * @param int $x Middle of the text
     * @param int $y Middle of the capital letters
     */
    private static function write(\GdImage $sheet, string $text, int $x, int $y, int $size): void
    {
        $font = PathUtility::getAbsolutePath(self::FONT);
        $box = imagettfbbox($size, 0, $font, $text);
        $letter = imagettfbbox($size, 0, $font, '0');
        if ($box === false || $letter === false) {
            throw new \RuntimeException('The font for the test sheet is missing.');
        }
        imagettftext($sheet, $size, 0, $x - intdiv($box[0] + $box[2], 2), $y - intdiv($letter[1] + $letter[7], 2), (int) imagecolorexact($sheet, 30, 30, 30), $font, $text);
    }
}
