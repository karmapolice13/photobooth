<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Tests\Unit\CanvaSheet;
use Photobooth\Utility\CanvaFrameUtility;
use Photobooth\Utility\StripTemplateUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CanvaFrameUtilityTest extends TestCase
{
    /** @return array<string, array{int, int}> */
    public static function backgrounds(): array
    {
        return [
            'red' => [0x7A1F2B, 24],
            'black' => [0x000000, 24],
            'white' => [0xFFFFFF, 24],
            'cream, square corners' => [0xFFF8E7, 0],
            'green' => [0x2E5D3A, 12],
        ];
    }

    #[DataProvider('backgrounds')]
    public function testFramesAreFoundAndOnlyTheyAreCut(int $color, int $radius): void
    {
        $sheet = CanvaSheet::draw(color: $color, radius: $radius);
        $found = CanvaFrameUtility::find($sheet);

        self::assertNull($found['problem']);
        self::assertSame(CanvaFrameUtility::FRONT_NONE, $found['front']);
        self::assertCount(6, $found['frames']);
        foreach ($found['frames'] as $number => $frame) {
            self::assertEqualsWithDelta(CanvaSheet::FRAMES[$number], [$frame['x'], $frame['y'], $frame['w'], $frame['h']], 2);
        }

        $cut = StripTemplateUtility::prepareForCutting($sheet);
        CanvaFrameUtility::cut($cut, $found['frames']);
        $changed = 0;
        for ($y = 0; $y < 1800; $y++) {
            for ($x = 0; $x < 1200; $x++) {
                $pixel = imagecolorat($cut, $x, $y);
                foreach (CanvaSheet::FRAMES as [$left, $top, $w, $h]) {
                    if ($x >= $left && $x < $left + $w && $y >= $top && $y < $top + $h) {
                        continue 2;
                    }
                }
                $changed += $pixel === imagecolorat($sheet, $x, $y) ? 0 : 1;
            }
        }
        self::assertSame(0, $changed, 'Pixels outside of the frames');
        foreach (CanvaSheet::FRAMES as [$x, $y, $w, $h]) {
            foreach ([[$x + 2, $y + 100], [$x + $w - 3, $y + 100], [$x + 100, $y + 2], [$x + 100, $y + $h - 3], [$x + intdiv($w, 2), $y + intdiv($h, 2)]] as [$column, $row]) {
                self::assertSame(127, imagecolorat($cut, $column, $row) >> 24, $column . ' x ' . $row);
            }
            if ($radius > 0) {
                self::assertSame($color, imagecolorat($cut, $x + 1, $y + 1), 'The round corner stays');
                self::assertSame($color, imagecolorat($cut, $x + $w - 2, $y + $h - 2));
            }
            // What is left of a soft edge has the color of the artwork, not of the sky or the hills.
            for ($step = 0; $step < 30; $step++) {
                foreach ([[$x + $step, $y + $step], [$x + $w - 1 - $step, $y + $h - 1 - $step]] as [$column, $row]) {
                    $pixel = imagecolorat($cut, $column, $row);
                    if ($pixel >> 24 < 100) {
                        foreach ([16, 8, 0] as $shift) {
                            self::assertEqualsWithDelta($color >> $shift & 255, $pixel >> $shift & 255, 12, $column . ' x ' . $row);
                        }
                    }
                }
            }
        }
    }

    public function testArtworkInFrontOfAFrameStays(): void
    {
        $sheet = CanvaSheet::draw();
        imagefilledellipse($sheet, 570, 1300, 90, 90, 0x301050);
        $found = CanvaFrameUtility::find($sheet);

        self::assertSame(CanvaFrameUtility::FRONT_KEPT, $found['front']);
        self::assertCount(6, $found['frames']);
        $cut = StripTemplateUtility::prepareForCutting($sheet);
        CanvaFrameUtility::cut($cut, $found['frames']);
        foreach ([[540, 1300], [560, 1280], [560, 1330], [600, 1300]] as [$x, $y]) {
            self::assertSame(0x301050, imagecolorat($cut, $x, $y));
        }
        self::assertSame(127, imagecolorat($cut, 500, 1300) >> 24);
        self::assertSame(127, imagecolorat($cut, 1100, 1300) >> 24);
    }

    /** @return array<string, array{\Closure(): \GdImage}> */
    public static function picturesWithoutFrames(): array
    {
        return [
            'plain' => [static fn (): \GdImage => CanvaSheet::draw([])],
            'sky and grass over the whole sheet' => [static fn (): \GdImage => CanvaSheet::draw([[0, 0, 1200, 1800]], radius: 0)],
            'only the color of the hills' => [static function (): \GdImage {
                $sheet = CanvaSheet::draw([]);
                imagefilledrectangle($sheet, 100, 100, 500, 500, 0x88A201);

                return $sheet;
            }],
            'only the color of the sky' => [static function (): \GdImage {
                $sheet = CanvaSheet::draw([]);
                imagefilledrectangle($sheet, 100, 100, 500, 500, 0xC5EBFF);

                return $sheet;
            }],
            'slanted' => [static function (): \GdImage {
                $turned = imagerotate(CanvaSheet::draw(), 2, 0x7A1F2B);
                self::assertNotFalse($turned);
                $sheet = imagecreatetruecolor(1200, 1800);
                imagecopy($sheet, $turned, 0, 0, intdiv(imagesx($turned) - 1200, 2), intdiv(imagesy($turned) - 1800, 2), 1200, 1800);

                return $sheet;
            }],
            'over the cut' => [static fn (): \GdImage => CanvaSheet::draw([[300, 200, 600, 480]])],
        ];
    }

    /** @param \Closure(): \GdImage $draw */
    #[DataProvider('picturesWithoutFrames')]
    public function testNothingIsFoundIfItIsNotSure(\Closure $draw): void
    {
        $sheet = $draw();
        $found = CanvaFrameUtility::find($sheet);

        self::assertSame([], $found['frames']);
        self::assertNotNull($found['problem']);
        self::assertNull(StripTemplateUtility::cutFrames($sheet));
    }

    public function testTheLineAtTheCutIsChecked(): void
    {
        self::assertNull(CanvaFrameUtility::findCutLine(CanvaSheet::draw()));

        $sheet = CanvaSheet::draw();
        imagefilledrectangle($sheet, 599, 0, 600, 1799, 0xFFFFFF);
        $line = CanvaFrameUtility::findCutLine($sheet);
        self::assertNotNull($line);
        self::assertSame([true, true], [$line['isStraight'], $line['isCentered']]);

        $sheet = CanvaSheet::draw();
        for ($y = 0; $y < 1800; $y++) {
            $x = 603 + intdiv($y * 6, 1800);
            imagefilledrectangle($sheet, $x, $y, $x + 1, $y, 0xFFFFFF);
        }
        $line = CanvaFrameUtility::findCutLine($sheet);
        self::assertNotNull($line);
        self::assertSame([false, false], [$line['isStraight'], $line['isCentered']]);
        self::assertEqualsWithDelta([603, 608], [$line['top'], $line['bottom']], 2);
    }
}
