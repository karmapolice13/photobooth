<?php

declare(strict_types=1);

namespace Photobooth\Utility;

/**
 * Print files for 4x6 inch photo paper at 300 DPI.
 *
 * A 2x6 inch strip is placed on the sheet twice, so a printer that cuts the
 * sheet in half delivers two identical strips.
 */
final class PrintSheetUtility
{
    public const DPI = 300;
    public const WIDTH = 1200;
    public const HEIGHT = 1800;
    public const STRIP_WIDTH = 600;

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
     * Portrait sheet with one photo or two identical strips. Nothing is cropped:
     * a photo with another aspect ratio gets white borders.
     */
    public static function create(\GdImage $image): \GdImage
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
            imagecopyresampled($sheet, $image, 0, 0, 0, 0, self::STRIP_WIDTH, self::HEIGHT, $sourceWidth, $sourceHeight);
            imagecopy($sheet, $sheet, self::STRIP_WIDTH, 0, 0, 0, self::STRIP_WIDTH, self::HEIGHT);
        } else {
            $scale = min(self::WIDTH / $sourceWidth, self::HEIGHT / $sourceHeight);
            $width = (int) round($sourceWidth * $scale);
            $height = (int) round($sourceHeight * $scale);
            imagecopyresampled(
                $sheet,
                $image,
                intdiv(self::WIDTH - $width, 2),
                intdiv(self::HEIGHT - $height, 2),
                0,
                0,
                $width,
                $height,
                $sourceWidth,
                $sourceHeight
            );
        }
        imageresolution($sheet, self::DPI, self::DPI);

        return $sheet;
    }
}
