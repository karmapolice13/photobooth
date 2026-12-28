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
}
