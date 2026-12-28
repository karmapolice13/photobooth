<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\PrintSheetUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PrintSheetUtilityTest extends TestCase
{
    private const RED = 0xff0000;
    private const BLUE = 0x0000ff;

    /**
     * Red upper half with a green mark at the left edge, blue lower half.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function picture(int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width, intdiv($height, 2) - 1, self::RED);
        imagefilledrectangle($image, 0, intdiv($height, 2), $width, $height, self::BLUE);
        imagefilledrectangle($image, 0, 0, 19, 19, 0x00ff00);

        return $image;
    }

    public function testStripIsPrintedTwiceWithoutAnyDifference(): void
    {
        $strip = self::picture(600, 1800);
        $sheet = PrintSheetUtility::create($strip);

        self::assertSame([1200, 1800], [imagesx($sheet), imagesy($sheet)]);
        self::assertSame([300, 300], imageresolution($sheet));
        for ($y = 0; $y < 1800; $y += 7) {
            for ($x = 0; $x < 600; $x += 7) {
                $expected = imagecolorat($strip, $x, $y);
                self::assertSame($expected, imagecolorat($sheet, $x, $y));
                self::assertSame($expected, imagecolorat($sheet, $x + 600, $y));
            }
        }
    }

    public function testStripThatWasTurnedForOverlaysIsUprightAgain(): void
    {
        $turned = imagerotate(self::picture(600, 1800), 90, 0);
        self::assertInstanceOf(\GdImage::class, $turned);
        $sheet = PrintSheetUtility::create($turned);

        self::assertSame(0x00ff00, imagecolorat($sheet, 5, 5));
        self::assertSame(0x00ff00, imagecolorat($sheet, 605, 5));
        self::assertSame(self::BLUE, imagecolorat($sheet, 300, 1700));
    }

    public function testSheetWithTwoStripsStaysAsItIs(): void
    {
        $picture = self::picture(1200, 1800);
        imagefilledrectangle($picture, 600, 0, 1199, 1799, 0x123456);
        imagesetpixel($picture, 1199, 1799, 0xFEDCBA);
        $turned = imagerotate($picture, 90, 0);
        self::assertInstanceOf(\GdImage::class, $turned);

        // api/print.php turns every upright picture before it is placed on the sheet.
        foreach ([$picture, $turned] as $source) {
            $sheet = PrintSheetUtility::create($source);
            self::assertSame([1200, 1800], [imagesx($sheet), imagesy($sheet)]);
            $different = 0;
            for ($y = 0; $y < 1800; $y++) {
                for ($x = 0; $x < 1200; $x++) {
                    $different += imagecolorat($sheet, $x, $y) === imagecolorat($picture, $x, $y) ? 0 : 1;
                }
            }
            self::assertSame(0, $different);
        }
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    #[DataProvider('photos')]
    public function testPhotoFillsThePageWithoutBeingCropped(int $width, int $height, int $border): void
    {
        $photo = imagecreatetruecolor($width, $height);
        imagefill($photo, 0, 0, self::RED);
        self::assertFalse(PrintSheetUtility::isStrip($photo));
        $sheet = PrintSheetUtility::create($photo);

        self::assertSame([1200, 1800], [imagesx($sheet), imagesy($sheet)]);
        self::assertSame($border > 0 ? 0xffffff : self::RED, imagecolorat($sheet, max(0, $border - 3), 900));
        self::assertSame(self::RED, imagecolorat($sheet, $border + 3, 900));
        self::assertSame(self::RED, imagecolorat($sheet, 1196 - $border, 900));
        self::assertSame(self::RED, imagecolorat($sheet, 600, 3));
    }

    /** @return array<string, array{int, int, int}> */
    public static function photos(): array
    {
        return [
            'landscape collage' => [1800, 1200, 0],
            'portrait sheet' => [1200, 1800, 0],
            '720p webcam' => [1280, 720, 94],
        ];
    }

    public function testResolutionIsWrittenToTheFile(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'sheet');
        try {
            imagejpeg(PrintSheetUtility::create(self::picture(600, 1800)), $file, 100);
            $saved = imagecreatefromjpeg($file);
            self::assertInstanceOf(\GdImage::class, $saved);
            self::assertSame([300, 300], imageresolution($saved));
        } finally {
            unlink($file);
        }
    }

    private static function countDifferent(\GdImage $first, \GdImage $second): int
    {
        $different = 0;
        for ($y = 0; $y < 1800; $y++) {
            for ($x = 0; $x < 1200; $x++) {
                $different += imagecolorat($first, $x, $y) === imagecolorat($second, $x, $y) ? 0 : 1;
            }
        }

        return $different;
    }

    public function testDefaultsChangeNoPixel(): void
    {
        $correction = PrintSheetUtility::getCorrection([]);
        self::assertSame(['offsetX' => 0, 'offsetY' => 0, 'bleedScale' => 100.0, 'edgeFill' => true], $correction);
        foreach ([self::picture(600, 1800), self::picture(1200, 1800), self::picture(1280, 720), self::picture(700, 2100)] as $picture) {
            self::assertSame(0, self::countDifferent(PrintSheetUtility::create($picture), PrintSheetUtility::create($picture, $correction)));
        }
    }

    public function testPrinterAndDesignAreAddedWithinTheLimits(): void
    {
        $print = ['offset_x' => 50, 'offset_y' => -3, 'bleed_scale' => 98, 'edge_fill' => false];
        self::assertEqualsWithDelta(
            ['offsetX' => 60, 'offsetY' => -5, 'bleedScale' => 99.96, 'edgeFill' => false],
            PrintSheetUtility::getCorrection($print, ['offsetX' => 20, 'offsetY' => -2, 'bleedScale' => 102]),
            0.0001
        );
        self::assertSame(94.0, PrintSheetUtility::getCorrection($print, ['offsetX' => 0, 'offsetY' => 0, 'bleedScale' => 94])['bleedScale']);
    }

    public function testMovingCopiesEveryPixelOnce(): void
    {
        $strip = imagecreatetruecolor(600, 1800);
        for ($y = 0; $y < 1800; $y++) {
            for ($x = 0; $x < 600; $x += 3) {
                imagefilledrectangle($strip, $x, $y, $x + 2, $y, ($x * 7919 + $y * 104729) & 0xFFFFFF);
            }
        }
        $plain = PrintSheetUtility::create($strip);
        $moved = PrintSheetUtility::create($strip, ['offsetX' => 12, 'offsetY' => -20, 'bleedScale' => 100.0, 'edgeFill' => true]);
        $different = 0;
        for ($y = 0; $y < 1800; $y++) {
            for ($x = 0; $x < 1200; $x++) {
                $different += imagecolorat($moved, $x, $y) === imagecolorat($plain, max(0, $x - 12), min(1799, $y + 20)) ? 0 : 1;
            }
        }
        self::assertSame(0, $different, 'Also the edges, which repeat the outermost pixels');

        $empty = PrintSheetUtility::create($strip, ['offsetX' => 12, 'offsetY' => 0, 'bleedScale' => 100.0, 'edgeFill' => false]);
        self::assertSame([0xFFFFFF, imagecolorat($plain, 0, 5)], [imagecolorat($empty, 11, 5), imagecolorat($empty, 12, 5)]);
    }

    /** @return array<string, array{float, int, int}> */
    public static function corrections(): array
    {
        return ['smallest' => [94.0, 0, 0], 'moved' => [97.1, -7, 9], 'half a pixel' => [97.0833333, 0, 0], 'to the limit' => [94.0, 60, -60], 'larger' => [103.3, 5, 5], 'largest' => [110.0, -60, 60]];
    }

    #[DataProvider('corrections')]
    public function testBothStripsStayTheSameAndNoWhiteIsLeft(float $scale, int $x, int $y): void
    {
        foreach ([600, 1200] as $width) {
            $picture = imagecreatetruecolor($width, 1800);
            imagefill($picture, 0, 0, self::RED);
            for ($left = 0; $left < $width; $left += 600) {
                imagefilledrectangle($picture, $left + 250, 500, $left + 349, 1299, self::BLUE);
            }
            $sheet = PrintSheetUtility::create($picture, ['offsetX' => $x, 'offsetY' => $y, 'bleedScale' => $scale, 'edgeFill' => true]);
            self::assertSame([1200, 1800], [imagesx($sheet), imagesy($sheet)]);
            self::assertSame([300, 300], imageresolution($sheet));
            $white = 0;
            for ($row = 0; $row < 1800; $row++) {
                for ($column = 0; $column < 1200; $column++) {
                    $white += (imagecolorat($sheet, $column, $row) >> 8 & 0xFF) > 20 ? 1 : 0;
                }
            }
            self::assertSame(0, $white);
            foreach ([300, 900] as $middle) {
                $center = 600 + ($middle - 600) * $scale / 100 + $x;
                $half = 50 * $scale / 100;
                self::assertSame(self::BLUE, imagecolorat($sheet, (int) round($center - $half + 3), 900 + $y));
                self::assertSame(self::RED, imagecolorat($sheet, (int) round($center - $half - 4), 900 + $y));
                self::assertSame(self::BLUE, imagecolorat($sheet, (int) round($center + $half - 4), 900 + $y));
                self::assertSame(self::RED, imagecolorat($sheet, (int) round($center + $half + 3), 900 + $y));
            }
        }
    }
}
