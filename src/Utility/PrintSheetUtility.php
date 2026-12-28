<?php

declare(strict_types=1);

namespace Photobooth\Utility;

/**
 * Print files for 4x6 inch photo paper at 300 DPI.
 *
 * A 2x6 inch strip is placed on the sheet twice, so a printer that cuts the
 * sheet in half delivers two identical strips.
 *
 * A printer never places the picture exactly on the paper. The correction moves and scales the picture on the
 * sheet, so that the paper looks like the picture. It belongs only here, and never to a picture on a screen.
 *
 * @phpstan-type Correction array{offsetX: int, offsetY: int, bleedScale: float, edgeFill: bool}
 */
final class PrintSheetUtility
{
    public const DPI = 300;
    public const WIDTH = 1200;
    public const HEIGHT = 1800;
    public const STRIP_WIDTH = 600;
    /** Limits of the correction, in pixels and percent. Together, printer and design must not exceed them either. */
    public const MAX_OFFSET = 60;
    public const MIN_SCALE = 94;
    public const MAX_SCALE = 110;

    /**
     * True for a single strip in either orientation. Its sides have a ratio of 1:3.
     */
    public static function isStrip(\GdImage $image): bool
    {
        $long = max(imagesx($image), imagesy($image));
        $short = min(imagesx($image), imagesy($image));

        return abs($long / $short - 3) < 0.03;
    }

    /**
     * The correction of the printer together with that of a design.
     *
     * @param array<string, mixed> $print The section "print" of the settings
     * @param array{offsetX: int, offsetY: int, bleedScale: int|float}|null $design
     * @return Correction
     */
    public static function getCorrection(array $print, ?array $design = null): array
    {
        $design ??= ['offsetX' => 0, 'offsetY' => 0, 'bleedScale' => 100];
        $limitOffset = static fn (int $offset): int => max(-self::MAX_OFFSET, min(self::MAX_OFFSET, $offset));

        return [
            'offsetX' => $limitOffset((int) ($print['offset_x'] ?? 0) + $design['offsetX']),
            'offsetY' => $limitOffset((int) ($print['offset_y'] ?? 0) + $design['offsetY']),
            'bleedScale' => (float) max(self::MIN_SCALE, min(self::MAX_SCALE, (float) ($print['bleed_scale'] ?? 100) * $design['bleedScale'] / 100)),
            'edgeFill' => (bool) ($print['edge_fill'] ?? true),
        ];
    }

    /**
     * Portrait sheet with one photo or two identical strips. Nothing is cropped:
     * a photo with another aspect ratio gets white borders.
     *
     * @param Correction|null $correction From getCorrection(). It can move the picture over the edge of the sheet.
     */
    public static function create(\GdImage $image, ?array $correction = null): \GdImage
    {
        $isStrip = self::isStrip($image);
        if (imagesx($image) > imagesy($image)) {
            $image = imagerotate($image, -90, 0);
            if ($image === false) {
                throw new \RuntimeException('Failed to rotate the print image.');
            }
        }

        $sheet = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagefill($sheet, 0, 0, (int) imagecolorallocate($sheet, 255, 255, 255));
        $sourceWidth = imagesx($image);
        $sourceHeight = imagesy($image);

        if ($isStrip) {
            $size = ['x' => 0, 'y' => 0, 'w' => self::STRIP_WIDTH, 'h' => self::HEIGHT];
        } else {
            $scale = min(self::WIDTH / $sourceWidth, self::HEIGHT / $sourceHeight);
            $width = (int) round($sourceWidth * $scale);
            $height = (int) round($sourceHeight * $scale);
            $size = ['x' => intdiv(self::WIDTH - $width, 2), 'y' => intdiv(self::HEIGHT - $height, 2), 'w' => $width, 'h' => $height];
        }

        if ($correction === null || ($correction['offsetX'] === 0 && $correction['offsetY'] === 0 && abs($correction['bleedScale'] - 100) < 0.001)) {
            imagecopyresampled($sheet, $image, $size['x'], $size['y'], 0, 0, $size['w'], $size['h'], $sourceWidth, $sourceHeight);
            if ($isStrip) {
                imagecopy($sheet, $sheet, self::STRIP_WIDTH, 0, 0, 0, self::STRIP_WIDTH, self::HEIGHT);
            }
        } else {
            self::drawCorrected($sheet, $image, $size, $isStrip, $correction);
        }
        imageresolution($sheet, self::DPI, self::DPI);

        return $sheet;
    }

    /**
     * Draws the picture once in its final size and place, so it is scaled at most once.
     *
     * @param array{x: int, y: int, w: int, h: int} $size Place on the sheet without a correction
     * @param Correction $correction
     */
    private static function drawCorrected(\GdImage $sheet, \GdImage $image, array $size, bool $isStrip, array $correction): void
    {
        $scale = $correction['bleedScale'] / 100;
        [$middleX, $middleY] = [intdiv(self::WIDTH, 2), intdiv(self::HEIGHT, 2)];
        $moveX = static fn (int $x): int => (int) round($middleX + ($x - $middleX) * $scale) + $correction['offsetX'];
        $moveY = static fn (int $y): int => (int) round($middleY + ($y - $middleY) * $scale) + $correction['offsetY'];
        [$left, $top] = [$moveX($size['x']), $moveY($size['y'])];
        [$width, $height] = [$moveX($size['x'] + $size['w']) - $left, $moveY($size['y'] + $size['h']) - $top];

        if ($width !== imagesx($image) || $height !== imagesy($image)) {
            // imagecopyresampled() makes a picture that grows by a few percent look uneven.
            $image = imagescale($image, max(1, $width), max(1, $height), $width > imagesx($image) ? IMG_CATMULLROM : IMG_MITCHELL);
            if ($image === false) {
                throw new \RuntimeException('Failed to scale the print image.');
            }
        }
        // Both strips have the same pixels and meet at the moved middle.
        foreach ($isStrip ? [$left, $left + $width] : [$left] as $x) {
            imagecopy($sheet, $image, $x, $top, 0, 0, $width, $height);
        }
        if ($correction['edgeFill']) {
            self::fillEdges($sheet, $moveX(0), $moveY(0), $isStrip ? $left + 2 * $width : $moveX(self::WIDTH), $moveY(self::HEIGHT));
        }
    }

    /**
     * Repeats the outermost pixels of the moved sheet up to the edge.
     */
    private static function fillEdges(\GdImage $sheet, int $left, int $top, int $right, int $bottom): void
    {
        for ($x = 0; $x < $left; $x++) {
            imagecopy($sheet, $sheet, $x, 0, $left, 0, 1, self::HEIGHT);
        }
        for ($x = $right; $x < self::WIDTH; $x++) {
            imagecopy($sheet, $sheet, $x, 0, $right - 1, 0, 1, self::HEIGHT);
        }
        for ($y = 0; $y < $top; $y++) {
            imagecopy($sheet, $sheet, 0, $y, 0, $top, self::WIDTH, 1);
        }
        for ($y = $bottom; $y < self::HEIGHT; $y++) {
            imagecopy($sheet, $sheet, 0, $y, 0, $bottom - 1, self::WIDTH, 1);
        }
    }
}
